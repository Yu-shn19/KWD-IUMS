<?php

namespace App\Services;

use App\Http\Controllers\ConsumerLedgerController;
use App\Models\ConsumerLedger;
use App\Models\ConsumerPayment;
use App\Models\Penalty;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

if (! function_exists(__NAMESPACE__.'\mr_col')) {
    function mr_col(string $name): string
    {
        return $name;
    }
}

class LedgerDmComponentsService
{
    /** Disconnection candidates: Meter Rental Arrears must be at least this amount. */
    public const DISCONNECTION_METER_RENTAL_ARREARS_THRESHOLD = 40.0;

    /**
     * Same Meter Rental Arrears figure used by Meter Reading Preparation.
     *
     * When $billYear is given, unpaid DM arrears / BILLING dated before that year are
     * Prior Years (prio_years); only the same year stays in Current Arrears.
     *
     * @param  array<int, int>  $consumerZoneIds
     * @return array<int, array{current_arrears: float, penalty: float, others: float, prio_years: float}>
     */
    public function computeForConsumers(array $consumerZoneIds, ?int $billYear = null): array
    {
        $consumerZoneIds = array_values(array_filter(array_map('intval', $consumerZoneIds)));
        if ($consumerZoneIds === []) {
            return [];
        }

        return $this->applyPaymentAndBillingCarryToDmComponents(
            $consumerZoneIds,
            $this->getLedgerDmComponentsByConsumer($consumerZoneIds, $billYear),
            $billYear
        );
    }

    /**
     * Calendar year of a bill month / date string (null when unparseable).
     */
    public static function billYearFromDate(mixed $billMonth): ?int
    {
        if ($billMonth === null || $billMonth === '') {
            return null;
        }

        try {
            return (int) Carbon::parse($billMonth)->format('Y');
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Meter Rental Arrears ← others after DM + unpaid BILLING WMC − payments.
     *
     * @param  array<int, int>  $consumerZoneIds
     * @return array<int, float>
     */
    public function meterRentalArrearsByConsumer(array $consumerZoneIds): array
    {
        $result = [];
        foreach ($this->computeForConsumers($consumerZoneIds) as $cid => $components) {
            $result[(int) $cid] = round((float) ($components['others'] ?? 0), 2);
        }

        return $result;
    }

    public function isEligibleForDisconnectionByMeterRentalArrears(float $meterRentalArrears): bool
    {
        return round($meterRentalArrears, 2) >= self::DISCONNECTION_METER_RENTAL_ARREARS_THRESHOLD;
    }

    /**
     * Payment Breakdown Current Penalty: past (DM / schedule.penalty) + current (posted surcharges).
     * Prefers the full ledger DM+PENALTY unpaid total when it already covers the schedule;
     * otherwise adds schedule past + unpaid posted penalty so past is never absorbed into arrears.
     */
    public function unpaidPenaltyForPaymentBreakdown(int $consumerZoneId, float $schedulePenalty = 0.0): float
    {
        if ($consumerZoneId <= 0) {
            return round(max(0.0, $schedulePenalty), 2);
        }

        $schedulePenalty = round(max(0.0, $schedulePenalty), 2);
        $components = $this->computeForConsumers([$consumerZoneId]);
        $ledgerPenalty = round((float) ($components[$consumerZoneId]['penalty'] ?? 0), 2);
        $postedPenalty = Penalty::unpaidAmountForConsumer($consumerZoneId);

        // Ledger already has past DM + current PENALTY rows (minus payments).
        if ($ledgerPenalty + 0.009 >= $schedulePenalty) {
            return $ledgerPenalty;
        }

        // Schedule still has past that ledger has not fully reflected — add current posted on top.
        return round($schedulePenalty + $postedPenalty, 2);
    }

    /**
     * Ledger DM breakdown used by Meter Reading Preparation.
     * Arrears ← current_arrears; Penalty ← penalty (DM + PENALTY rows);
     * Meter Rental Arrears ← others on DM only; Prior Years ← prio_years (PY).
     *
     * @param  array<int, int>  $consumerZoneIds
     * @return array<int, array{current_arrears: float, penalty: float, others: float, prio_years: float}>
     */
    public function getLedgerDmComponentsByConsumer(array $consumerZoneIds, ?int $billYear = null): array
    {
        $consumerZoneIds = array_values(array_filter(array_map('intval', $consumerZoneIds)));
        if ($consumerZoneIds === []) {
            return [];
        }

        $hasPrioYears = Schema::hasColumn('consumer_ledgers', 'prio_years');
        $hasCurrentArrears = Schema::hasColumn('consumer_ledgers', 'current_arrears');

        $query = ConsumerLedger::query()
            ->whereIn(mr_col('consumer_zone_id'), $consumerZoneIds)
            ->whereRaw("UPPER(TRIM(trans)) IN ('DM', 'PENALTY')");

        ConsumerLedgerController::applyVisibleLedgerScope($query);

        $isDm = "UPPER(TRIM(trans)) = 'DM'";
        $rowDate = 'COALESCE(date, txtime, created_at)';
        $yearStart = $billYear !== null ? sprintf('%04d-01-01', $billYear) : null;
        $splitByYear = $yearStart !== null && $hasCurrentArrears;

        $currentArrearsBindings = [];
        $priorArrearsBindings = [];
        if ($splitByYear) {
            // DM Current Arrears dated before the bill year → Prior Years.
            $currentArrearsSql = "SUM(CASE WHEN {$isDm} AND NOT ({$rowDate} < ?) THEN COALESCE(current_arrears, 0) ELSE 0 END)";
            $currentArrearsBindings = [$yearStart];
            $priorArrearsSql = "SUM(CASE WHEN {$isDm} AND {$rowDate} < ? THEN COALESCE(current_arrears, 0) ELSE 0 END)";
            $priorArrearsBindings = [$yearStart];
        } else {
            $currentArrearsSql = $hasCurrentArrears
                ? "SUM(CASE WHEN {$isDm} THEN COALESCE(current_arrears, 0) ELSE 0 END)"
                : '0';
            $priorArrearsSql = '0';
        }
        $prioYearsSql = $hasPrioYears
            ? "SUM(CASE WHEN {$isDm} THEN COALESCE(prio_years, 0) ELSE 0 END)"
            : '0';
        $othersSql = "SUM(CASE WHEN {$isDm} THEN COALESCE(others, 0) ELSE 0 END)";
        $penaltySql = 'SUM(COALESCE(penalty, 0))';

        $rows = $query
            ->selectRaw('consumer_zone_id')
            ->selectRaw("{$currentArrearsSql} as current_arrears", $currentArrearsBindings)
            ->selectRaw("{$priorArrearsSql} as prior_year_arrears", $priorArrearsBindings)
            ->selectRaw("{$penaltySql} as penalty")
            ->selectRaw("{$othersSql} as others")
            ->selectRaw("{$prioYearsSql} as prio_years")
            ->groupBy(mr_col('consumer_zone_id'))
            ->get();

        $result = [];
        foreach ($rows as $row) {
            $priorYearArrears = round((float) ($row->prior_year_arrears ?? 0), 2);
            $result[(int) $row->consumer_zone_id] = [
                'current_arrears' => round((float) ($row->current_arrears ?? 0), 2),
                'penalty' => round((float) ($row->penalty ?? 0), 2),
                'others' => round((float) ($row->others ?? 0), 2),
                // Stored PY + DM arrears from earlier years.
                'prio_years' => round((float) ($row->prio_years ?? 0) + $priorYearArrears, 2),
                // Part of prio_years that came from earlier-year DM arrears (for payment allocation).
                'prior_year_arrears' => $priorYearArrears,
            ];
        }

        return $result;
    }

    /**
     * Next-month assign buckets:
     * - Subtract payments from the same column (Prior Years first via prio_years).
     * - Unpaid BILLING billamount → Current Arrears (not Prior Years).
     * - MR payments (current_mr + mr_arrears): FIFO — clear DM Others first, remainder → BILLING WMC.
     * - If a post-DM payment brought the ledger to ₱0, treat DM buckets as settled and
     *   only carry BILLING / payments after that payoff (fixes stale DM Others e.g. 40 → 20).
     *
     * @param  array<int, int>  $consumerZoneIds
     * @param  array<int, array{current_arrears: float, penalty: float, others: float, prio_years: float}>  $dmByConsumer
     * @return array<int, array{current_arrears: float, penalty: float, others: float, prio_years: float}>
     */
    public function applyPaymentAndBillingCarryToDmComponents(array $consumerZoneIds, array $dmByConsumer, ?int $billYear = null): array
    {
        $consumerZoneIds = array_values(array_filter(array_map('intval', $consumerZoneIds)));
        if ($consumerZoneIds === []) {
            return $dmByConsumer;
        }

        $dmContext = $this->latestDmContext($consumerZoneIds);
        $latestDmIdByConsumer = $dmContext['ids'];
        $dmCutoffByConsumer = $dmContext['cutoffs'];
        $clearedAtByConsumer = $this->lastPaidToZeroAfterDmByConsumer($consumerZoneIds, $dmCutoffByConsumer);

        $billingCarryByConsumer = $this->billingCarryTotalsByConsumer(
            $consumerZoneIds,
            $latestDmIdByConsumer,
            $dmCutoffByConsumer,
            $clearedAtByConsumer,
            $billYear
        );

        $paidByConsumer = $this->paymentsAfterDmByConsumer(
            $consumerZoneIds,
            $this->effectivePaymentCutoffs($dmCutoffByConsumer, $clearedAtByConsumer),
            array_keys($clearedAtByConsumer),
            $billYear
        );

        $penaltyAfterClearByConsumer = $this->penaltyPostedAfterClearByConsumer(
            $consumerZoneIds,
            $clearedAtByConsumer
        );

        foreach ($consumerZoneIds as $cid) {
            $clearedAt = $clearedAtByConsumer[$cid] ?? null;
            $dm = $dmByConsumer[$cid] ?? [
                'current_arrears' => 0.0,
                'penalty' => 0.0,
                'others' => 0.0,
                'prio_years' => 0.0,
            ];
            // Full payoff after DM settles the opening DM snapshot (incl. stale MR Others).
            if ($clearedAt !== null) {
                $dm = [
                    'current_arrears' => 0.0,
                    'penalty' => (float) ($penaltyAfterClearByConsumer[$cid] ?? 0),
                    'others' => 0.0,
                    'prio_years' => 0.0,
                ];
            }
            $paid = $paidByConsumer[$cid] ?? [
                'current_billing' => 0.0,
                'current_mr' => 0.0,
                'prio_years' => 0.0,
                'current_arrears' => 0.0,
                'current_penalty' => 0.0,
                'mr_arrears' => 0.0,
            ];
            $billing = $billingCarryByConsumer[$cid] ?? [
                'billamount' => 0.0,
                'prior_billamount' => 0.0,
                'others' => 0.0,
            ];

            if ($billYear !== null) {
                $yearSplit = $this->splitOutstandingByBillYear($dm, $billing, $paid);
                $unpaidCurrentBill = 0.0;
                $dm['prio_years'] = $yearSplit['prio_years'];
                $dm['current_arrears'] = $yearSplit['current_arrears'];
                $paid['prio_years'] = 0.0;
                $paid['current_arrears'] = 0.0;
            } else {
                $unpaidCurrentBill = round(max(0.0, $billing['billamount'] - ($paid['current_billing'] ?? 0)), 2);
            }

            // FIFO for Meter Rental: apply current_mr + mr_arrears to DM Others first,
            // then remainder to unpaid BILLING WMC (avoids leftover mr_arrears being discarded
            // while BILLING others stay full — e.g. 2039: paid 80 → DM 60 cleared → WMC left 40).
            $mrPaid = round((float) ($paid['current_mr'] ?? 0) + (float) ($paid['mr_arrears'] ?? 0), 2);
            $dmOthers = round((float) ($dm['others'] ?? 0), 2);
            $appliedToDmMr = round(min($dmOthers, $mrPaid), 2);
            $dmOthersLeft = round(max(0.0, $dmOthers - $appliedToDmMr), 2);
            $mrPaidLeftForWmc = round(max(0.0, $mrPaid - $appliedToDmMr), 2);
            $unpaidWmc = round(max(0.0, (float) ($billing['others'] ?? 0) - $mrPaidLeftForWmc), 2);

            $dmByConsumer[$cid] = [
                'prio_years' => round(max(0.0, (float) $dm['prio_years'] - ($paid['prio_years'] ?? 0)), 2),
                'current_arrears' => round(max(0.0, (float) $dm['current_arrears'] - ($paid['current_arrears'] ?? 0)) + $unpaidCurrentBill, 2),
                'penalty' => round(max(0.0, (float) $dm['penalty'] - ($paid['current_penalty'] ?? 0)), 2),
                'others' => round($dmOthersLeft + $unpaidWmc, 2),
            ];
        }

        return $dmByConsumer;
    }

    /**
     * Split unpaid DM arrears + BILLING into Prior Years (earlier calendar years) and
     * Current Arrears (same year as the bill month), after payments.
     *
     * Payments dated before the bill year settle earlier-year items first; payments in the
     * bill year settle same-year items first and any excess spills into earlier years.
     * Paid prio_years that exceeds stored PY spills into reclassified earlier-year arrears / billing.
     *
     * @param  array<string, mixed>  $dm
     * @param  array<string, mixed>  $billing
     * @param  array<string, mixed>  $paid
     * @return array{prio_years: float, current_arrears: float}
     */
    private function splitOutstandingByBillYear(array $dm, array $billing, array $paid): array
    {
        $dmPrioTotal = (float) ($dm['prio_years'] ?? 0);
        $dmArrearsPrior = min($dmPrioTotal, max(0.0, (float) ($dm['prior_year_arrears'] ?? 0)));
        $storedPy = max(0.0, $dmPrioTotal - $dmArrearsPrior);
        $dmArrearsCurrent = max(0.0, (float) ($dm['current_arrears'] ?? 0));

        $billingTotal = max(0.0, (float) ($billing['billamount'] ?? 0));
        $billingPrior = min($billingTotal, max(0.0, (float) ($billing['prior_billamount'] ?? 0)));
        $billingCurrent = max(0.0, $billingTotal - $billingPrior);

        $paidPy = max(0.0, (float) ($paid['prio_years'] ?? 0));
        $paidCb = max(0.0, (float) ($paid['current_billing'] ?? 0));
        $paidCa = max(0.0, (float) ($paid['current_arrears'] ?? 0));
        $paidCbBefore = min($paidCb, max(0.0, (float) ($paid['before_year_current_billing'] ?? 0)));
        $paidCaBefore = min($paidCa, max(0.0, (float) ($paid['before_year_current_arrears'] ?? 0)));
        $paidCbIn = $paidCb - $paidCbBefore;
        $paidCaIn = $paidCa - $paidCaBefore;

        // Billing: pre-year payments hit earlier-year bills; in-year payments hit same-year first.
        $billingPriorLeft = max(0.0, $billingPrior - $paidCbBefore);
        $billingCurrentLeft = max(0.0, $billingCurrent - $paidCbIn);
        $billingPriorLeft = max(0.0, $billingPriorLeft - max(0.0, $paidCbIn - $billingCurrent));

        // DM arrears: same rule.
        $arrearsPriorLeft = max(0.0, $dmArrearsPrior - $paidCaBefore);
        $arrearsCurrentLeft = max(0.0, $dmArrearsCurrent - $paidCaIn);
        $arrearsPriorLeft = max(0.0, $arrearsPriorLeft - max(0.0, $paidCaIn - $dmArrearsCurrent));

        // Stored PY first; extra PY payments clear reclassified earlier-year arrears / billing.
        $pyLeft = max(0.0, $storedPy - $paidPy);
        $excessPy = max(0.0, $paidPy - $storedPy);
        $takeArrears = min($arrearsPriorLeft, $excessPy);
        $arrearsPriorLeft -= $takeArrears;
        $excessPy -= $takeArrears;
        $billingPriorLeft = max(0.0, $billingPriorLeft - $excessPy);

        return [
            'prio_years' => round($pyLeft + $arrearsPriorLeft + $billingPriorLeft, 2),
            'current_arrears' => round($arrearsCurrentLeft + $billingCurrentLeft, 2),
        ];
    }

    /**
     * @param  array<int, Carbon>  $dmCutoffByConsumer
     * @param  array<int, Carbon>  $clearedAtByConsumer
     * @return array<int, Carbon>
     */
    private function effectivePaymentCutoffs(array $dmCutoffByConsumer, array $clearedAtByConsumer): array
    {
        $cutoffs = $dmCutoffByConsumer;
        foreach ($clearedAtByConsumer as $cid => $clearedAt) {
            $cid = (int) $cid;
            $existing = $cutoffs[$cid] ?? null;
            if ($existing === null || $clearedAt->gt($existing)) {
                $cutoffs[$cid] = $clearedAt;
            }
        }

        return $cutoffs;
    }

    /**
     * Latest ledger date where a PAYMENT brought running balance to ≤ 0 after the DM.
     *
     * @param  array<int, int>  $consumerZoneIds
     * @param  array<int, Carbon>  $dmCutoffByConsumer
     * @return array<int, Carbon>
     */
    private function lastPaidToZeroAfterDmByConsumer(array $consumerZoneIds, array $dmCutoffByConsumer): array
    {
        if ($consumerZoneIds === []) {
            return [];
        }

        $query = ConsumerLedger::query()
            ->whereIn(mr_col('consumer_zone_id'), $consumerZoneIds);
        ConsumerLedgerController::applyVisibleLedgerScope($query);
        ConsumerLedgerController::applyAccountLedgerDisplayOrder($query);
        $rows = $query->get([
            'id',
            'consumer_zone_id',
            'debit',
            'credit',
            'trans',
            'date',
            'txtime',
            'created_at',
        ]);

        $result = [];
        foreach ($rows->groupBy(fn ($row) => (int) $row->consumer_zone_id) as $cid => $ledgers) {
            $cid = (int) $cid;
            $running = 0.0;
            $lastZeroAt = null;
            $dmCutoff = $dmCutoffByConsumer[$cid] ?? null;

            foreach ($ledgers as $ledger) {
                $running = ConsumerLedgerController::nextRunningBalance($running, $ledger);
                $trans = strtoupper(trim((string) ($ledger->trans ?? '')));
                if ($trans !== 'PAYMENT' || $running > 0.009) {
                    continue;
                }

                $raw = $ledger->date ?? $ledger->txtime ?? $ledger->created_at;
                if (! $raw) {
                    continue;
                }
                try {
                    $at = Carbon::parse($raw);
                } catch (\Throwable $e) {
                    continue;
                }
                if ($dmCutoff && $at->lt($dmCutoff)) {
                    continue;
                }
                $lastZeroAt = $at;
            }

            if ($lastZeroAt !== null) {
                $result[$cid] = $lastZeroAt;
            }
        }

        return $result;
    }

    /**
     * @param  array<int, int>  $consumerZoneIds
     * @param  array<int, int>  $latestDmIdByConsumer
     * @param  array<int, Carbon>  $dmCutoffByConsumer
     * @param  array<int, Carbon>  $clearedAtByConsumer
     * @return array<int, array{billamount: float, prior_billamount: float, others: float}>
     */
    private function billingCarryTotalsByConsumer(
        array $consumerZoneIds,
        array $latestDmIdByConsumer,
        array $dmCutoffByConsumer,
        array $clearedAtByConsumer,
        ?int $billYear = null
    ): array {
        $billingCarryByConsumer = [];
        $rows = $this->billingCarryQuery($consumerZoneIds, $latestDmIdByConsumer, $dmCutoffByConsumer)
            ->get($this->billingCarryDetailColumns());

        foreach ($rows as $row) {
            $cid = (int) $row->consumer_zone_id;
            $clearedAt = $clearedAtByConsumer[$cid] ?? null;
            if ($clearedAt !== null) {
                $raw = $row->date ?? $row->txtime ?? $row->created_at;
                if (! $raw) {
                    continue;
                }
                try {
                    if (! Carbon::parse($raw)->gt($clearedAt)) {
                        continue;
                    }
                } catch (\Throwable $e) {
                    continue;
                }
            }

            if (! isset($billingCarryByConsumer[$cid])) {
                $billingCarryByConsumer[$cid] = [
                    'billamount' => 0.0,
                    'prior_billamount' => 0.0,
                    'others' => 0.0,
                ];
            }
            $billingCarryByConsumer[$cid]['billamount'] = round(
                $billingCarryByConsumer[$cid]['billamount'] + (float) ($row->billamount ?? 0),
                2
            );
            if ($billYear !== null && $this->ledgerRowIsBeforeYear($row, $billYear)) {
                $billingCarryByConsumer[$cid]['prior_billamount'] = round(
                    $billingCarryByConsumer[$cid]['prior_billamount'] + (float) ($row->billamount ?? 0),
                    2
                );
            }
            $billingCarryByConsumer[$cid]['others'] = round(
                $billingCarryByConsumer[$cid]['others'] + (float) ($row->others ?? 0),
                2
            );
        }

        return $billingCarryByConsumer;
    }

    /**
     * True when the ledger row's date falls in a calendar year before $year.
     */
    private function ledgerRowIsBeforeYear(object $row, int $year): bool
    {
        $raw = $row->date ?? $row->txtime ?? $row->created_at ?? null;
        if (! $raw) {
            return false;
        }

        try {
            return (int) Carbon::parse($raw)->format('Y') < $year;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * PENALTY rows posted after a paid-to-zero cutoff (DM penalty was settled by the payoff).
     *
     * @param  array<int, int>  $consumerZoneIds
     * @param  array<int, Carbon>  $clearedAtByConsumer
     * @return array<int, float>
     */
    private function penaltyPostedAfterClearByConsumer(array $consumerZoneIds, array $clearedAtByConsumer): array
    {
        if ($consumerZoneIds === [] || $clearedAtByConsumer === []) {
            return [];
        }

        $clearedIds = array_keys($clearedAtByConsumer);
        $query = ConsumerLedger::query()
            ->whereIn(mr_col('consumer_zone_id'), $clearedIds)
            ->whereRaw("UPPER(TRIM(trans)) = 'PENALTY'");
        ConsumerLedgerController::applyVisibleLedgerScope($query);
        $rows = $query->get(['consumer_zone_id', 'penalty', 'debit', 'date', 'txtime', 'created_at']);

        $result = [];
        foreach ($rows as $row) {
            $cid = (int) $row->consumer_zone_id;
            $clearedAt = $clearedAtByConsumer[$cid] ?? null;
            if ($clearedAt === null) {
                continue;
            }
            $raw = $row->date ?? $row->txtime ?? $row->created_at;
            if (! $raw) {
                continue;
            }
            try {
                if (! Carbon::parse($raw)->gt($clearedAt)) {
                    continue;
                }
            } catch (\Throwable $e) {
                continue;
            }
            $amt = (float) ($row->penalty ?? 0);
            if ($amt <= 0.009) {
                $amt = (float) ($row->debit ?? 0);
            }
            $result[$cid] = round(($result[$cid] ?? 0) + max(0.0, $amt), 2);
        }

        return $result;
    }

    /**
     * Take this bill month's posted water bill and WMC out of Arrears / MR Arrears.
     * The receipt prints those as Current Bill and Water Maintenance. Older unpaid
     * bills and the penalty stay where they are.
     *
     * @param  array<int, array{current_arrears: float, penalty: float, others: float, prio_years: float}>  $dmByConsumer
     * @param  array<int, array<int, int>>  $scheduleIdsByConsumer
     * @return array<int, array{current_arrears: float, penalty: float, others: float, prio_years: float, current_bill: float, current_meter_rental: float}>
     */
    public function peelPostedCycleForConsumers(
        array $dmByConsumer,
        string $billMonthYmd,
        array $scheduleIdsByConsumer = []
    ): array {
        $result = [];
        foreach ($dmByConsumer as $cid => $components) {
            $result[(int) $cid] = [
                'current_arrears' => round((float) ($components['current_arrears'] ?? 0), 2),
                'penalty' => round((float) ($components['penalty'] ?? 0), 2),
                'others' => round((float) ($components['others'] ?? 0), 2),
                'prio_years' => round((float) ($components['prio_years'] ?? 0), 2),
                'current_bill' => 0.0,
                'current_meter_rental' => 0.0,
            ];
        }

        $consumerZoneIds = array_values(array_filter(array_map('intval', array_keys($result))));
        if ($consumerZoneIds === [] || trim($billMonthYmd) === '') {
            return $result;
        }

        try {
            $cycleYm = Carbon::parse($billMonthYmd)->format('Y-m');
            $billYear = (int) Carbon::parse($billMonthYmd)->format('Y');
        } catch (\Throwable $e) {
            return $result;
        }

        $dmContext = $this->latestDmContext($consumerZoneIds);
        $rows = $this->billingCarryQuery($consumerZoneIds, $dmContext['ids'], $dmContext['cutoffs'])
            ->get($this->billingCarryDetailColumns());
        $rowsByConsumer = [];
        foreach ($rows as $row) {
            $rowsByConsumer[(int) $row->consumer_zone_id][] = $row;
        }

        $dmBase = $this->getLedgerDmComponentsByConsumer($consumerZoneIds, $billYear);
        $paidByConsumer = $this->paymentsAfterDmByConsumer($consumerZoneIds, $dmContext['cutoffs'], [], $billYear);

        foreach ($result as $cid => $components) {
            $priorBill = 0.0;
            $priorWmc = 0.0;
            $cycleBill = 0.0;
            $cycleWmc = 0.0;
            $scheduleIds = array_map('intval', $scheduleIdsByConsumer[$cid] ?? []);
            foreach ($rowsByConsumer[$cid] ?? [] as $row) {
                $bill = (float) ($row->billamount ?? 0);
                $wmc = (float) ($row->others ?? 0);
                if ($this->billingRowIsCurrentCycle($row, $cycleYm, $scheduleIds)) {
                    $cycleBill += $bill;
                    $cycleWmc += $wmc;
                } else {
                    // Earlier-year billing is Prior Years, not Current Arrears.
                    if (! $this->ledgerRowIsBeforeYear($row, $billYear)) {
                        $priorBill += $bill;
                    }
                    $priorWmc += $wmc;
                }
            }
            $cycleBill = round($cycleBill, 2);
            $cycleWmc = round($cycleWmc, 2);
            $priorBill = round($priorBill, 2);
            $priorWmc = round($priorWmc, 2);
            if ($cycleBill <= 0.009 && $cycleWmc <= 0.009) {
                continue;
            }

            $paid = $paidByConsumer[$cid] ?? [];
            $paidArrearsInYear = max(
                0.0,
                (float) ($paid['current_arrears'] ?? 0) - (float) ($paid['before_year_current_arrears'] ?? 0)
            );
            $dmNetArrears = round(max(
                0.0,
                (float) ($dmBase[$cid]['current_arrears'] ?? 0) - $paidArrearsInYear
            ), 2);
            $dmNetOthers = round(max(
                0.0,
                (float) ($dmBase[$cid]['others'] ?? 0) - (float) ($paid['mr_arrears'] ?? 0)
            ), 2);

            $arrears = (float) $components['current_arrears'];
            $others = (float) $components['others'];
            $billingInArrears = round(max(0.0, $arrears - min($dmNetArrears, max(0.0, $arrears))), 2);
            $billingInOthers = round(max(0.0, $others - min($dmNetOthers, max(0.0, $others))), 2);
            $peelBill = round(min($cycleBill, max(0.0, $billingInArrears - $priorBill)), 2);
            $peelWmc = round(min($cycleWmc, max(0.0, $billingInOthers - $priorWmc)), 2);

            $result[$cid]['current_arrears'] = round(max(0.0, $arrears - $peelBill), 2);
            $result[$cid]['others'] = round(max(0.0, $others - $peelWmc), 2);
            $result[$cid]['current_bill'] = $peelBill;
            $result[$cid]['current_meter_rental'] = $peelWmc;
        }

        return $result;
    }

    /**
     * @param  array<int, int>  $consumerZoneIds
     * @return array{ids: array<int, int>, cutoffs: array<int, Carbon>}
     */
    private function latestDmContext(array $consumerZoneIds): array
    {
        $latestDmIdByConsumer = ConsumerLedger::query()
            ->whereIn(mr_col('consumer_zone_id'), $consumerZoneIds)
            ->whereRaw("UPPER(TRIM(trans)) = 'DM'");
        ConsumerLedgerController::applyVisibleLedgerScope($latestDmIdByConsumer);
        $latestDmIdByConsumer = $latestDmIdByConsumer
            ->selectRaw('consumer_zone_id, MAX(id) as max_id')
            ->groupBy(mr_col('consumer_zone_id'))
            ->pluck('max_id', 'consumer_zone_id')
            ->all();

        $ids = [];
        foreach ($latestDmIdByConsumer as $cid => $maxId) {
            $ids[(int) $cid] = (int) $maxId;
        }

        $cutoffs = [];
        if ($ids !== []) {
            $dmRows = ConsumerLedger::query()
                ->whereIn(mr_col('id'), array_values($ids))
                ->get(['id', 'consumer_zone_id', 'txtime', 'date', 'created_at']);
            foreach ($dmRows as $dmRow) {
                $cutoff = $dmRow->txtime ?? $dmRow->date ?? $dmRow->created_at;
                if ($cutoff) {
                    $cutoffs[(int) $dmRow->consumer_zone_id] = Carbon::parse($cutoff);
                }
            }
        }

        return ['ids' => $ids, 'cutoffs' => $cutoffs];
    }

    /**
     * @param  array<int, int>  $consumerZoneIds
     * @param  array<int, int>  $latestDmIdByConsumer
     * @param  array<int, Carbon>  $dmCutoffByConsumer
     */
    private function billingCarryQuery(array $consumerZoneIds, array $latestDmIdByConsumer, array $dmCutoffByConsumer)
    {
        $billingQuery = ConsumerLedger::query()
            ->whereIn(mr_col('consumer_zone_id'), $consumerZoneIds)
            ->whereRaw("UPPER(TRIM(trans)) = 'BILLING'");
        ConsumerLedgerController::applyVisibleLedgerScope($billingQuery);
        if ($latestDmIdByConsumer !== []) {
            // Include BILLING after the DM by id OR by date (DM rows are sometimes inserted later with a backdated date).
            $billingQuery->where(function ($q) use ($latestDmIdByConsumer, $dmCutoffByConsumer, $consumerZoneIds) {
                $withDm = [];
                foreach ($consumerZoneIds as $cid) {
                    if (isset($latestDmIdByConsumer[$cid])) {
                        $dmId = $latestDmIdByConsumer[$cid];
                        $cutoff = $dmCutoffByConsumer[$cid] ?? null;
                        $q->orWhere(function ($inner) use ($cid, $dmId, $cutoff) {
                            $inner->where(mr_col('consumer_zone_id'), $cid)
                                ->where(function ($afterDm) use ($dmId, $cutoff) {
                                    $afterDm->where(mr_col('id'), '>', $dmId);
                                    if ($cutoff) {
                                        $afterDm->orWhereDate(mr_col('date'), '>', $cutoff->format('Y-m-d'));
                                    }
                                });
                        });
                        $withDm[] = $cid;
                    }
                }
                $withoutDm = array_values(array_diff($consumerZoneIds, $withDm));
                if ($withoutDm !== []) {
                    $q->orWhereIn(mr_col('consumer_zone_id'), $withoutDm);
                }
            });
        }

        return $billingQuery;
    }

    /**
     * @return list<string>
     */
    private function billingCarryDetailColumns(): array
    {
        $columns = ['id', 'consumer_zone_id', 'date', 'txtime', 'created_at', 'billamount', 'others'];
        if (Schema::hasColumn('consumer_ledgers', 'schedule_id')) {
            $columns[] = 'schedule_id';
        }

        return $columns;
    }

    /**
     * @param  list<int>  $scheduleIds
     */
    private function billingRowIsCurrentCycle(object $row, string $cycleYm, array $scheduleIds): bool
    {
        $scheduleId = (int) ($row->schedule_id ?? 0);
        if ($scheduleId > 0 && in_array($scheduleId, $scheduleIds, true)) {
            return true;
        }

        $raw = $row->date ?? $row->txtime ?? $row->created_at ?? null;
        if (! $raw) {
            return false;
        }

        try {
            return Carbon::parse($raw)->format('Y-m') === $cycleYm;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * @param  array<int, int>  $consumerZoneIds
     * @param  array<int, Carbon>  $dmCutoffByConsumer
     * @param  array<int, int|string>  $exclusiveCutoffConsumerIds  For paid-to-zero cutoffs: exclude payments on/before cutoff
     * @return array<int, array{current_billing: float, current_mr: float, prio_years: float, current_arrears: float, current_penalty: float, mr_arrears: float}>
     */
    private function paymentsAfterDmByConsumer(
        array $consumerZoneIds,
        array $dmCutoffByConsumer,
        array $exclusiveCutoffConsumerIds = [],
        ?int $billYear = null
    ): array {
        $paidByConsumer = [];
        if ($consumerZoneIds === [] || ! Schema::hasTable('consumer_payments')) {
            return $paidByConsumer;
        }

        $exclusiveIds = array_map('intval', $exclusiveCutoffConsumerIds);

        $paymentQuery = ConsumerPayment::query()
            ->whereIn(ConsumerPayment::consumerZoneIdColumn(), $consumerZoneIds)
            ->where(mr_col('payment_amount'), '>', 0)
            ->where(function ($q) {
                $q->whereNull(mr_col('remarks'))
                    ->orWhere(mr_col('remarks'), 'not like', 'Cancelled OR#%');
            });
        foreach ($paymentQuery->get() as $payment) {
            $cid = (int) ($payment->consumer_zone_id ?? $payment->consumer_id ?? 0);
            if ($cid <= 0 || ! in_array($cid, $consumerZoneIds, true)) {
                continue;
            }
            $cutoff = $dmCutoffByConsumer[$cid] ?? null;
            $paidAt = $payment->paid_at ?? $payment->created_at;
            if ($cutoff && $paidAt) {
                $paidAtCarbon = Carbon::parse($paidAt);
                $exclusive = in_array($cid, $exclusiveIds, true);
                // Paid-to-zero cutoff: exclude the clearing payment itself (compare by calendar date —
                // paid_at often has a time later the same day as ledger date 00:00:00).
                if ($exclusive) {
                    if ($paidAtCarbon->toDateString() <= $cutoff->toDateString()) {
                        continue;
                    }
                } elseif ($paidAtCarbon->lt($cutoff)) {
                    continue;
                }
            }
            if (! isset($paidByConsumer[$cid])) {
                $paidByConsumer[$cid] = [
                    'current_billing' => 0.0,
                    'current_mr' => 0.0,
                    'prio_years' => 0.0,
                    'current_arrears' => 0.0,
                    'current_penalty' => 0.0,
                    'mr_arrears' => 0.0,
                ];
            }
            $paidByConsumer[$cid]['current_billing'] += (float) ($payment->current_billing ?? 0);
            $paidByConsumer[$cid]['current_mr'] += (float) ($payment->current_mr ?? 0);
            $paidByConsumer[$cid]['prio_years'] += (float) ($payment->prio_years ?? 0);
            $paidByConsumer[$cid]['current_arrears'] += (float) ($payment->current_arrears ?? 0);
            $paidByConsumer[$cid]['current_penalty'] += (float) ($payment->current_penalty ?? 0);
            $paidByConsumer[$cid]['mr_arrears'] += (float) ($payment->mr_arrears ?? 0);

            if ($billYear !== null) {
                $paidByConsumer[$cid]['before_year_current_billing'] ??= 0.0;
                $paidByConsumer[$cid]['before_year_current_arrears'] ??= 0.0;
                if ($paidAt && (int) Carbon::parse($paidAt)->format('Y') < $billYear) {
                    $paidByConsumer[$cid]['before_year_current_billing'] += (float) ($payment->current_billing ?? 0);
                    $paidByConsumer[$cid]['before_year_current_arrears'] += (float) ($payment->current_arrears ?? 0);
                }
            }
        }

        return $paidByConsumer;
    }

    /**
     * Keep PY / Arrears / Penalty / MR Arrears breakdown; only nudge buckets so the sum
     * matches live ledger Current Balance. Never collapse everything into Arrears.
     *
     * @return array{current_arrears: float, penalty: float, others: float, prio_years: float}
     */
    public function reconcileOutstandingToLedgerBalance(
        float $currentArrears,
        float $penalty,
        float $others,
        float $prioYears,
        float $ledgerBalance,
        float $currentBill = 0.0,
        float $currentMeterRental = 0.0,
        bool $shortfallToPriorYears = false
    ): array {
        $buckets = [
            'prio_years' => round(max(0.0, $prioYears), 2),
            'current_arrears' => round(max(0.0, $currentArrears), 2),
            'penalty' => round(max(0.0, $penalty), 2),
            'others' => round(max(0.0, $others), 2),
            'current_billing' => round(max(0.0, $currentBill), 2),
            'current_meter_rental' => round(max(0.0, $currentMeterRental), 2),
        ];

        if ($ledgerBalance < -0.009) {
            return [
                'current_arrears' => round($ledgerBalance, 2),
                'penalty' => 0.0,
                'others' => 0.0,
                'prio_years' => 0.0,
            ];
        }

        $target = round(max(0.0, $ledgerBalance), 2);
        $sum = round(array_sum($buckets), 2);

        if ($sum > $target + 0.009) {
            $excess = round($sum - $target, 2);
            // Reduce current bill first, then arrears — keep PY / penalty / MR as long as possible.
            // Year-aware mode: earlier-year debt is the stale bucket, so trim PY before Meter Rental Arrears.
            $trimOrder = $shortfallToPriorYears
                ? ['current_billing', 'current_arrears', 'prio_years', 'others', 'current_meter_rental', 'penalty']
                : ['current_billing', 'current_arrears', 'others', 'prio_years', 'current_meter_rental', 'penalty'];
            foreach ($trimOrder as $key) {
                if ($excess <= 0.009) {
                    break;
                }
                $deduct = min($buckets[$key], $excess);
                $buckets[$key] = round($buckets[$key] - $deduct, 2);
                $excess = round($excess - $deduct, 2);
            }
        } elseif ($sum + 0.009 < $target) {
            // Shortfall goes to Arrears only (does not wipe other lines).
            // Year-aware mode: with no same-year arrears, the untracked balance is from earlier years → Prior Years.
            $shortfall = round($target - $sum, 2);
            if ($shortfallToPriorYears && $buckets['current_arrears'] <= 0.009) {
                $buckets['prio_years'] = round($buckets['prio_years'] + $shortfall, 2);
            } else {
                $buckets['current_arrears'] = round($buckets['current_arrears'] + $shortfall, 2);
            }
        }

        return [
            'current_arrears' => round((float) $buckets['current_arrears'], 2),
            'penalty' => round((float) $buckets['penalty'], 2),
            'others' => round((float) $buckets['others'], 2),
            'prio_years' => round((float) $buckets['prio_years'], 2),
        ];
    }
}
