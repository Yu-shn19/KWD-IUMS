<?php

namespace App\Services;

use App\Http\Controllers\ConsumerLedgerController;
use App\Models\ConsumerLedger;
use App\Models\MeterReadingSchedule;
use App\Models\Penalty;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Sync meter_reading_schedules.arrears / penalty after payment.
 *
 * Call refreshForConsumer() AFTER ledger payment credits, BEFORE marking reading/schedule paid.
 */
final class MeterReadingScheduleArrearsSync
{
    private const OPEN_STATUSES = ['Prepared', 'Assigned', 'In Progress'];

    private const EPSILON = 0.01;

    /**
     * @param  list<int>  $forceScheduleIds  Always include these schedule ids (e.g. payment's schedule)
     * @return int Number of schedules updated
     */
    public static function refreshForConsumer(int $consumerZoneId, array $forceScheduleIds = []): int
    {
        $consumerZoneId = (int) $consumerZoneId;
        if ($consumerZoneId <= 0 || ! Schema::hasTable('meter_reading_schedules')) {
            return 0;
        }

        $forceScheduleIds = array_values(array_unique(array_filter(
            array_map('intval', $forceScheduleIds),
            fn (int $id) => $id > 0
        )));

        $schedules = self::loadOpenSchedules($consumerZoneId, $forceScheduleIds);
        if ($schedules->isEmpty()) {
            return 0;
        }

        $balance = self::computeLedgerFooterBalance($consumerZoneId);

        $updated = 0;
        foreach ($schedules as $schedule) {
            if (self::applyLedgerArrears($schedule, $balance)) {
                $updated++;
            }
        }

        return $updated;
    }

    /**
     * After payment delete: if balance owed again and open schedule has penalty=0, restore latest unpaid.
     */
    public static function restoreOpenReadingPenalty(int $consumerZoneId): void
    {
        $consumerZoneId = (int) $consumerZoneId;
        if ($consumerZoneId <= 0 || ! Schema::hasTable('meter_reading_schedules')) {
            return;
        }

        $balance = self::computeLedgerFooterBalance($consumerZoneId);
        if ($balance <= self::EPSILON) {
            return;
        }

        $unpaidPenalty = self::latestUnpaidGeneratedPenalty($consumerZoneId);
        if ($unpaidPenalty === null || $unpaidPenalty <= 0) {
            return;
        }

        $schedules = MeterReadingSchedule::query()
            ->where('consumer_zone_id', $consumerZoneId)
            ->whereIn('status', self::OPEN_STATUSES)
            ->with('downloadedReading')
            ->get();

        foreach ($schedules as $schedule) {
            if (! self::readingIsNotCompleted($schedule)) {
                continue;
            }
            if ((float) ($schedule->penalty ?? 0) > self::EPSILON) {
                continue;
            }

            $schedule->update(MeterReadingSchedule::filterTableAttributes([
                'penalty' => $unpaidPenalty,
            ]));
        }
    }

    /**
     * Apply bill payment to unpaid charges.
     * IMPORTANT: only $penaltyAmount from the receipt may close penalty rows.
     */
    public static function applyPaymentToUnpaidCharges(
        int $consumerZoneId,
        float $billPaymentAmount,
        Carbon|string $paidAt,
        float $penaltyAmount = 0.0,
        ?int $payMonths = null
    ): void {
        $paidAtIso = $paidAt instanceof Carbon
            ? $paidAt->toDateTimeString()
            : (string) $paidAt;

        $remaining = $billPaymentAmount;
        $maxBillingRows = ($payMonths >= 1 && $payMonths <= 3) ? $payMonths : PHP_INT_MAX;

        $billingRows = self::unpaidBillingRows($consumerZoneId);
        [$priorYear, $currentYear] = self::splitBillingByYear($billingRows);

        $remaining = self::markBillingRowsPaid($priorYear, $paidAtIso, $remaining);
        $penaltyBudget = round(min($remaining, max(0.0, $penaltyAmount)), 2);

        $leftLedger = self::markPenaltyLedgerRowsPaid($consumerZoneId, $paidAtIso, $penaltyBudget);
        $leftModel = self::markPenaltyModelRowsPaid($consumerZoneId, $paidAtIso, $penaltyBudget);
        $applied = round(max($penaltyBudget - $leftLedger, $penaltyBudget - $leftModel), 2);
        $remaining = round($remaining - $applied, 2);

        self::markBillingRowsPaid($currentYear, $paidAtIso, $remaining, $maxBillingRows);
    }

    private static function applyLedgerArrears(MeterReadingSchedule $schedule, float $arrears): bool
    {
        $currentBill = round((float) ($schedule->current_billing ?? 0), 2);
        $attrs = [
            'arrears' => round($arrears, 2),
            'total_amount' => round($currentBill + $arrears, 2),
        ];

        if (self::readingIsNotCompleted($schedule)) {
            if ($arrears <= self::EPSILON) {
                $attrs['penalty'] = 0.0;
            } else {
                $unpaid = self::latestUnpaidGeneratedPenalty((int) $schedule->consumer_zone_id);
                if ($unpaid !== null) {
                    $attrs['penalty'] = $unpaid;
                }
            }
        }

        $filtered = MeterReadingSchedule::filterTableAttributes($attrs);
        $changed = false;
        foreach ($filtered as $key => $value) {
            $current = round((float) ($schedule->{$key} ?? 0), 2);
            $next = round((float) $value, 2);
            if (abs($current - $next) > self::EPSILON) {
                $changed = true;
                break;
            }
        }

        if (! $changed) {
            return false;
        }

        $schedule->update($filtered);

        return true;
    }

    private static function readingIsNotCompleted(MeterReadingSchedule $schedule): bool
    {
        $status = strtolower(trim((string) ($schedule->status ?? '')));
        if (in_array($status, ['completed', 'verified'], true)) {
            return false;
        }

        if ($schedule->current_reading !== null && $schedule->current_reading !== '') {
            return false;
        }

        if ($schedule->relationLoaded('downloadedReading')) {
            return $schedule->downloadedReading === null;
        }

        return ! $schedule->downloadedReading()->exists();
    }

    /**
     * Latest generated penalty for consumer (newest date/id only — NOT a sum).
     * Paid latest row → 0.00. No rows → 0.00.
     */
    private static function latestUnpaidGeneratedPenalty(int $consumerZoneId): ?float
    {
        if (! Schema::hasTable('penalties')) {
            return 0.0;
        }

        $row = Penalty::query()
            ->where('consumer_zone_id', $consumerZoneId)
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->first(['id', 'penalty_amount', 'paid_at']);

        if ($row === null) {
            return 0.0;
        }

        $isPaid = ! empty($row->paid_at) || self::ledgerPenaltyIsPaid((int) $row->id);

        return $isPaid ? 0.0 : round((float) $row->penalty_amount, 2);
    }

    private static function ledgerPenaltyIsPaid(int $penaltyId): bool
    {
        if ($penaltyId <= 0 || ! Schema::hasColumn('consumer_ledgers', 'penalty_id')) {
            return false;
        }

        return ConsumerLedger::query()
            ->where('penalty_id', $penaltyId)
            ->whereRaw('UPPER(TRIM(trans)) = ?', ['PENALTY'])
            ->whereNotNull('paid_at')
            ->exists();
    }

    /**
     * Account Ledger footer Current Balance (all years), including PAYMENT snap-to-zero rules.
     */
    private static function computeLedgerFooterBalance(int $consumerZoneId): float
    {
        return ConsumerLedgerController::computeAccountLedgerFooterBalance($consumerZoneId);
    }

    /**
     * Open = Prepared/Assigned/In Progress, or Completed/Verified with unpaid reading,
     * or explicitly forced schedule ids (payment's schedule).
     *
     * @param  list<int>  $forceScheduleIds
     * @return Collection<int, MeterReadingSchedule>
     */
    private static function loadOpenSchedules(int $consumerZoneId, array $forceScheduleIds): Collection
    {
        return MeterReadingSchedule::query()
            ->where('consumer_zone_id', $consumerZoneId)
            ->where(function ($q) use ($forceScheduleIds) {
                $q->whereIn('status', self::OPEN_STATUSES)
                    ->orWhere(function ($completed) {
                        $completed->whereIn('status', ['Completed', 'Verified'])
                            ->where(function ($reading) {
                                $reading->whereDoesntHave('downloadedReading')
                                    ->orWhereHas('downloadedReading', function ($dr) {
                                        $dr->whereNull('paid_at')
                                            ->where(function ($status) {
                                                $status->whereNull('status')
                                                    ->orWhereRaw('LOWER(status) <> ?', ['paid']);
                                            });
                                    });
                            });
                    });

                if ($forceScheduleIds !== []) {
                    $q->orWhereIn('id', $forceScheduleIds);
                }
            })
            ->with('downloadedReading')
            ->get();
    }

    /**
     * @return Collection<int, ConsumerLedger>
     */
    private static function unpaidBillingRows(int $consumerZoneId): Collection
    {
        return ConsumerLedger::query()
            ->where('consumer_zone_id', $consumerZoneId)
            ->whereIn('trans', ['BILLING', 'BILL'])
            ->where('billamount', '>', 0)
            ->whereNull('paid_at')
            ->with('schedule:id,bill_month,due_date')
            ->orderBy('date', 'asc')
            ->orderBy('id', 'asc')
            ->get();
    }

    /**
     * @param  Collection<int, ConsumerLedger>  $rows
     * @return array{0: Collection<int, ConsumerLedger>, 1: Collection<int, ConsumerLedger>}
     */
    private static function splitBillingByYear(Collection $rows): array
    {
        if ($rows->isEmpty()) {
            return [collect(), collect()];
        }

        $currentYear = (int) $rows->max(function (ConsumerLedger $row) {
            return (int) (self::billMonthFromRow($row)?->format('Y') ?? date('Y'));
        });

        $priorYear = $rows->filter(function (ConsumerLedger $row) use ($currentYear) {
            $rowYear = (int) (self::billMonthFromRow($row)?->format('Y') ?? $currentYear);

            return $rowYear < $currentYear;
        })->values();

        $currentYearRows = $rows->filter(function (ConsumerLedger $row) use ($currentYear) {
            $rowYear = (int) (self::billMonthFromRow($row)?->format('Y') ?? $currentYear);

            return $rowYear >= $currentYear;
        })->values();

        return [$priorYear, $currentYearRows];
    }

    private static function billMonthFromRow(ConsumerLedger $row): ?Carbon
    {
        if ($row->schedule && $row->schedule->bill_month) {
            return Carbon::parse($row->schedule->bill_month);
        }
        if (! empty($row->due_date)) {
            return Carbon::parse($row->due_date);
        }
        if (! empty($row->date)) {
            return Carbon::parse($row->date);
        }

        return null;
    }

    /**
     * @param  Collection<int, ConsumerLedger>  $billingRows
     */
    private static function markBillingRowsPaid(
        Collection $billingRows,
        string $paidAtIso,
        float $remaining,
        int $maxRows = PHP_INT_MAX
    ): float {
        $rowsMarked = 0;
        foreach ($billingRows as $billingRow) {
            if ($rowsMarked >= $maxRows) {
                break;
            }
            $principal = (float) ($billingRow->billamount ?? 0);
            $wmc = (float) ($billingRow->others ?? 0);
            $totalCharge = $principal + $wmc;
            if ($totalCharge <= 0) {
                continue;
            }
            if ($remaining + 0.009 >= $totalCharge) {
                $billingRow->paid_at = $paidAtIso;
                $billingRow->save();
                $remaining -= $totalCharge;
                $rowsMarked++;
            } else {
                break;
            }
        }

        return $remaining;
    }

    private static function markPenaltyLedgerRowsPaid(
        int $consumerZoneId,
        string $paidAtIso,
        float $remaining
    ): float {
        if ($remaining <= self::EPSILON) {
            return $remaining;
        }

        $unpaidPenaltyRows = ConsumerLedger::query()
            ->where('consumer_zone_id', $consumerZoneId)
            ->where('trans', 'PENALTY')
            ->where(function ($q) {
                $q->where('penalty', '>', 0)->orWhere('debit', '>', 0);
            })
            ->whereNull('paid_at')
            ->orderBy('date', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        foreach ($unpaidPenaltyRows as $penaltyRow) {
            $amt = (float) ($penaltyRow->penalty ?? 0);
            if ($amt <= 0) {
                $amt = (float) ($penaltyRow->debit ?? 0);
            }
            if ($amt <= 0) {
                continue;
            }
            if ($remaining + 0.009 >= $amt) {
                $penaltyRow->paid_at = $paidAtIso;
                $penaltyRow->save();

                $linkedPenaltyId = (int) ($penaltyRow->penalty_id ?? 0);
                if ($linkedPenaltyId > 0) {
                    $payload = ['paid_at' => $paidAtIso];
                    if (Schema::hasColumn('penalties', 'balance')) {
                        $payload['balance'] = 0;
                    }
                    Penalty::query()->where('id', $linkedPenaltyId)->update(
                        Penalty::filterTableAttributes($payload)
                    );
                }

                $remaining -= $amt;
            } else {
                break;
            }
        }

        return $remaining;
    }

    private static function markPenaltyModelRowsPaid(
        int $consumerZoneId,
        string $paidAtIso,
        float $remaining
    ): float {
        if ($remaining <= self::EPSILON || ! Schema::hasTable('penalties')) {
            return $remaining;
        }

        $unpaidPenaltyModels = Penalty::query()
            ->where('consumer_zone_id', $consumerZoneId)
            ->whereNull('paid_at')
            ->orderBy('date', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        foreach ($unpaidPenaltyModels as $p) {
            $amt = (float) ($p->penalty_amount ?? 0);
            if ($amt <= 0) {
                continue;
            }
            if ($remaining + 0.009 >= $amt) {
                $payload = ['paid_at' => $paidAtIso];
                if (Schema::hasColumn('penalties', 'balance')) {
                    $payload['balance'] = 0;
                }
                Penalty::query()->where('id', $p->id)->update(
                    Penalty::filterTableAttributes($payload)
                );
                $remaining -= $amt;
            } else {
                break;
            }
        }

        return $remaining;
    }
}
