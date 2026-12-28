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
     * Walks each account's visible ledger: charges add buckets; each PAYMENT applies the
     * linked consumer_payments breakdown (current_penalty, mr_arrears, current_arrears, …)
     * so last-payment allocations decide whether Penalty / MR Arrears remain unpaid.
     *
     * @param  array<int, int>  $consumerZoneIds
     * @return array<int, array{current_arrears: float, penalty: float, others: float, prio_years: float}>
     */
    public function computeForConsumers(array $consumerZoneIds): array
    {
        $consumerZoneIds = array_values(array_filter(array_map('intval', $consumerZoneIds)));
        if ($consumerZoneIds === []) {
            return [];
        }

        return $this->computeOutstandingFromLedgerWalk($consumerZoneIds);
    }

    /**
     * Rebuild Arrears / Penalty / MR Arrears / Prior Years from ledger + payment allocations.
     *
     * @param  array<int, int>  $consumerZoneIds
     * @return array<int, array{current_arrears: float, penalty: float, others: float, prio_years: float}>
     */
    public function computeOutstandingFromLedgerWalk(array $consumerZoneIds): array
    {
        $consumerZoneIds = array_values(array_filter(array_map('intval', $consumerZoneIds)));
        $result = [];
        foreach ($consumerZoneIds as $cid) {
            $result[$cid] = [
                'current_arrears' => 0.0,
                'penalty' => 0.0,
                'others' => 0.0,
                'prio_years' => 0.0,
            ];
        }
        if ($consumerZoneIds === []) {
            return $result;
        }

        $hasPrioYears = Schema::hasColumn('consumer_ledgers', 'prio_years');
        $hasCurrentArrears = Schema::hasColumn('consumer_ledgers', 'current_arrears');
        $hasPaymentFk = Schema::hasColumn('consumer_ledgers', 'consumer_payment_id');

        $query = ConsumerLedger::query()
            ->whereIn(mr_col('consumer_zone_id'), $consumerZoneIds);
        ConsumerLedgerController::applyVisibleLedgerScope($query);
        ConsumerLedgerController::applyAccountLedgerDisplayOrder($query);

        $columns = ['id', 'consumer_zone_id', 'trans', 'billamount', 'others', 'penalty', 'debit', 'credit', 'reference'];
        if ($hasCurrentArrears) {
            $columns[] = 'current_arrears';
        }
        if ($hasPrioYears) {
            $columns[] = 'prio_years';
        }
        if ($hasPaymentFk) {
            $columns[] = 'consumer_payment_id';
        }

        $paymentsById = $this->paymentsByIdForConsumers($consumerZoneIds);

        $buckets = [];
        foreach ($consumerZoneIds as $cid) {
            $buckets[$cid] = [
                'water' => 0.0,
                'wmc' => 0.0,
                'penalty' => 0.0,
                'prio_years' => 0.0,
            ];
        }

        foreach ($query->get($columns) as $row) {
            $cid = (int) $row->consumer_zone_id;
            if (! isset($buckets[$cid])) {
                continue;
            }
            $trans = strtoupper(trim((string) ($row->trans ?? '')));
            if ($trans === 'DM') {
                $buckets[$cid]['water'] += $hasCurrentArrears ? (float) ($row->current_arrears ?? 0) : 0.0;
                $buckets[$cid]['wmc'] += (float) ($row->others ?? 0);
                $buckets[$cid]['penalty'] += (float) ($row->penalty ?? 0);
                $buckets[$cid]['prio_years'] += $hasPrioYears ? (float) ($row->prio_years ?? 0) : 0.0;
            } elseif ($trans === 'BILLING' || $trans === 'BILL') {
                $buckets[$cid]['water'] += (float) ($row->billamount ?? 0);
                $buckets[$cid]['wmc'] += (float) ($row->others ?? 0);
            } elseif ($trans === 'PENALTY') {
                $pen = (float) ($row->penalty ?? 0);
                if ($pen <= 0.009) {
                    $pen = (float) ($row->debit ?? 0);
                }
                $buckets[$cid]['penalty'] += $pen;
            } elseif ($trans === 'PAYMENT' || $trans === 'CM') {
                $credit = round((float) ($row->credit ?? 0), 2);
                if ($credit <= 0.009) {
                    $credit = round(abs((float) ($row->debit ?? 0)), 2);
                }
                if ($credit <= 0.009) {
                    continue;
                }
                $payment = $this->resolvePaymentForLedgerRow($row, $paymentsById);
                $buckets[$cid] = $this->applyPaymentAllocationToBuckets($buckets[$cid], $credit, $payment, $row);
            }
        }

        foreach ($buckets as $cid => $b) {
            $water = round((float) $b['water'], 2);
            $result[(int) $cid] = [
                // Negative water = advance (same convention used by prepare/reconcile).
                'current_arrears' => $water,
                'penalty' => round(max(0.0, (float) $b['penalty']), 2),
                'others' => round(max(0.0, (float) $b['wmc']), 2),
                'prio_years' => round(max(0.0, (float) $b['prio_years']), 2),
            ];
        }

        return $result;
    }

    /**
     * @param  array<int, int>  $consumerZoneIds
     * @return array<int, ConsumerPayment>
     */
    private function paymentsByIdForConsumers(array $consumerZoneIds): array
    {
        if ($consumerZoneIds === [] || ! Schema::hasTable('consumer_payments')) {
            return [];
        }

        $byId = [];
        $query = ConsumerPayment::query()
            ->whereIn(ConsumerPayment::consumerZoneIdColumn(), $consumerZoneIds)
            ->where(mr_col('payment_amount'), '>', 0)
            ->where(function ($q) {
                $q->whereNull(mr_col('remarks'))
                    ->orWhere(mr_col('remarks'), 'not like', 'Cancelled OR#%');
            });
        foreach ($query->get() as $payment) {
            $byId[(int) $payment->id] = $payment;
        }

        return $byId;
    }

    /**
     * @param  array<int, ConsumerPayment>  $paymentsById
     */
    private function resolvePaymentForLedgerRow(object $row, array $paymentsById): ?ConsumerPayment
    {
        $paymentId = (int) ($row->consumer_payment_id ?? 0);
        if ($paymentId > 0 && isset($paymentsById[$paymentId])) {
            return $paymentsById[$paymentId];
        }

        $reference = trim((string) ($row->reference ?? ''));
        if ($reference === '') {
            return null;
        }
        $or = str_replace('-SC', '', $reference);
        foreach ($paymentsById as $payment) {
            if (trim((string) ($payment->or_number ?? '')) === $or) {
                return $payment;
            }
        }

        return null;
    }

    /**
     * Apply one receipt to running outstanding using consumer_payments particulars when present.
     * That preserves last-payment Penalty / MR Arrears allocations instead of folding MR into arrears.
     *
     * @param  array{water: float, wmc: float, penalty: float, prio_years: float}  $buckets
     * @return array{water: float, wmc: float, penalty: float, prio_years: float}
     */
    private function applyPaymentAllocationToBuckets(
        array $buckets,
        float $credit,
        ?ConsumerPayment $payment,
        object $ledgerRow
    ): array {
        $credit = round(max(0.0, $credit), 2);
        if ($credit <= 0.009) {
            return $buckets;
        }

        $plan = [
            'penalty' => 0.0,
            'prio_years' => 0.0,
            'wmc' => 0.0,
            'water' => 0.0,
        ];

        if ($payment) {
            $plan['penalty'] = round(max(0.0, (float) ($payment->current_penalty ?? 0)), 2);
            $plan['prio_years'] = round(max(0.0, (float) ($payment->prio_years ?? 0)), 2);
            $plan['wmc'] = round(
                max(0.0, (float) ($payment->mr_arrears ?? 0)) + max(0.0, (float) ($payment->current_mr ?? 0)),
                2
            );
            $plan['water'] = round(
                max(0.0, (float) ($payment->current_arrears ?? 0)) + max(0.0, (float) ($payment->current_billing ?? 0)),
                2
            );
        } else {
            // Fallback: ledger PAYMENT.penalty column, then remainder to water (not MR).
            $plan['penalty'] = round(max(0.0, (float) ($ledgerRow->penalty ?? 0)), 2);
            $plan['water'] = round(max(0.0, $credit - $plan['penalty']), 2);
        }

        $applied = 0.0;
        foreach (['penalty', 'prio_years', 'wmc', 'water'] as $key) {
            $want = round((float) ($plan[$key] ?? 0), 2);
            if ($want <= 0.009 || $credit - $applied <= 0.009) {
                continue;
            }
            $take = round(min(max(0.0, $buckets[$key]), $want, $credit - $applied), 2);
            $buckets[$key] = round($buckets[$key] - $take, 2);
            $applied = round($applied + $take, 2);
        }

        // Leftover credit → water/advance only. Do not clear MR unless the receipt’s
        // mr_arrears / current_mr lines said so (e.g. last payment paid 40 MR, not all).
        $left = round($credit - $applied, 2);
        if ($left > 0.009) {
            $buckets['water'] = round($buckets['water'] - $left, 2);
        }

        return $buckets;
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
     * Latest ledger row that cleared or overpaid the account (balance ≤ 0).
     *
     * @param  array<int, int>  $consumerZoneIds
     * @return array<int, array{id: int, balance: float, at: ?Carbon}>
     */
    public function latestSettlementByConsumer(array $consumerZoneIds): array
    {
        $consumerZoneIds = array_values(array_filter(array_map('intval', $consumerZoneIds)));
        if ($consumerZoneIds === []) {
            return [];
        }

        $query = ConsumerLedger::query()
            ->whereIn(mr_col('consumer_zone_id'), $consumerZoneIds)
            ->whereNotNull(mr_col('balance'))
            ->whereRaw('balance <= 0.009');
        ConsumerLedgerController::applyVisibleLedgerScope($query);

        $rows = $query
            ->orderBy(mr_col('consumer_zone_id'))
            ->orderByDesc(mr_col('id'))
            ->get(['id', 'consumer_zone_id', 'balance', 'txtime', 'date', 'created_at']);

        $result = [];
        foreach ($rows as $row) {
            $cid = (int) $row->consumer_zone_id;
            if (isset($result[$cid])) {
                continue;
            }
            $at = $row->txtime ?? $row->date ?? $row->created_at;
            $result[$cid] = [
                'id' => (int) $row->id,
                'balance' => round((float) ($row->balance ?? 0), 2),
                'at' => $at ? Carbon::parse($at) : null,
            ];
        }

        return $result;
    }

    /**
     * Outstanding buckets from charges after the latest settlement only.
     * Ignores pre-settlement DM / penalties / mis-bucketed payment allocations.
     *
     * @param  array<int, int>  $consumerZoneIds
     * @return array<int, array{current_arrears: float, penalty: float, others: float, prio_years: float}>
     */
    public function computeOutstandingAfterSettlements(array $consumerZoneIds): array
    {
        $settlements = $this->latestSettlementByConsumer($consumerZoneIds);
        if ($settlements === []) {
            return [];
        }

        $settledIds = array_map('intval', array_keys($settlements));
        $hasPrioYears = Schema::hasColumn('consumer_ledgers', 'prio_years');
        $hasCurrentArrears = Schema::hasColumn('consumer_ledgers', 'current_arrears');

        $ledgerQuery = ConsumerLedger::query()
            ->whereIn(mr_col('consumer_zone_id'), $settledIds);
        ConsumerLedgerController::applyVisibleLedgerScope($ledgerQuery);
        $columns = ['id', 'consumer_zone_id', 'trans', 'billamount', 'others', 'penalty', 'debit'];
        if ($hasCurrentArrears) {
            $columns[] = 'current_arrears';
        }
        if ($hasPrioYears) {
            $columns[] = 'prio_years';
        }
        $rowsByConsumer = [];
        foreach ($ledgerQuery->orderBy(mr_col('id'))->get($columns) as $row) {
            $rowsByConsumer[(int) $row->consumer_zone_id][] = $row;
        }

        $cutoffs = [];
        foreach ($settlements as $cid => $settlement) {
            if (! empty($settlement['at'])) {
                $cutoffs[(int) $cid] = $settlement['at'];
            }
        }
        // Payments on/before settlement are already reflected in the settled balance.
        $paidByConsumer = $this->paymentsStrictlyAfterCutoffByConsumer($settledIds, $cutoffs);

        $result = [];
        foreach ($settlements as $cid => $settlement) {
            $cid = (int) $cid;
            $settlementId = (int) $settlement['id'];
            $advance = round(max(0.0, -1 * (float) $settlement['balance']), 2);

            $water = 0.0;
            $wmc = 0.0;
            $penalty = 0.0;
            $prioYears = 0.0;

            foreach ($rowsByConsumer[$cid] ?? [] as $row) {
                if ((int) $row->id <= $settlementId) {
                    continue;
                }
                $trans = strtoupper(trim((string) ($row->trans ?? '')));
                if ($trans === 'BILLING' || $trans === 'BILL') {
                    $water += (float) ($row->billamount ?? 0);
                    $wmc += (float) ($row->others ?? 0);
                } elseif ($trans === 'PENALTY') {
                    $pen = (float) ($row->penalty ?? 0);
                    if ($pen <= 0.009) {
                        $pen = (float) ($row->debit ?? 0);
                    }
                    $penalty += $pen;
                } elseif ($trans === 'DM') {
                    $water += $hasCurrentArrears ? (float) ($row->current_arrears ?? 0) : 0.0;
                    $wmc += (float) ($row->others ?? 0);
                    $penalty += (float) ($row->penalty ?? 0);
                    $prioYears += $hasPrioYears ? (float) ($row->prio_years ?? 0) : 0.0;
                }
            }

            $paid = $paidByConsumer[$cid] ?? [
                'current_billing' => 0.0,
                'current_mr' => 0.0,
                'prio_years' => 0.0,
                'current_arrears' => 0.0,
                'current_penalty' => 0.0,
                'mr_arrears' => 0.0,
            ];

            $water = round(max(0.0, $water - (float) ($paid['current_billing'] ?? 0) - (float) ($paid['current_arrears'] ?? 0)), 2);
            $wmc = round(max(0.0, $wmc - (float) ($paid['current_mr'] ?? 0) - (float) ($paid['mr_arrears'] ?? 0)), 2);
            $penalty = round(max(0.0, $penalty - (float) ($paid['current_penalty'] ?? 0)), 2);
            $prioYears = round(max(0.0, $prioYears - (float) ($paid['prio_years'] ?? 0)), 2);

            // Advance from overpayment applies to principal first, then MR, then PY, then penalty.
            foreach ([&$water, &$wmc, &$prioYears, &$penalty] as &$bucket) {
                if ($advance <= 0.009) {
                    break;
                }
                $take = min($bucket, $advance);
                $bucket = round($bucket - $take, 2);
                $advance = round($advance - $take, 2);
            }
            unset($bucket);

            $result[$cid] = [
                'current_arrears' => round(max(0.0, $water), 2),
                'penalty' => round(max(0.0, $penalty), 2),
                'others' => round(max(0.0, $wmc), 2),
                'prio_years' => round(max(0.0, $prioYears), 2),
            ];
        }

        return $result;
    }

    /**
     * Ledger DM breakdown used by Meter Reading Preparation.
     * Arrears ← current_arrears; Penalty ← penalty (DM + PENALTY rows);
     * Meter Rental Arrears ← others on DM only; Prior Years ← prio_years (PY).
     *
     * @param  array<int, int>  $consumerZoneIds
     * @return array<int, array{current_arrears: float, penalty: float, others: float, prio_years: float}>
     */
    public function getLedgerDmComponentsByConsumer(array $consumerZoneIds): array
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

        $currentArrearsSql = $hasCurrentArrears
            ? "SUM(CASE WHEN UPPER(TRIM(trans)) = 'DM' THEN COALESCE(current_arrears, 0) ELSE 0 END)"
            : '0';
        $prioYearsSql = $hasPrioYears
            ? "SUM(CASE WHEN UPPER(TRIM(trans)) = 'DM' THEN COALESCE(prio_years, 0) ELSE 0 END)"
            : '0';
        $othersSql = "SUM(CASE WHEN UPPER(TRIM(trans)) = 'DM' THEN COALESCE(others, 0) ELSE 0 END)";
        $penaltySql = 'SUM(COALESCE(penalty, 0))';

        $rows = $query
            ->selectRaw('consumer_zone_id')
            ->selectRaw("{$currentArrearsSql} as current_arrears")
            ->selectRaw("{$penaltySql} as penalty")
            ->selectRaw("{$othersSql} as others")
            ->selectRaw("{$prioYearsSql} as prio_years")
            ->groupBy(mr_col('consumer_zone_id'))
            ->get();

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row->consumer_zone_id] = [
                'current_arrears' => round((float) ($row->current_arrears ?? 0), 2),
                'penalty' => round((float) ($row->penalty ?? 0), 2),
                'others' => round((float) ($row->others ?? 0), 2),
                'prio_years' => round((float) ($row->prio_years ?? 0), 2),
            ];
        }

        return $result;
    }

    /**
     * Next-month assign buckets:
     * - Subtract payments from the same column (Prior Years first via prio_years).
     * - current_arrears / mr_arrears payments reduce DM first; any overflow also
     *   reduces post-DM BILLING carry (e.g. older month paid as arrears, no DM row).
     * - Unpaid BILLING billamount → Current Arrears (not Prior Years).
     * - Unpaid BILLING others (WMC) → MR Arrears.
     *
     * @param  array<int, int>  $consumerZoneIds
     * @param  array<int, array{current_arrears: float, penalty: float, others: float, prio_years: float}>  $dmByConsumer
     * @return array<int, array{current_arrears: float, penalty: float, others: float, prio_years: float}>
     */
    public function applyPaymentAndBillingCarryToDmComponents(array $consumerZoneIds, array $dmByConsumer): array
    {
        $consumerZoneIds = array_values(array_filter(array_map('intval', $consumerZoneIds)));
        if ($consumerZoneIds === []) {
            return $dmByConsumer;
        }

        $dmContext = $this->latestDmContext($consumerZoneIds);
        $latestDmIdByConsumer = $dmContext['ids'];
        $dmCutoffByConsumer = $dmContext['cutoffs'];

        $billingCarryByConsumer = [];
        $billingRows = $this->billingCarryQuery($consumerZoneIds, $latestDmIdByConsumer, $dmCutoffByConsumer)
            ->selectRaw('consumer_zone_id')
            ->selectRaw('SUM(COALESCE(billamount, 0)) as billamount')
            ->selectRaw('SUM(COALESCE(others, 0)) as others')
            ->groupBy(mr_col('consumer_zone_id'))
            ->get();
        foreach ($billingRows as $row) {
            $billingCarryByConsumer[(int) $row->consumer_zone_id] = [
                'billamount' => round((float) ($row->billamount ?? 0), 2),
                'others' => round((float) ($row->others ?? 0), 2),
            ];
        }

        $paidByConsumer = $this->paymentsAfterDmByConsumer($consumerZoneIds, $dmCutoffByConsumer);

        foreach ($consumerZoneIds as $cid) {
            $dm = $dmByConsumer[$cid] ?? [
                'current_arrears' => 0.0,
                'penalty' => 0.0,
                'others' => 0.0,
                'prio_years' => 0.0,
            ];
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
                'others' => 0.0,
            ];

            // DM buckets absorb current_arrears / mr_arrears first. Any overflow paid those
            // same columns against older BILLING rows still in the post-DM carry (common when
            // there is no DM and Sept was paid as arrears while Oct was paid as current).
            $dmArrears = (float) $dm['current_arrears'];
            $dmOthers = (float) $dm['others'];
            $paidArrears = (float) ($paid['current_arrears'] ?? 0);
            $paidMrArrears = (float) ($paid['mr_arrears'] ?? 0);
            $dmArrearsAfterPay = round(max(0.0, $dmArrears - $paidArrears), 2);
            $dmOthersAfterPay = round(max(0.0, $dmOthers - $paidMrArrears), 2);
            $arrearsPayToBilling = round(max(0.0, $paidArrears - $dmArrears), 2);
            $mrArrearsPayToBilling = round(max(0.0, $paidMrArrears - $dmOthers), 2);

            $unpaidCurrentBill = round(max(
                0.0,
                $billing['billamount'] - (float) ($paid['current_billing'] ?? 0) - $arrearsPayToBilling
            ), 2);
            $unpaidWmc = round(max(
                0.0,
                $billing['others'] - (float) ($paid['current_mr'] ?? 0) - $mrArrearsPayToBilling
            ), 2);

            $dmByConsumer[$cid] = [
                'prio_years' => round(max(0.0, (float) $dm['prio_years'] - ($paid['prio_years'] ?? 0)), 2),
                'current_arrears' => round($dmArrearsAfterPay + $unpaidCurrentBill, 2),
                'penalty' => round(max(0.0, (float) $dm['penalty'] - ($paid['current_penalty'] ?? 0)), 2),
                'others' => round($dmOthersAfterPay + $unpaidWmc, 2),
            ];
        }

        return $dmByConsumer;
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
        } catch (\Throwable $e) {
            return $result;
        }

        $dmContext = $this->latestDmContext($consumerZoneIds);
        $settlements = $this->latestSettlementByConsumer($consumerZoneIds);
        $rows = $this->billingCarryQuery($consumerZoneIds, $dmContext['ids'], $dmContext['cutoffs'])
            ->get($this->billingCarryDetailColumns());
        $rowsByConsumer = [];
        foreach ($rows as $row) {
            $rowsByConsumer[(int) $row->consumer_zone_id][] = $row;
        }

        $dmBase = $this->getLedgerDmComponentsByConsumer($consumerZoneIds);
        $paidByConsumer = $this->paymentsAfterDmByConsumer($consumerZoneIds, $dmContext['cutoffs']);
        $paidAfterSettlement = [];
        $settlementCutoffs = [];
        foreach ($settlements as $cid => $settlement) {
            if (! empty($settlement['at'])) {
                $settlementCutoffs[(int) $cid] = $settlement['at'];
            }
        }
        if ($settlementCutoffs !== []) {
            $paidAfterSettlement = $this->paymentsStrictlyAfterCutoffByConsumer(
                array_keys($settlementCutoffs),
                $settlementCutoffs
            );
        }

        foreach ($result as $cid => $components) {
            $priorBill = 0.0;
            $priorWmc = 0.0;
            $cycleBill = 0.0;
            $cycleWmc = 0.0;
            $scheduleIds = array_map('intval', $scheduleIdsByConsumer[$cid] ?? []);
            $settlementId = (int) ($settlements[$cid]['id'] ?? 0);
            foreach ($rowsByConsumer[$cid] ?? [] as $row) {
                // Settlement cleared older BILLING — do not treat them as unpaid prior.
                if ($settlementId > 0 && (int) $row->id <= $settlementId) {
                    continue;
                }
                $bill = (float) ($row->billamount ?? 0);
                $wmc = (float) ($row->others ?? 0);
                if ($this->billingRowIsCurrentCycle($row, $cycleYm, $scheduleIds)) {
                    $cycleBill += $bill;
                    $cycleWmc += $wmc;
                } else {
                    $priorBill += $bill;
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

            if ($settlementId > 0) {
                // Post-settlement: only later payments reduce unpaid BILLING.
                $paid = $paidAfterSettlement[$cid] ?? [];
                $billPaidToBilling = round(
                    (float) ($paid['current_billing'] ?? 0) + (float) ($paid['current_arrears'] ?? 0),
                    2
                );
                $wmcPaidToBilling = round(
                    (float) ($paid['current_mr'] ?? 0) + (float) ($paid['mr_arrears'] ?? 0),
                    2
                );
            } else {
                $paid = $paidByConsumer[$cid] ?? [];
                $dmArrears = (float) ($dmBase[$cid]['current_arrears'] ?? 0);
                $dmOthers = (float) ($dmBase[$cid]['others'] ?? 0);
                $paidArrears = (float) ($paid['current_arrears'] ?? 0);
                $paidMrArrears = (float) ($paid['mr_arrears'] ?? 0);
                $billPaidToBilling = round(
                    (float) ($paid['current_billing'] ?? 0) + max(0.0, $paidArrears - $dmArrears),
                    2
                );
                $wmcPaidToBilling = round(
                    (float) ($paid['current_mr'] ?? 0) + max(0.0, $paidMrArrears - $dmOthers),
                    2
                );
            }

            $arrears = (float) $components['current_arrears'];
            $others = (float) $components['others'];
            // Only peel this cycle when older unpaid BILLING is fully covered.
            $peelBill = 0.0;
            $peelWmc = 0.0;
            if ($priorBill <= $billPaidToBilling + 0.009) {
                $peelBill = round(min($cycleBill, max(0.0, $arrears)), 2);
            }
            if ($priorWmc <= $wmcPaidToBilling + 0.009) {
                $peelWmc = round(min($cycleWmc, max(0.0, $others)), 2);
            }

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
     * @return array<int, array{current_billing: float, current_mr: float, prio_years: float, current_arrears: float, current_penalty: float, mr_arrears: float}>
     */
    private function paymentsAfterDmByConsumer(array $consumerZoneIds, array $dmCutoffByConsumer): array
    {
        return $this->paymentsAfterCutoffByConsumer($consumerZoneIds, $dmCutoffByConsumer, false);
    }

    /**
     * Payments strictly after a settlement timestamp (excludes the settling payment).
     *
     * @param  array<int, int>  $consumerZoneIds
     * @param  array<int, Carbon>  $cutoffByConsumer
     * @return array<int, array{current_billing: float, current_mr: float, prio_years: float, current_arrears: float, current_penalty: float, mr_arrears: float}>
     */
    private function paymentsStrictlyAfterCutoffByConsumer(array $consumerZoneIds, array $cutoffByConsumer): array
    {
        return $this->paymentsAfterCutoffByConsumer($consumerZoneIds, $cutoffByConsumer, true);
    }

    /**
     * @param  array<int, int>  $consumerZoneIds
     * @param  array<int, Carbon>  $cutoffByConsumer
     * @return array<int, array{current_billing: float, current_mr: float, prio_years: float, current_arrears: float, current_penalty: float, mr_arrears: float}>
     */
    private function paymentsAfterCutoffByConsumer(
        array $consumerZoneIds,
        array $cutoffByConsumer,
        bool $strictAfter
    ): array {
        $paidByConsumer = [];
        if ($consumerZoneIds === [] || ! Schema::hasTable('consumer_payments')) {
            return $paidByConsumer;
        }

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
            $cutoff = $cutoffByConsumer[$cid] ?? null;
            $paidAt = $payment->paid_at ?? $payment->created_at;
            if ($cutoff && $paidAt) {
                $paidAtCarbon = Carbon::parse($paidAt);
                if ($strictAfter ? $paidAtCarbon->lte($cutoff) : $paidAtCarbon->lt($cutoff)) {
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
        float $currentMeterRental = 0.0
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
            foreach (['current_billing', 'current_arrears', 'others', 'prio_years', 'current_meter_rental', 'penalty'] as $key) {
                if ($excess <= 0.009) {
                    break;
                }
                $deduct = min($buckets[$key], $excess);
                $buckets[$key] = round($buckets[$key] - $deduct, 2);
                $excess = round($excess - $deduct, 2);
            }
        } elseif ($sum + 0.009 < $target) {
            // Shortfall goes to Arrears only (does not wipe other lines).
            $buckets['current_arrears'] = round($buckets['current_arrears'] + ($target - $sum), 2);
        }

        return [
            'current_arrears' => round((float) $buckets['current_arrears'], 2),
            'penalty' => round((float) $buckets['penalty'], 2),
            'others' => round((float) $buckets['others'], 2),
            'prio_years' => round((float) $buckets['prio_years'], 2),
        ];
    }
}
