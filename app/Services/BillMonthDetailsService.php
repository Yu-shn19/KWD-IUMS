<?php

namespace App\Services;

use App\Data\BillMonthDetailsState;
use App\Http\Controllers\BillingProcessController;
use App\Models\ConsumerLedger;
use App\Models\ConsumerPayment;
use App\Models\ConsumerZone;
use App\Models\DownloadedReading;
use App\Models\MeterReadingSchedule;
use App\Models\Penalty;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

if (!function_exists(__NAMESPACE__ . '\mr_col')) {
    function mr_col(string $name): string
    {
        return $name;
    }
}

class BillMonthDetailsService
{
    /** @var array<int, MeterReadingSchedule|null> */
    private array $scheduleById = [];

    public function handle(Request $request): JsonResponse
    {
        try {
        $this->scheduleById = [];
        $s = new BillMonthDetailsState();

        $early = $this->parseInputAndResolveConsumer($request, $s);
        if ($early instanceof JsonResponse) {
            return $early;
        }

        $this->loadLedgerEntriesWithPenalties($s);
        $this->preloadSchedulesFromLedgers($s->ledgerEntries);
        $early = $this->resolveDateRange($request, $s);
        if ($early instanceof JsonResponse) {
            return $early;
        }

        $this->collectMatchingEntries($s);
        $this->applyDateRangeBreakdown($request, $s);
        $this->applyBillMonthModeBreakdown($s);
        $this->resolvePaymentStatusAndOverdueRules($s);
        $this->applyDatabaseBreakdownAndCredits($request, $s);
        $this->applyOrNumberAndWmcLogic($request, $s);
        $this->applyReconciliationAndFinalize($request, $s);

        return $this->buildSuccessResponse($s);
        } catch (Throwable $e) {
            Log::error('Failed to load bill month details', [
                'error' => $e->getMessage(),
                'account_number' => $request->input('account_number'),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to load bill month details.',
            ], 500);
        }
    }

    private function parseInputAndResolveConsumer(Request $request, BillMonthDetailsState $s): ?JsonResponse
    {
        $request->validate([
                    'account_number' => ['required', 'string'],
                    'bill_month_from' => ['nullable', 'string'], // MM-YYYY format (optional when from_date/to_date used)
                    'bill_month_to' => ['nullable', 'string'], // MM-YYYY format (optional)
                    'from_date' => ['nullable', 'date'], // YYYY-MM-DD: start of range from consumer_ledgers date/due_date
                    'to_date' => ['nullable', 'date'], // YYYY-MM-DD: end of range
                    'current_balance' => ['nullable', 'numeric'], // displayed ledger balance; <= 0 means credit / no arrears
                    'or_number' => ['nullable', 'string'],
                ]);
                
                $s->accountNumber = trim((string) $request->input('account_number'));
                $s->normalizedAccount = str_replace('-', '', $s->accountNumber);
                $s->normalizedAccountNoLeadingZero = ltrim($s->normalizedAccount, '0');
                $s->fromDateInput = $request->input('from_date');
                $s->toDateInput = $request->input('to_date');
                $s->dateRangeMode = !empty($s->fromDateInput) && !empty($s->toDateInput);
                
                $s->methodIsA = false;
                if ($s->dateRangeMode) {
                    $s->billMonthFromKey = null;
                    $s->billMonthToKey = null;
                } else {
                    $s->billMonthFromKey = $request->input('bill_month_from');
                    if (empty($s->billMonthFromKey)) {
                        return response()->json([
                            'success' => false,
                            'message' => 'Either bill_month_from or both from_date and to_date are required.',
                        ], 422);
                    }
                    $s->billMonthToKey = $request->input('bill_month_to', $s->billMonthFromKey);
                }
                
                // Find consumer (prefer exact match; fallback to normalized variants)
                $consumer = ConsumerZone::query()->where(mr_col('account_no'), $s->accountNumber)->first();
                if (!$consumer) {
                    $accountNumber = $s->accountNumber;
                    $normalizedAccount = $s->normalizedAccount;
                    $normalizedAccountNoLeadingZero = $s->normalizedAccountNoLeadingZero;
                    $consumer = ConsumerZone::query()->where(function ($query) use ($accountNumber, $normalizedAccount, $normalizedAccountNoLeadingZero) {
                        $query->whereRaw("REPLACE(account_no, '-', '') = ?", [$normalizedAccount])
                              ->orWhereRaw("REPLACE(TRIM(account_no), '-', '') = ?", [$normalizedAccount])
                              ->orWhereRaw("TRIM(LEADING '0' FROM REPLACE(account_no, '-', '')) = ?", [$normalizedAccountNoLeadingZero ?: '0'])
                              ->orWhereRaw("UPPER(TRIM(account_no)) = ?", [strtoupper($accountNumber)]);
                })->first();
                }
                
                if (!$consumer) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Consumer not found.',
                    ], 404);
                }
        
                // Current balance for PY formula and no-billing/1-month logic. Prefer displayed balance from frontend so PY matches "Current Balance" on page.
                $s->currentBalance = 0;
                if ($request->has('current_balance') && $request->input('current_balance') !== null && $request->input('current_balance') !== '') {
                    $s->currentBalance = (float) $request->input('current_balance');
                } else {
                    $s->currentBalance = (float) $consumer->getLedgerBalance();
                }
                $s->consumer = $consumer;
                return null;
    }

    private function loadLedgerEntriesWithPenalties(BillMonthDetailsState $s): void
    {
        // Get all ledger entries for this consumer
                // Include PENALTY transactions - they might have debit = 0 but penalty > 0, or both might be > 0
                $s->ledgerEntries = \App\Models\ConsumerLedger::query()->where(mr_col('consumer_zone_id'), $s->consumer->id)
                    ->where(function($query) {
                        // Get all PENALTY transactions regardless of debit/penalty values
                        $query->where(mr_col('trans'), 'PENALTY')
                              // OR get other transactions with debit > 0
                              ->orWhere(function($q) {
                                  $q->whereIn(mr_col('trans'), ['BILLING', 'BILL', 'LOAN', 'ADJ', 'DM'])
                                    ->where(mr_col('debit'), '>', 0);
                              });
                    })
                    ->orderBy('date', 'asc')
                    ->get();
                
                // Penalties table: always filter by consumer_zone_id so we only get this consumer's penalties
                try {
                    $penaltiesFromTable = Penalty::query()->where(mr_col('consumer_zone_id'), $s->consumer->id)
                        ->orderBy('date', 'asc')
                        ->get();
                    
                    // Convert penalties from penalties table to ledger-like entries
                    foreach ($penaltiesFromTable as $penalty) {
                        $penaltyDate = $penalty->date instanceof Carbon 
                            ? $penalty->date->format('Y-m-d') 
                            : (string)$penalty->date;
                        
                        // Check if this penalty is already in ledgerEntries
                        $exists = $s->ledgerEntries->contains(function($entry) use ($penaltyDate, $penalty) {
                            return $entry->trans === 'PENALTY' 
                                && $entry->date == $penaltyDate
                                && ($entry->penalty == $penalty->penalty_amount || $entry->debit == $penalty->penalty_amount);
                        });
                        
                        if (!$exists && $penalty->penalty_amount > 0) {
                            // Add penalty from penalties table as a ledger-like entry (include paid_at for display)
                            $s->ledgerEntries->push((object)[
                                'id' => 'penalty_' . $penalty->id,
                                'trans' => 'PENALTY',
                                'date' => $penaltyDate,
                                'due_date' => $penalty->due_date ? ($penalty->due_date instanceof Carbon ? $penalty->due_date->format('Y-m-d') : (string)$penalty->due_date) : null,
                                'penalty' => (float)$penalty->penalty_amount,
                                'debit' => (float)$penalty->penalty_amount,
                                'billamount' => 0,
                                'others' => 0,
                                'schedule_id' => $penalty->schedule_id,
                                'consumer_zone_id' => $penalty->consumer_zone_id,
                                'paid_at' => $penalty->paid_at ? Carbon::parse($penalty->paid_at)->format('Y-m-d H:i:s') : null,
                            ]);
                        }
                    }
                } catch (Exception $e) {
                    Log::error('Error fetching penalties from penalties table', [
                        'error' => $e->getMessage(),
                        'consumer_id' => $s->consumer->id
                    ]);
                }
    }

    private function resolveDateRange(Request $request, BillMonthDetailsState $s): ?JsonResponse
    {
        // Parse the selected range: either bill month (MM-YYYY) or date range (from_date, to_date) from consumer_ledgers
                if ($s->dateRangeMode) {
                    $s->fromMonthDate = Carbon::parse($s->fromDateInput)->startOfDay();
                    $s->toMonthDate = Carbon::parse($s->toDateInput)->endOfDay();
                } else {
                try {
                    list($monthFrom, $yearFrom) = explode('-', $s->billMonthFromKey);
                    $s->fromMonthDate = Carbon::create($yearFrom, $monthFrom, 1)->startOfMonth();
                    list($monthTo, $yearTo) = explode('-', $s->billMonthToKey);
                    $s->toMonthDate = Carbon::create($yearTo, $monthTo, 1)->endOfMonth();
                        // Single bill month: use date/due_date logic. Use to_date from transaction_date if provided,
                        // otherwise fall back to min(end of month, today).
                        if ($s->billMonthFromKey === $s->billMonthToKey) {
                            $requestedTxDate = $request->input('transaction_date')
                                ?? $request->input('to_date')
                                ?? $request->input('from_date');
                            if (!empty($requestedTxDate)) {
                                $effectiveTo = Carbon::parse($requestedTxDate)->endOfDay();
                                // Clamp to the selected bill month range
                                if ($effectiveTo->lt($s->fromMonthDate)) {
                                    $effectiveTo = $s->fromMonthDate->copy()->endOfDay();
                                }
                                if ($effectiveTo->gt($s->toMonthDate)) {
                                    $effectiveTo = $s->toMonthDate->copy()->endOfDay();
                                }
                            } else {
                                $effectiveTo = $s->toMonthDate->copy()->min(Carbon::today()->endOfDay());
                            }
                            $s->fromDateInput = $s->fromMonthDate->format('Y-m-d');
                            $s->toDateInput = $effectiveTo->format('Y-m-d');
                            $s->dateRangeMode = true;
                            $s->fromMonthDate = Carbon::parse($s->fromDateInput)->startOfDay();
                            $s->toMonthDate = Carbon::parse($s->toDateInput)->endOfDay();
                        }
                    } catch (Exception $e) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Invalid bill month format.',
                    ], 422);
                    }
                }
                return null;
    }

    private function collectMatchingEntries(BillMonthDetailsState $s): void
    {
        // Collect entries that fall within the selected month range (or date range when dateRangeMode)
                $s->matchingEntries = [];
                foreach ($s->ledgerEntries as $ledger) {
                    $schedule = null;
                    if ($ledger->schedule_id) {
                        $schedule = $this->scheduleById((int) $ledger->schedule_id);
                    }
                    
                    // Determine bill month for this entry â€” always use date and due_date from the database:
                    // BILLING: schedule.bill_month or ledger.date; due_date comes from schedule/ledger for when payment is due.
                    // PENALTY: ledger.date = when penalty is effective (e.g. day after due = 12/17); due_date = which bill it relates to.
                    $entryDate = null;
                    if ($ledger->trans === 'PENALTY') {
                        /**
                         * PENALTY: use DB date/due_date. date = when penalty applies (e.g. 12/17); due_date = bill due date.
                         * Prefer due_date for period matching, then reference (MM-YYYY), then date.
                         */
                        try {
                            if (!empty($ledger->due_date)) {
                                $entryDate = $ledger->due_date instanceof Carbon
                                    ? $ledger->due_date
                                    : Carbon::parse($ledger->due_date);
                            } elseif (!empty($ledger->reference) && preg_match('/^(\\d{2})-(\\d{4})$/', $ledger->reference, $m)) {
                                // Build a date from reference MM-YYYY (use first day of month)
                                $entryDate = Carbon::create($m[2], $m[1], 1);
                            } elseif ($ledger->date instanceof Carbon) {
                                $entryDate = $ledger->date;
                            } else {
                                $entryDate = Carbon::parse($ledger->date);
                            }
                        } catch (Exception $e) {
                            Log::warning('Failed to parse penalty date', [
                                'date' => $ledger->date ?? null,
                                'due_date' => $ledger->due_date ?? null,
                                'reference' => $ledger->reference ?? null,
                                'error' => $e->getMessage()
                            ]);
                            continue;
                        }
                    } elseif ($schedule && $schedule->bill_month) {
                        // For other transactions, use schedule's bill_month if available
                        try {
                            $entryDate = Carbon::parse($schedule->bill_month);
                        } catch (Exception $e) {
                            continue;
                        }
                    } else {
                        // Fallback to ledger entry's date
                        try {
                            $entryDate = Carbon::parse($ledger->date);
                        } catch (Exception $e) {
                            continue;
                        }
                    }
                    
                    // When date-range mode, include BILLING if date <= to_date (we classify by date/due_date later)
                    if ($s->dateRangeMode && ($ledger->trans === 'BILLING' || $ledger->trans === 'BILL')) {
                        try {
                            $entryDateLedger = $ledger->date instanceof Carbon ? $ledger->date : Carbon::parse($ledger->date);
                            if ($entryDateLedger->lte($s->toMonthDate)) {
                                $s->matchingEntries[] = $ledger;
                            }
                        } catch (Exception $e) {
                            // skip
                        }
                        continue;
                    }
                    // Include entries that fall within the from-to range
                    if ($entryDate && $entryDate->gte($s->fromMonthDate) && $entryDate->lte($s->toMonthDate)) {
                        $s->matchingEntries[] = $ledger;
                    }
                }
    }

    private function applyDateRangeBreakdown(Request $request, BillMonthDetailsState $s): void
    {
        // Aggregate the amounts from the selected month only (or from date/due_date when dateRangeMode)
                $s->currentBill = 0;
                $s->penaltyAmount = 0;
                $s->maintenance = 0;
                $s->others = 0;
                $s->arrears = 0;
                $s->arrearsCy = 0;
                $s->arrearsPy = 0;
                $s->seniorCitizenDiscount = 0;
                $s->principalFromBilling = 0;
                $s->dueDateForOverdue = null;
        
                $s->isRange = $s->billMonthFromKey !== null && $s->billMonthToKey !== null && ($s->billMonthFromKey !== $s->billMonthToKey);
                $s->billingEntriesWithDueDate = []; // [ ['billamount' => x, 'due_date' => Carbon|null ], ... ]
                $s->noBillingInViewedMonth = false;
                $s->usePyFormula = true; // false in "Due Date â†’ Current Billing Month" window (overdue view) so PY = 0
        
                // --- DATE RANGE MODE: Payment breakdown per analyst spec (paid_at only) ---
                // HARD PAYMENT RULE: Unpaid iff paid_at IS NULL on the charge row (consumer_ledgers). Paid iff paid_at IS NOT NULL. Never infer from balance/amount/credit. Never double-count months with paid_at IS NOT NULL.
                // Derived: unpaid_principal_months = BILLING, billamount>0, paid_at IS NULL; unpaid_wmc_months = BILLING, others>0, paid_at IS NULL; unpaid_penalty_months = PENALTY, penalty>0, paid_at IS NULL.
                // Method A = Billing Date â†’ Due Date: Current Bill = 195 if current month BILLING paid_at IS NULL else 0; Penalty = SUM(unpaid penalty); WMC = SUM(unpaid WMC); Arrears CY = 0; Arrears PY = first-month rule or SUM(billamount) before current.
                // Method B = Due Date â†’ Current Billing Month: Current Bill = 0; Penalty/WMC = SUM(unpaid); Arrears CY = SUM(all unpaid principal); Arrears PY = 0.
                // First-month rule (Method A only): when first billing month in Method A and RB â‰  0 â†’ PY = max(0, RB âˆ’ Current Billing âˆ’ Current Month WMC). Constants: principal â‚±195, WMC â‚±20, penalty â‚±19.50.
                if ($s->dateRangeMode) {
                    // HARD PAYMENT RULE: Unpaid iff paid_at IS NULL on the charge row. Never infer from balance/amount/credit. Never double-count months with paid_at IS NOT NULL.
                    // RESET RULE: If latest PAYMENT before billing month has balance=0, ignore charges before that (cycle restart).
                    $billingMonthStartForReset = $s->fromMonthDate->copy()->startOfMonth();
                    $cycleResetEntry = \App\Models\ConsumerLedger::query()->where(mr_col('consumer_zone_id'), $s->consumer->id)
                        ->where(mr_col('trans'), 'PAYMENT')
                        ->whereNotNull(mr_col('balance'))
                        ->whereRaw('ABS(balance) < 0.01')
                        ->whereRaw('COALESCE(txtime, date) < ?', [$billingMonthStartForReset->format('Y-m-d H:i:s')])
                        ->orderByRaw('COALESCE(txtime, date) DESC')
                        ->orderBy(mr_col('id'), 'desc')
                        ->first();
                    $cycleResetDate = $cycleResetEntry
                        ? ($cycleResetEntry->txtime instanceof Carbon
                            ? $cycleResetEntry->txtime
                            : ($cycleResetEntry->date instanceof Carbon ? $cycleResetEntry->date : Carbon::parse($cycleResetEntry->date)))
                        : null;
                    $billingForDateRange = [];
                    foreach ($s->matchingEntries as $ledger) {
                        if ($ledger->trans !== 'BILLING' && $ledger->trans !== 'BILL') {
                            continue;
                        }
                        $billAmount = (float)($ledger->billamount ?? 0);
                        if ($billAmount <= 0) {
                            continue;
                        }
                        $entryDate = $ledger->date instanceof Carbon ? $ledger->date : Carbon::parse($ledger->date);
                        if ($cycleResetDate && $entryDate->lte($cycleResetDate)) {
                            continue;
                        }
                        
                        $dueDate = null;
                        if (!empty($ledger->due_date)) {
                            $dueDate = $ledger->due_date instanceof Carbon ? $ledger->due_date : Carbon::parse($ledger->due_date);
                        } elseif ($ledger->schedule_id) {
                            $sch = $this->scheduleById((int) $ledger->schedule_id);
                            if ($sch && !empty($sch->due_date)) {
                                $dueDate = $sch->due_date instanceof Carbon ? $sch->due_date : Carbon::parse($sch->due_date);
                            }
                        }
                        if (!$dueDate) {
                            $dueDate = $entryDate->copy()->day(20);
                            if ($dueDate->lt($entryDate)) {
                                $dueDate = $entryDate->copy()->endOfMonth();
                            }
                        }
                        // Include paid_at from consumer_ledgers: charge is UNPAID iff paid_at IS NULL (strict).
                        $paidAtValue = null;
                        if (isset($ledger->paid_at)) {
                            $paidAtValue = $ledger->paid_at;
                            // Handle Carbon/DateTime objects
                            if ($paidAtValue instanceof \DateTimeInterface) {
                                $paidAtValue = $paidAtValue->format('Y-m-d H:i:s');
                            }
                        }
                    $billingForDateRange[] = [
                            'date' => $entryDate,
                            'due_date' => $dueDate,
                            'billamount' => $billAmount,
                            'others' => (float)($ledger->others ?? 0),
                            'paid_at' => $paidAtValue,
                            'ledger_id' => $ledger->id ?? null, // For debugging
                            'schedule_id' => $ledger->schedule_id ?? null,
                        ];
                    }
                    $s->hasBillingEntriesInRange = !empty($billingForDateRange);
                    usort($billingForDateRange, function ($a, $b) {
                        $da = $a['due_date'];
                        $db = $b['due_date'];
                        if (!$da) return 1;
                        if (!$db) return -1;
                        return $da->getTimestamp() - $db->getTimestamp();
                    });
        
                    $toDateOnly = $s->toMonthDate->copy()->startOfDay();
                    $billingMonthStartForReset = $s->fromMonthDate->copy()->startOfMonth();
        
                    // RESET RULE: ignore charges before latest balance=0 prior to billing month
                    $cycleResetRow = \App\Models\ConsumerLedger::query()->where(mr_col('consumer_zone_id'), $s->consumer->id)
                        ->whereNotNull(mr_col('balance'))
                        ->whereRaw('ABS(balance) < 0.01')
                        ->whereRaw('COALESCE(txtime, date) < ?', [$billingMonthStartForReset->format('Y-m-d H:i:s')])
                        ->orderByRaw('COALESCE(txtime, date) DESC')
                        ->orderBy(mr_col('id'), 'desc')
                        ->first();
                    $cycleResetDate = $cycleResetRow
                        ? ($cycleResetRow->txtime instanceof Carbon
                            ? $cycleResetRow->txtime
                            : ($cycleResetRow->date instanceof Carbon ? $cycleResetRow->date : Carbon::parse($cycleResetRow->date)))
                        : null;
        
                    if ($cycleResetDate) {
                        $billingForDateRange = array_values(array_filter($billingForDateRange, function ($b) use ($cycleResetDate) {
                            return $b['date']->gt($cycleResetDate);
                        }));
                        $s->matchingEntries = array_values(array_filter($s->matchingEntries, function ($ledger) use ($cycleResetDate) {
                            if (!isset($ledger->date)) return true;
                            $d = $ledger->date instanceof Carbon ? $ledger->date : Carbon::parse($ledger->date);
                            return $d->gt($cycleResetDate);
                        }));
                    }
        
                    // Unpaid = charge row has paid_at IS NULL only (HARD PAYMENT RULE). Never infer from PAYMENT records or consumer_payments.
                    $isChargeUnpaid = function ($b) {
                        $pa = $b['paid_at'] ?? null;
                        // Strict check: only NULL or empty string counts as unpaid. Any non-empty value = paid.
                        if ($pa === null) return true;
                        if ($pa === '') return true;
                        // If it's a Carbon/DateTime object, it's paid
                        if ($pa instanceof \DateTimeInterface) return false;
                        // If it's a string with any content, it's paid
                        if (is_string($pa) && trim($pa) !== '') return false;
                        // Default: treat as unpaid only if truly null/empty
                        return true;
                    };
        
                    // Current bill = latest unpaid billing on or before to_date.
                    // Stays current until the next billing cycle is posted (not when due date passes).
                    $s->currentBillEntry = null;
                    foreach ($billingForDateRange as $b) {
                        if (!$isChargeUnpaid($b)) {
                            continue;
                        }
                        $date = $b['date'] ?? null;
                        if (!$date || $toDateOnly->lt($date)) {
                            continue;
                        }
                        if (!$s->currentBillEntry || $date->gt($s->currentBillEntry['date'])) {
                            $s->currentBillEntry = $b;
                        }
                    }
                    // Method A: Current Bill = â‚±195 if current billing month BILLING row has paid_at IS NULL, else 0
                    if ($s->currentBillEntry) {
                        $s->currentBill = $isChargeUnpaid($s->currentBillEntry)
                            ? round($s->currentBillEntry['billamount'] ?? 195.00, 2)
                            : 0.00;
                        // HARD PAYMENT RULE: If current bill entry has paid_at IS NOT NULL, mark as paid
                        if (!$isChargeUnpaid($s->currentBillEntry)) {
                            $s->paymentStatus = 'paid';
                        }
                    }
                    $s->noBillingInViewedMonth = ($s->currentBillEntry === null);
        
                    // Older unpaid cycles only (exclude the current/latest unpaid bill).
                    $overdueUnpaid = [];
                    $currentLedgerId = $s->currentBillEntry['ledger_id'] ?? null;
                    foreach ($billingForDateRange as $b) {
                        if (!$isChargeUnpaid($b)) {
                            continue;
                        }
                        if ($currentLedgerId !== null && ($b['ledger_id'] ?? null) === $currentLedgerId) {
                            continue;
                        }
                        if ($s->currentBillEntry && !empty($b['date']) && !empty($s->currentBillEntry['date']) && !$b['date']->lt($s->currentBillEntry['date'])) {
                            continue;
                        }
                        $overdueUnpaid[] = $b;
                    }
                    usort($overdueUnpaid, function ($a, $b) {
                        $da = $a['due_date'];
                        $db = $b['due_date'];
                        if (!$da) return 1;
                        if (!$db) return -1;
                        return $db->getTimestamp() - $da->getTimestamp();
                    });
        
                    // Penalty never shrinks by date selection: sum ALL unpaid penalty rows (paid_at IS NULL), ignore range.
                    $penaltyUnpaidSum = 0;
                    $allPenaltyRows = \App\Models\ConsumerLedger::query()->where(mr_col('consumer_zone_id'), $s->consumer->id)
                        ->where(mr_col('trans'), 'PENALTY')
                        ->where(function ($q) {
                            $q->where(mr_col('penalty'), '>', 0)->orWhere(mr_col('debit'), '>', 0);
                        })
                        ->whereNull(mr_col('paid_at'))
                        ->orderBy('date', 'asc')
                        ->get();
                    foreach ($allPenaltyRows as $ledger) {
                        $amt = (float)($ledger->penalty ?? 0);
                        if ($amt <= 0) {
                            $amt = (float)($ledger->debit ?? 0);
                        }
                        if ($amt > 0) $penaltyUnpaidSum += $amt;
                    }
                    $penaltyUnpaidSum = round($penaltyUnpaidSum, 2);
        
                    // Water Maintenance verification:
                    // Determine outstanding WMC per billing row from payment breakdown first
                    // (consumer_payments.meter_maintenance by schedule_id). This avoids
                    // re-charging WMC in later months when WMC was already paid previously.
                    // Fallback to paid_at and default WMC only for legacy/incomplete data.
                    $paidWmcBySchedule = [];
                    $scheduleIdsForWmc = array_values(array_unique(array_filter(array_map(function ($b) {
                        return isset($b['schedule_id']) ? (int)$b['schedule_id'] : 0;
                    }, $billingForDateRange), function ($id) {
                        return $id > 0;
                    })));
                    if (!empty($scheduleIdsForWmc)) {
                        $paidWmcRows = DB::table(mr_col('consumer_payments as cp'))
                            ->join(mr_col('downloaded_readings as dr'), mr_col('dr.id'), '=', mr_col('cp.reading_id'))
                            ->whereIn(mr_col('dr.schedule_id'), $scheduleIdsForWmc)
                            ->whereNotNull(mr_col('cp.paid_at'))
                            ->selectRaw('dr.schedule_id as schedule_id, COALESCE(SUM(cp.mr_arrears), 0) as paid_wmc')
                            ->groupBy(mr_col('dr.schedule_id'))
                            ->get();
                        foreach ($paidWmcRows as $wmcRow) {
                            $sid = (int)($wmcRow->schedule_id ?? 0);
                            if ($sid > 0) {
                                $paidWmcBySchedule[$sid] = round((float)($wmcRow->paid_wmc ?? 0), 2);
                            }
                        }
                    }
        
                    // Fallback pool for payments not tied to schedule_id (legacy/misaligned data):
                    // use consumer-level paid WMC up to selected as-of date.
                    $consumerPaidWmcPool = 0.0;
                    if (!empty($s->consumer->id)) {
                        $consumerPaidWmcPool = (float) DB::table(mr_col('consumer_payments as cp'))
                            ->where('cp.' . ConsumerPayment::consumerZoneIdColumn(), $s->consumer->id)
                            ->whereNotNull(mr_col('cp.paid_at'))
                            ->whereRaw('COALESCE(cp.paid_at, cp.created_at) <= ?', [$s->toMonthDate->format('Y-m-d H:i:s')])
                            ->selectRaw('COALESCE(SUM(cp.mr_arrears), 0) as paid_wmc')
                            ->value('paid_wmc');
                    }
        
                    $wmcRows = [];
                    $allocatedBySchedule = 0.0;
                    foreach ($billingForDateRange as $b) {
                        if (!$isChargeUnpaid($b)) {
                            continue;
                        }
                        $rowWmc = (float)($b['others'] ?? 0);
                        if ($rowWmc <= 0) {
                            $rowWmc = 20.00;
                        }
                        $scheduleId = isset($b['schedule_id']) ? (int)$b['schedule_id'] : 0;
                        $paidWmcForRow = $scheduleId > 0 ? (float)($paidWmcBySchedule[$scheduleId] ?? 0) : 0.0;
                        $outstandingWmc = max(0.0, round($rowWmc - $paidWmcForRow, 2));
                        $allocatedBySchedule += min($rowWmc, $paidWmcForRow);
                        $wmcRows[] = [
                            'date' => $b['date'] ?? null,
                            'outstanding' => $outstandingWmc,
                        ];
                    }
        
                    // Apply any unmatched paid WMC to oldest unpaid WMC rows.
                    $unallocatedPool = max(0.0, round($consumerPaidWmcPool - $allocatedBySchedule, 2));
                    if ($unallocatedPool > 0 && !empty($wmcRows)) {
                        usort($wmcRows, function ($a, $b) {
                            $da = $a['date'] instanceof Carbon ? $a['date']->getTimestamp() : 0;
                            $db = $b['date'] instanceof Carbon ? $b['date']->getTimestamp() : 0;
                            return $da <=> $db;
                        });
                        foreach ($wmcRows as &$wmcRow) {
                            if ($unallocatedPool <= 0) {
                                break;
                            }
                            $currentOutstanding = (float)($wmcRow['outstanding'] ?? 0);
                            if ($currentOutstanding <= 0) {
                                continue;
                            }
                            $applied = min($currentOutstanding, $unallocatedPool);
                            $wmcRow['outstanding'] = round($currentOutstanding - $applied, 2);
                            $unallocatedPool = round($unallocatedPool - $applied, 2);
                        }
                        unset($wmcRow);
                    }
        
                    $unpaidWmcMonths = 0;
                    $wmcUnpaidSum = 0.0;
                    foreach ($wmcRows as $wmcRow) {
                        $outstanding = (float)($wmcRow['outstanding'] ?? 0);
                        if ($outstanding <= 0) {
                            continue;
                        }
                        $unpaidWmcMonths++;
                        $wmcUnpaidSum += $outstanding;
                    }
                    $wmcUnpaidSum = round($wmcUnpaidSum, 2);
        
                    // When date is in a single month: for December view always show only December's arrears (195, Period 2). For other months, when only 1 overdue use same-month; when 2+ overdue (e.g. Jan 23) use full list so Period 4 shows Arrears CY 390.
                    $rangeInSingleMonth = ($s->fromMonthDate->format('n') === $s->toMonthDate->format('n') && $s->fromMonthDate->format('Y') === $s->toMonthDate->format('Y'));
                    $toMonthNum = (int) $s->toMonthDate->format('n');
                    $toYearNum = (int) $s->toMonthDate->format('Y');
                    $overdueForBreakdown = $overdueUnpaid;
                    $isDecemberView = ($toMonthNum === 12);
                    if ($rangeInSingleMonth && ($isDecemberView || count($overdueUnpaid) === 1)) {
                        // December view: always restrict to December overdue only (Arrears CY 195, Total 274). Else when only 1 overdue, same-month filter.
                        $overdueForBreakdown = array_values(array_filter($overdueUnpaid, function ($b) use ($toMonthNum, $toYearNum) {
                            $due = $b['due_date'];
                            return $due && (int) $due->format('n') === $toMonthNum && (int) $due->format('Y') === $toYearNum;
                        }));
                        if (empty($overdueForBreakdown)) {
                            $overdueForBreakdown = $overdueUnpaid;
                        }
                    }
                    // When 2+ overdue (e.g. Jan 23): use full overdueUnpaid so Period 4 shows Arrears CY 390, Total 469
        
                    $overdueCount = count($overdueForBreakdown);
                    $hasCurrent = ($s->currentBillEntry !== null);
                    $s->methodIsA = $hasCurrent;
        
                    // Pay only one month: only when within due (has current bill). After due (e.g. 26/12) use Period 2: Current 0, Arrears CY 195, Penalty 39, Maintenance 40, Total 274.
                    $payOnlyOneMonthEligible = $rangeInSingleMonth && ($overdueCount <= 1) && $hasCurrent;
                    $monthBill = null;
                    if ($payOnlyOneMonthEligible && !empty($billingForDateRange)) {
                        foreach ($billingForDateRange as $b) {
                            $due = $b['due_date'];
                            if ($due && (int) $due->format('n') === $toMonthNum && (int) $due->format('Y') === $toYearNum) {
                                $monthBill = $b;
                                break;
                            }
                        }
                    }
                    $payOnlyOneMonthApplied = ($payOnlyOneMonthEligible && $monthBill !== null);
                    if ($payOnlyOneMonthApplied) {
                        $s->currentBill = $isChargeUnpaid($monthBill) ? round($monthBill['billamount'], 2) : 0.00;
                        $s->arrearsCy = 0;
                        $s->arrearsPy = 0;
                        $s->penaltyAmount = $penaltyUnpaidSum;
                        $s->maintenance = $wmcUnpaidSum > 0 ? $wmcUnpaidSum : 20.00; // WMC â‚±20.00 per unpaid month
                    }
        
                    if (!$payOnlyOneMonthApplied) {
                    // Date-meaning methods: A = Billing Dateâ†’Due Date, B = Due Dateâ†’Current Billing Month
                    // Constants: principal 195, WMC 20, penalty 19.50 (10% of 195) per unpaid month. No double-count if paid.
                    $principalPerMonth = 195.00;
                    $wmcPerMonth = 20.00;
                    $penaltyPerMonth = 19.50;
                    $overdueCount = count($overdueForBreakdown);
                    // Unpaid principal months: use billamount from ledger (may vary); fallback 195 per month
                    $unpaidPrincipalSum = 0;
                    foreach ($overdueForBreakdown as $b) {
                        $unpaidPrincipalSum += (float)($b['billamount'] ?? $principalPerMonth);
                    }
                    $unpaidPrincipalMonths = $overdueCount; // count of months with unpaid principal
        
                    if ($hasCurrent) {
                        // METHOD A â€” Billing Date â†’ Billing Due Date
                        // Penalty = unpaid penalty rows (e.g., Dec+Jan penalties while Feb is before due)
                        $s->penaltyAmount = $penaltyUnpaidSum;
                        // WMC = unpaid rental months only (current month + any prior unpaid)
                        $s->maintenance = $wmcUnpaidSum > 0 ? $wmcUnpaidSum : ($isChargeUnpaid($s->currentBillEntry) ? $wmcPerMonth : 0);
                        $s->arrearsCy = 0; // CY at start of penalty only; Method A = before due
                        // Unpaid principal months *before* current billing month (PY bucket at start of billing)
                        $billingMonthStart = $s->currentBillEntry && isset($s->currentBillEntry['due_date']) && $s->currentBillEntry['due_date']
                            ? $s->currentBillEntry['due_date']->copy()->startOfMonth() : $toDateOnly->copy()->startOfMonth();
                        $unpaidPyMonths = array_filter($overdueUnpaid, function ($b) use ($billingMonthStart) {
                            $due = $b['due_date'];
                            return $due && $due->lt($billingMonthStart);
                        });
                        $unpaidPyCount = count($unpaidPyMonths);
                        $sumBillamountBeforeCurrent = 0;
                        $pyDebugEntries = [];
                        foreach ($unpaidPyMonths as $b) {
                            $amt = (float)($b['billamount'] ?? $principalPerMonth);
                            $sumBillamountBeforeCurrent += $amt;
                            $pyDebugEntries[] = [
                                'date' => $b['date']->format('Y-m-d'),
                                'due_date' => $b['due_date'] ? $b['due_date']->format('Y-m-d') : null,
                                'billamount' => $amt,
                                'paid_at' => $b['paid_at'] ?? 'NULL',
                            ];
                        }
                        $sumBillamountBeforeCurrent = round($sumBillamountBeforeCurrent, 2);
                        // RESET RULE: Check latest ledger balance BEFORE billing month start (date < billing_month_start_date)
                        $resetCutoffDate = $billingMonthStart->copy()->startOfDay();
                        $latestBalanceBeforeCurrent = \App\Models\ConsumerLedger::query()->where(mr_col('consumer_zone_id'), $s->consumer->id)
                            ->whereNotNull(mr_col('balance'))
                            ->whereRaw('COALESCE(txtime, date) < ?', [$resetCutoffDate->format('Y-m-d H:i:s')])
                            ->orderByRaw('COALESCE(txtime, date) DESC')
                            ->orderBy(mr_col('id'), 'desc')
                            ->first();
                        $balanceBeforeCurrent = $latestBalanceBeforeCurrent ? (float)($latestBalanceBeforeCurrent->balance ?? 0) : 0.00;
                        $s->isFirstMonthMethodA = (abs($balanceBeforeCurrent) < 0.01);
        
                        // Method A first-month rule:
                        // - If there is no remaining balance, PY = 0
                        // - If there is remaining balance, PY = remaining balance
                        if ($s->isFirstMonthMethodA) {
                            $currentMonthWmc = ($s->currentBillEntry && $isChargeUnpaid($s->currentBillEntry)) ? $wmcPerMonth : 0;
                            $remainingBalance = round($s->currentBalance - $s->currentBill - $currentMonthWmc, 2);
                            $s->arrearsPy = $remainingBalance > 0 ? $remainingBalance : 0;
                            $s->penaltyAmount = 0; // First month in Method A has no penalty
                        } else {
                            // Method A: PY = SUM(billamount) of unpaid principal months BEFORE current billing month
                            $s->arrearsPy = $sumBillamountBeforeCurrent;
                        }
                        $s->usePyFormula = false;
                    } else {
                        // METHOD B â€” Billing Due Date â†’ Current Billing Month. Current Bill = 0. Arrears CY = all unpaid principal; Arrears PY = 0.
                        $s->currentBill = 0;
                        $s->penaltyAmount = $penaltyUnpaidSum;
                        $s->maintenance = $wmcUnpaidSum > 0 ? $wmcUnpaidSum : round($wmcPerMonth * $unpaidPrincipalMonths, 2);
                        $s->arrearsCy = $unpaidPrincipalSum > 0 ? round($unpaidPrincipalSum, 2) : round($principalPerMonth * $unpaidPrincipalMonths, 2);
                        $s->arrearsPy = 0;
                        $s->usePyFormula = false;
                    }
                    } // end !$payOnlyOneMonthApplied
                }
    }

    private function applyBillMonthModeBreakdown(BillMonthDetailsState $s): void
    {
        if (!$s->dateRangeMode) {
                    // Always use date and due_date from the database to drive logic:
                // - BILLING: ledger.date = when bill applies (start); schedule.due_date or ledger.due_date = when payment is due (e.g. 12/16); penalty starts the day after (12/17).
                // - PENALTY: ledger.date = when penalty is effective (e.g. 12/17); ledger.due_date = which bill it relates to.
                $billingScheduleId = null;
                $billingDueDateFromLedger = null;
                
                foreach ($s->matchingEntries as $ledger) {
                    if ($ledger->trans === 'BILLING' || $ledger->trans === 'BILL') {
                        $billAmount = (float)$ledger->billamount;
                        // Resolve due_date from DB: ledger.due_date first, then schedule.due_date (when payment is due)
                        $entryDueDate = null;
                        if (!empty($ledger->due_date)) {
                            $entryDueDate = $ledger->due_date instanceof Carbon ? $ledger->due_date : Carbon::parse($ledger->due_date);
                        } elseif ($ledger->schedule_id) {
                            $sch = $this->scheduleById((int) $ledger->schedule_id);
                            if ($sch && !empty($sch->due_date)) {
                                $entryDueDate = $sch->due_date instanceof Carbon ? $sch->due_date : Carbon::parse($sch->due_date);
                            }
                        }
                        if ($s->isRange && $billAmount > 0) {
                            $s->billingEntriesWithDueDate[] = ['billamount' => $billAmount, 'due_date' => $entryDueDate];
                        }
                        $s->currentBill += $billAmount;
                        if ($billAmount > 0) {
                            $s->principalFromBilling = $billAmount;
                            $billingScheduleId = $ledger->schedule_id ?? null;
                            if (!empty($ledger->due_date)) {
                                $billingDueDateFromLedger = $ledger->due_date instanceof Carbon
                                    ? $ledger->due_date
                                    : Carbon::parse($ledger->due_date);
                            }
                        }
                        $s->maintenance += (float)$ledger->others;
                    } elseif ($ledger->trans === 'PENALTY') {
                        $s->penaltyAmount = max(
                            (float)($ledger->penalty ?? 0),
                            (float)($ledger->debit ?? 0)
                        );
                        $s->penaltyAmount += $s->penaltyAmount;
                    } else {
                        $s->others += (float)$ledger->debit;
                    }
                }
                
                // Principal for overdue: total current bill from BILLING in this period, or latest unpaid BILLING before period end
                if ($s->currentBill > 0 && $s->principalFromBilling <= 0) {
                    $s->principalFromBilling = $s->currentBill;
                }
                if ($s->principalFromBilling <= 0) {
                    $latestBillingBeforePeriod = \App\Models\ConsumerLedger::query()->where(mr_col('consumer_zone_id'), $s->consumer->id)
                        ->whereIn(mr_col('trans'), ['BILLING', 'BILL'])
                        ->where(mr_col('date'), '<=', $s->toMonthDate->format('Y-m-d'))
                        ->where(mr_col('billamount'), '>', 0)
                        ->orderBy('date', 'desc')
                        ->first();
                    if ($latestBillingBeforePeriod) {
                        $s->principalFromBilling = (float) $latestBillingBeforePeriod->billamount;
                        $billingScheduleId = $billingScheduleId ?: $latestBillingBeforePeriod->schedule_id;
                        // Use due_date from this BILLING ledger (DB) for overdue logic when present
                        if (!empty($latestBillingBeforePeriod->due_date)) {
                            $billingDueDateFromLedger = $latestBillingBeforePeriod->due_date instanceof Carbon
                                ? $latestBillingBeforePeriod->due_date
                                : Carbon::parse($latestBillingBeforePeriod->due_date);
                        }
                    }
                }
                // Due date for overdue logic: prefer ledger.due_date from DB, then schedule.due_date (when payment is due; penalty applies from day after)
                if ($billingDueDateFromLedger) {
                    $s->dueDateForOverdue = $billingDueDateFromLedger;
                } elseif ($billingScheduleId) {
                    $billingSchedule = $this->scheduleById((int) $billingScheduleId);
                    if ($billingSchedule && $billingSchedule->due_date) {
                        $s->dueDateForOverdue = $billingSchedule->due_date instanceof Carbon
                            ? $billingSchedule->due_date
                            : Carbon::parse($billingSchedule->due_date);
                    }
                }
        
                $s->arrears = 0;
                $s->arrearsCy = 0;
                $s->arrearsPy = 0;
        
                // Previous month date range (for "is previous month paid?" and for Arrears â€” Previous Month principal)
                $prevMonthStart = $s->fromMonthDate->copy()->subMonth()->startOfMonth();
                $prevMonthEnd = $s->fromMonthDate->copy()->subMonth()->endOfMonth();
                $prevFromStr = $prevMonthStart->format('Y-m-d');
                $prevToStr = $prevMonthEnd->format('Y-m-d');
        
                // Check if previous month is paid (using paid_at): if paid, Arrears â€” Previous Month = 0 so it won't appear in breakdown
                $prevMonthPaid = false;
                $prevSchedulesInRange = MeterReadingSchedule::query()->where(mr_col('consumer_zone_id'), $s->consumer->id)
                    ->whereBetween(mr_col('bill_month'), [$prevFromStr, $prevToStr])
                    ->pluck(mr_col('id'));
                if ($prevSchedulesInRange->isNotEmpty()) {
                    $prevReadingsInRange = DB::table(mr_col('downloaded_readings'))->whereIn(mr_col('schedule_id'), $prevSchedulesInRange->toArray())->pluck(mr_col('id'));
                    if ($prevReadingsInRange->isNotEmpty()) {
                        $prevMonthPaid = DB::table(mr_col('consumer_payments'))
                            ->whereIn(mr_col('reading_id'), $prevReadingsInRange->toArray())
                            ->whereNotNull(mr_col('paid_at'))
                            ->whereRaw('DATE(paid_at) BETWEEN ? AND ?', [$prevFromStr, $prevToStr])
                            ->exists();
                    }
                    if (!$prevMonthPaid) {
                        $prevMonthPaid = \App\Models\ConsumerLedger::query()->where(mr_col('consumer_zone_id'), $s->consumer->id)
                            ->where(mr_col('trans'), 'PAYMENT')
                            ->whereNotNull(mr_col('paid_at'))
                            ->whereIn(mr_col('schedule_id'), $prevSchedulesInRange->toArray())
                            ->whereRaw('DATE(paid_at) BETWEEN ? AND ?', [$prevFromStr, $prevToStr])
                            ->exists();
                    }
                }
                if (!$prevMonthPaid) {
                    $prevMonthPaid = DB::table(mr_col('consumer_ledgers as cl'))
                        ->join(mr_col('consumer_zone as cz'), mr_col('cz.id'), '=', mr_col('cl.consumer_zone_id'))
                        ->where(mr_col('cl.trans'), 'PAYMENT')
                        ->whereNotNull(mr_col('cl.paid_at'))
                        ->whereRaw('DATE(cl.paid_at) BETWEEN ? AND ?', [$prevFromStr, $prevToStr])
                        ->where(function ($q) use ($s) {
                            $q->where(mr_col('cz.account_no'), $s->accountNumber)
                                ->orWhereRaw("REPLACE(cz.account_no, '-', '') = ?", [$s->normalizedAccount])
                                ->orWhereRaw("TRIM(LEADING '0' FROM REPLACE(cz.account_no, '-', '')) = ?", [$s->normalizedAccountNoLeadingZero ?: '0']);
                        })
                        ->exists();
                }
        
                // Arrears â€” Previous Month = previous month's unpaid principal only (e.g. December bill 195), not full balance (234.50).
                // If previous month is paid (paid_at set), show 0 so it does not appear in breakdown.
                if ($prevMonthPaid) {
                    $s->arrearsPy = 0;
                } else {
                    $prevMonthPrincipal = \App\Models\ConsumerLedger::query()->where(mr_col('consumer_zone_id'), $s->consumer->id)
                        ->whereIn(mr_col('trans'), ['BILLING', 'BILL'])
                        ->where(function ($q) use ($prevSchedulesInRange, $prevFromStr, $prevToStr) {
                            if ($prevSchedulesInRange->isNotEmpty()) {
                                $q->whereIn(mr_col('schedule_id'), $prevSchedulesInRange->toArray());
                            }
                            $q->orWhereBetween('date', [$prevFromStr, $prevToStr]);
                        })
                        ->sum(DB::raw('COALESCE(billamount, 0)'));
                    $s->arrearsPy = round(max(0, (float) $prevMonthPrincipal), 2);
                }
                }
    }

    private function resolvePaymentStatusAndOverdueRules(BillMonthDetailsState $s): void
    {
        // Payment status: based only on OR # (official receipt number). Paid if this bill month has a payment with or_number set; otherwise Unpaid.
                $s->paymentStatus = 'unpaid';
                $paymentMonthStart = $s->fromMonthDate->copy()->startOfMonth();
                $paymentMonthEnd = $s->fromMonthDate->copy()->endOfMonth();
                $fromStr = $paymentMonthStart->format('Y-m-d');
                $toStr = $paymentMonthEnd->format('Y-m-d');
        
                $s->schedulesInRange = MeterReadingSchedule::query()->where(mr_col('consumer_zone_id'), $s->consumer->id)
                    ->whereBetween(mr_col('bill_month'), [$fromStr, $toStr])
                    ->pluck(mr_col('id'));
        
                if ($s->schedulesInRange->isNotEmpty()) {
                    $readingsInRange = DB::table(mr_col('downloaded_readings'))->whereIn(mr_col('schedule_id'), $s->schedulesInRange)->pluck(mr_col('id'));
                    if ($readingsInRange->isNotEmpty()) {
                        $hasOrNumber = DB::table(mr_col('consumer_payments'))
                            ->whereIn(mr_col('reading_id'), $readingsInRange)
                            ->whereNotNull(mr_col('or_number'))
                            ->whereRaw("TRIM(COALESCE(or_number, '')) != ''")
                            ->exists();
                        if ($hasOrNumber) {
                            $s->paymentStatus = 'paid';
                        }
                    }
                }
                // If no schedules/readings in range, also check downloaded_readings.official_receipt_number if column exists
                if ($s->paymentStatus !== 'paid' && $s->schedulesInRange->isNotEmpty()) {
                    $hasOrColumn = Schema::hasColumn('downloaded_readings', 'official_receipt_number');
                    if ($hasOrColumn) {
                        $readingsInRange = DB::table(mr_col('downloaded_readings'))->whereIn(mr_col('schedule_id'), $s->schedulesInRange)->pluck(mr_col('id'));
                        if ($readingsInRange->isNotEmpty()) {
                            $hasOrInReadings = DB::table(mr_col('downloaded_readings'))
                                ->whereIn(mr_col('id'), $readingsInRange)
                                ->whereNotNull(mr_col('official_receipt_number'))
                                ->whereRaw("TRIM(COALESCE(official_receipt_number, '')) != ''")
                                ->exists();
                            if ($hasOrInReadings) {
                                $s->paymentStatus = 'paid';
                            }
                        }
                    }
                }
                // Only when not in date-range mode (bill month mode).
                if (!$s->dateRangeMode) {
                // Rule: Bill 195 issued Dec 1â€“16 (date), due_date 12/16 â†’ no penalty before due_date. After due_date (Dec 17â€“Jan 1): penalty 19.5, maintenance 20.
                // If still unpaid in Jan, Feb view: carry 195, penalty 39, maintenance 40, overdue 390, no new bill. Always use date and due_date from DB.
                if ($s->isRange && $s->paymentStatus !== 'paid' && !empty($s->billingEntriesWithDueDate)) {
                    $currentBillFromRule = 0;
                    $arrearsPrincipal = 0;
                    $earliestDueInRange = null;
                    $overdueBillCount = 0;
                    $toMonthDateEnd = $s->toMonthDate->copy()->endOfDay();
                    foreach ($s->billingEntriesWithDueDate as $entry) {
                        $due = $entry['due_date'];
                        $amt = $entry['billamount'];
                        if ($due === null || $due->gt($toMonthDateEnd)) {
                            // due_date after end of range (or missing) â†’ bill not yet due at end of range â†’ current
                            $currentBillFromRule += $amt;
                        } else {
                            // due_date <= end of range â†’ overdue by end of range (use date/due_date from DB)
                            $arrearsPrincipal += $amt;
                            $overdueBillCount++;
                            if ($earliestDueInRange === null || $due->lt($earliestDueInRange)) {
                                $earliestDueInRange = $due;
                            }
                        }
                    }
                    if ($arrearsPrincipal > 0 && $earliestDueInRange) {
                        // Overdue periods = months from earliest due_date to end of range (date/due_date from DB)
                        $overduePeriodsRange = (int) max(1, $earliestDueInRange->diffInMonths($s->toMonthDate));
                        $overduePeriodsRange = min($overduePeriodsRange, 12);
                        $s->currentBill = $currentBillFromRule;
                        $s->arrearsCy = round($arrearsPrincipal, 2);
                        // Penalty = 10% per bill per period: 195â†’19.5 (1 period), 390â†’39 (2 periods). Use per-bill Ã— periods.
                        $perBillPrincipal = $overdueBillCount > 0 ? $arrearsPrincipal / $overdueBillCount : $arrearsPrincipal;
                        $s->penaltyAmount = round($perBillPrincipal * 0.10 * $overduePeriodsRange, 2);
                        $s->maintenance = round(20 * $overduePeriodsRange, 2); // 20 first period, 40 second
                    } elseif ($arrearsPrincipal > 0) {
                        $s->currentBill = $currentBillFromRule;
                        $s->arrearsCy = round($arrearsPrincipal, 2);
                        $s->penaltyAmount = round($arrearsPrincipal * 0.10, 2);
                        $s->maintenance = 20;
                    } else {
                        $s->currentBill = $currentBillFromRule;
                    }
                }
        
                // Overdue breakdown for single month (or range with no BILLING in range) â€” use date and due_date from DB:
                // Period 1 (date before due_date): Current 195, Penalty 0, Maintenance 20, Arrears CY 0
                // Period 2 (after due_date, 1 month): Current 0, Penalty 19.5, Maintenance 20, Arrears CY 195
                // Period 4 (after due_date, 2 months): Current 0, Penalty 39, Maintenance 40, Arrears CY 390
                $usedRangeRule = $s->isRange && $s->paymentStatus !== 'paid' && !empty($s->billingEntriesWithDueDate);
                if (!$usedRangeRule && $s->paymentStatus !== 'paid' && $s->dueDateForOverdue && $s->principalFromBilling > 0 && $s->dueDateForOverdue->lt($s->toMonthDate)) {
                    // Only treat as "overdue-only" period (no new bill) when there is no BILLING in this range
                    if ($s->currentBill <= 0) {
                        // Number of full months overdue: Dec 16 due â†’ Jan 31 = 1 period, â†’ Feb 28 = 2 periods
                        $overduePeriods = (int) max(1, $s->dueDateForOverdue->diffInMonths($s->toMonthDate));
                        $overduePeriods = min($overduePeriods, 12);
                        $s->arrearsCy = round($s->principalFromBilling * $overduePeriods, 2);
                        $s->penaltyAmount = round($s->principalFromBilling * 0.10 * $overduePeriods, 2);
                        $s->maintenance = round(20 * $overduePeriods, 2);
                        $s->currentBill = 0; // Overdue period: no new bill in breakdown
                    } else {
                        // Period has a new bill (e.g. Jan 2â€“16): add carried penalty/maintenance; Arrears â€” Previous Month not computed (stays 0.00)
                        $previousPrincipal = 0;
                        $previousDueDate = null;
                        $latestBillingBeforePeriod = \App\Models\ConsumerLedger::query()->where(mr_col('consumer_zone_id'), $s->consumer->id)
                            ->whereIn(mr_col('trans'), ['BILLING', 'BILL'])
                            ->where(mr_col('date'), '<', $s->fromMonthDate->format('Y-m-d'))
                            ->where(mr_col('billamount'), '>', 0)
                            ->orderBy('date', 'desc')
                            ->first();
                        if ($latestBillingBeforePeriod) {
                            $prevBillDate = $latestBillingBeforePeriod->date;
                            $prevAmount = (float) $latestBillingBeforePeriod->billamount;
                            $paidBeforeThisPeriod = \App\Models\ConsumerLedger::query()->where(mr_col('consumer_zone_id'), $s->consumer->id)
                                ->where(mr_col('trans'), 'PAYMENT')
                                ->whereNotNull(mr_col('paid_at'))
                                ->where(mr_col('date'), '>=', $prevBillDate)
                                ->where(mr_col('date'), '<', $s->fromMonthDate->format('Y-m-d'))
                                ->exists();
                            if (!$paidBeforeThisPeriod) {
                                $previousPrincipal = $prevAmount;
                                $prevScheduleId = $latestBillingBeforePeriod->schedule_id ?? null;
                                if ($prevScheduleId) {
                                    $prevSchedule = $this->scheduleById((int) $prevScheduleId);
                                    if ($prevSchedule && $prevSchedule->due_date) {
                                        $previousDueDate = $prevSchedule->due_date instanceof Carbon
                                            ? $prevSchedule->due_date
                                            : Carbon::parse($prevSchedule->due_date);
                                    }
                                }
                            }
                        }
                        if ($previousPrincipal > 0) {
                            $carriedOverduePeriods = 1;
                            if ($previousDueDate && $previousDueDate->lt($s->fromMonthDate)) {
                                $carriedOverduePeriods = (int) max(1, $previousDueDate->diffInMonths($s->fromMonthDate->copy()->subDay()) + 1);
                                $carriedOverduePeriods = min($carriedOverduePeriods, 12);
                            }
                            $s->penaltyAmount += round($previousPrincipal * 0.10 * $carriedOverduePeriods, 2);
                            $s->maintenance += round(20 * $carriedOverduePeriods, 2);
                        }
                    }
                }
                }
                if ($s->paymentStatus === 'paid') {
                    $s->arrearsCy = 0;
                    $s->arrearsPy = 0;
                }
        
                // When previous month is paid (e.g. November all 0.00), December must show Arrears CY 0, Arrears PY 0 â€” compute from displayed period (toMonthDate)
                $displayedPrevMonthStart = $s->toMonthDate->copy()->subMonth()->startOfMonth();
                $displayedPrevMonthEnd = $s->toMonthDate->copy()->subMonth()->endOfMonth();
                $displayedPrevFromStr = $displayedPrevMonthStart->format('Y-m-d');
                $displayedPrevToStr = $displayedPrevMonthEnd->format('Y-m-d');
                $displayedPrevMonthPaid = false;
                $displayedPrevSchedules = MeterReadingSchedule::query()->where(mr_col('consumer_zone_id'), $s->consumer->id)
                    ->whereBetween(mr_col('bill_month'), [$displayedPrevFromStr, $displayedPrevToStr])
                    ->pluck(mr_col('id'));
                if ($displayedPrevSchedules->isNotEmpty()) {
                    $displayedPrevReadings = DB::table(mr_col('downloaded_readings'))->whereIn(mr_col('schedule_id'), $displayedPrevSchedules->toArray())->pluck(mr_col('id'));
                    if ($displayedPrevReadings->isNotEmpty()) {
                        $displayedPrevMonthPaid = DB::table(mr_col('consumer_payments'))
                            ->whereIn(mr_col('reading_id'), $displayedPrevReadings->toArray())
                            ->whereNotNull(mr_col('paid_at'))
                            ->whereRaw('DATE(paid_at) BETWEEN ? AND ?', [$displayedPrevFromStr, $displayedPrevToStr])
                            ->exists();
                    }
                    if (!$displayedPrevMonthPaid) {
                        $displayedPrevMonthPaid = \App\Models\ConsumerLedger::query()->where(mr_col('consumer_zone_id'), $s->consumer->id)
                            ->where(mr_col('trans'), 'PAYMENT')
                            ->whereNotNull(mr_col('paid_at'))
                            ->whereIn(mr_col('schedule_id'), $displayedPrevSchedules->toArray())
                            ->whereRaw('DATE(paid_at) BETWEEN ? AND ?', [$displayedPrevFromStr, $displayedPrevToStr])
                            ->exists();
                    }
                }
                if (!$displayedPrevMonthPaid) {
                    $displayedPrevMonthPaid = DB::table(mr_col('consumer_ledgers as cl'))
                        ->join(mr_col('consumer_zone as cz'), mr_col('cz.id'), '=', mr_col('cl.consumer_zone_id'))
                        ->where(mr_col('cl.trans'), 'PAYMENT')
                        ->whereNotNull(mr_col('cl.paid_at'))
                        ->whereRaw('DATE(cl.paid_at) BETWEEN ? AND ?', [$displayedPrevFromStr, $displayedPrevToStr])
                        ->where(function ($q) use ($s) {
                            $q->where(mr_col('cz.account_no'), $s->accountNumber)
                                ->orWhereRaw("REPLACE(cz.account_no, '-', '') = ?", [$s->normalizedAccount])
                                ->orWhereRaw("TRIM(LEADING '0' FROM REPLACE(cz.account_no, '-', '')) = ?", [$s->normalizedAccountNoLeadingZero ?: '0']);
                        })
                        ->exists();
                }
                // When previous month is paid: zero Arrears PY; zero Arrears CY only in Method A (before due)
                if ($displayedPrevMonthPaid) {
                    $s->arrearsPy = 0;
                    if ($s->methodIsA) {
                        $s->arrearsCy = 0;
                    }
                }
        
                // Single bill month: only zero Arrears CY in Method A (before due). Keep CY in Method B.
                if ($s->billMonthFromKey !== null && $s->billMonthFromKey === $s->billMonthToKey && $s->methodIsA) {
                    $s->arrearsCy = 0;
                }
        
                // 1-month breakdown when billing exists: PY = carried balance (current_balance - current_bill), e.g. 120 after Jan/Dec paid
                if (
                    !$s->dateRangeMode
                    && $s->schedulesInRange->isNotEmpty()
                    && $s->currentBill > 0
                    && round($s->arrearsCy, 2) == 0
                    && !($s->methodIsA ?? false && $s->isFirstMonthMethodA ?? false)
                ) {
                    $s->arrearsPy = max(0, round($s->currentBalance - $s->currentBill, 2));
                }
        
                // No billing in selected month: do not force Current = 0 here.
                // applyDatabaseBreakdownAndCredits keeps the latest unpaid bill as current
                // until the next-month billing exists.
                $hasLedgerBillingForMonth = isset($s->hasBillingEntriesInRange) ? $s->hasBillingEntriesInRange : true;
                $s->isNoBillingInMonth = ($s->schedulesInRange->isEmpty() && !$hasLedgerBillingForMonth) || ($s->dateRangeMode && $s->noBillingInViewedMonth && !$hasLedgerBillingForMonth);
    }

    private function applyDatabaseBreakdownAndCredits(Request $request, BillMonthDetailsState $s): void
    {
        // Balance as of end of previous year: split arrears by year so balance from 2025 â†’ PY, from current year â†’ CY.
                $balanceEndOfPreviousYear = $this->getLedgerBalanceAsOfDate((int) $s->consumer->id, Carbon::now()->subYear()->endOfYear()->format('Y-m-d'));
        
                // Always use database-backed breakdown (paid_at only).
                // Latest unpaid BILLING stays Current until the next-month billing is posted.
                $billingController = app(BillingProcessController::class);
                $asOfDate = $request->input('transaction_date') ? Carbon::parse($request->input('transaction_date')) : Carbon::now();
                $selectedBillMonthYmd = null;
                if (!empty($s->billMonthFromKey) && $s->billMonthFromKey === $s->billMonthToKey) {
                    $parts = explode('-', $s->billMonthFromKey);
                    if (count($parts) === 2) {
                        $selectedBillMonthYmd = $parts[1] . '-' . $parts[0];
                    }
                }
                $viewType = $this->resolveBreakdownViewType((int) $s->consumer->id, $selectedBillMonthYmd);
                $dbBreakdown = $billingController->getBillingBreakdownData((int) $s->consumer->id, $viewType, $asOfDate, null, $selectedBillMonthYmd);
                $s->currentBill = (float) ($dbBreakdown['current_billing'] ?? 0);
                $s->penaltyAmount = (float) ($dbBreakdown['penalty'] ?? 0);
                $s->maintenance = (float) ($dbBreakdown['water_maintenance_charge'] ?? 0);
                $s->arrearsCy = (float) ($dbBreakdown['current_arrears'] ?? 0);
                $s->arrearsPy = (float) ($dbBreakdown['prio_years'] ?? 0);
                $hasDbCurrentBillForSelectedMonth = !empty($selectedBillMonthYmd) && round($s->currentBill, 2) > 0;

                if (round((float) $s->currentBalance, 2) <= 0.009) {
                    $s->arrearsCy = 0.0;
                    $s->arrearsPy = 0.0;
                }
        
                // Carry credit from latest balance before selected range start
                // (e.g. previous month PAYMENT leaves -0.10, next month bill should reduce by 0.10).
                $carryCreditBeforeRange = 0.0;
                try {
                    $rangeStart = $s->fromMonthDate->copy()->startOfDay();
                    $latestBeforeRange = \App\Models\ConsumerLedger::query()->where(mr_col('consumer_zone_id'), $s->consumer->id)
                        ->whereNotNull(mr_col('balance'))
                        ->whereRaw('COALESCE(txtime, date) < ?', [$rangeStart->format('Y-m-d H:i:s')])
                        ->orderByRaw('COALESCE(txtime, date) DESC')
                        ->orderBy(mr_col('id'), 'desc')
                        ->first();
                    // Treat prior negative balance as usable carry-credit only when current displayed balance
                    // is also non-positive; if current balance is positive, do not consume current bill.
                    if (
                        $latestBeforeRange
                        && (float)($latestBeforeRange->balance ?? 0) < 0
                        && (float)$s->currentBalance <= 0
                    ) {
                        $carryCreditBeforeRange = abs(round((float)($latestBeforeRange->balance ?? 0), 2));
                    }
                } catch (Throwable $e) {
                    $carryCreditBeforeRange = 0.0;
                }
        
                // PRE-DUE credit handling:
                // If past balance is negative (credit), consume Current Bill first, then Maintenance.
                // Example: -377.06 credit, Current Bill 726.80 => Current Bill becomes 349.74.
                if ($viewType === 'pre_due') {
                    $credit = 0.0;
                    if ($balanceEndOfPreviousYear < 0) {
                        $credit = abs(round((float) $balanceEndOfPreviousYear, 2));
                    }
                    $credit = max($credit, $carryCreditBeforeRange);
                    if ($credit > 0) {
                        $appliedToCurrentBill = min($credit, max(0.0, $s->currentBill));
                        $s->currentBill = round(max(0.0, $s->currentBill - $appliedToCurrentBill), 2);
                        $credit = round($credit - $appliedToCurrentBill, 2);
        
                        if ($credit > 0) {
                            $appliedToMaintenance = min($credit, max(0.0, $s->maintenance));
                            $s->maintenance = round(max(0.0, $s->maintenance - $appliedToMaintenance), 2);
                        }
                    }
        
                    // If selected-month charges already consume the displayed current balance,
                    // there is no remaining past balance to place into arrears.
                    $remainingAfterSelected = round($s->currentBalance - $s->currentBill - $s->penaltyAmount - $s->maintenance, 2);
                    if ($remainingAfterSelected <= 0) {
                        $s->arrearsCy = 0.0;
                        $s->arrearsPy = 0.0;
                    }
                }
        
                // POST-DUE credit handling:
                // For overdue month view, principal is often shown in Arrears CY.
                // Apply available credit to principal first and display remaining principal as Current Bill.
                if ($viewType === 'post_due') {
                    $credit = 0.0;
                    if ($balanceEndOfPreviousYear < 0) {
                        $credit = abs(round((float) $balanceEndOfPreviousYear, 2));
                    }
                    $credit = max($credit, $carryCreditBeforeRange);
                    // Also derive credit from reconciliation gap:
                    // if (principal + penalty + maintenance + PY) is greater than displayed current balance,
                    // the difference is an available credit that should reduce principal.
                    $computedBreakdownTotal = round(
                        max(0.0, $s->currentBill)
                        + max(0.0, $s->arrearsCy)
                        + max(0.0, $s->arrearsPy)
                        + max(0.0, $s->penaltyAmount)
                        + max(0.0, $s->maintenance),
                        2
                    );
                    $derivedCredit = round(max(0.0, $computedBreakdownTotal - max(0.0, (float) $s->currentBalance)), 2);
                    $credit = max($credit, $derivedCredit);
        
                    $principalBucket = round(max(0.0, $s->currentBill) + max(0.0, $s->arrearsCy), 2);
                    if ($credit > 0 && $principalBucket > 0) {
                        $principalAfterCredit = round(max(0.0, $principalBucket - $credit), 2);
                        $s->currentBill = $principalAfterCredit;
                        $s->arrearsCy = 0.0;
                    }
                }
        
                // PY fallback: if the DB found no prior-year billing rows (arrears_py = 0) but the ledger
                // shows a prior-year balance, fill arrears_py from whatever balance remains after accounting
                // for currentBill + penalty + WMC + CY. This keeps Jan view (CY > 0, PY = 0 from DB) and
                // Feb view (PY directly from DB) using the same underlying balance so totals stay consistent.
                // Also handles accounts with no billing schedule: splits balance into PY + CY using the
                // end-of-previous-year ledger balance so unpaid prior-year amounts show correctly.
                if (round($s->arrearsPy, 2) == 0 && $balanceEndOfPreviousYear > 0) {
                    $carriedForPy = max(0, round($s->currentBalance - $s->currentBill - $s->penaltyAmount - $s->maintenance - $s->arrearsCy, 2));
                    $s->arrearsPy = min(round($balanceEndOfPreviousYear, 2), $carriedForPy);
                    // If CY was also zero from DB (e.g. no billing rows at all), fill CY from whatever balance
                    // remains after PY is accounted for so the breakdown always sums to currentBalance.
                    if (round($s->arrearsCy, 2) == 0) {
                        $s->arrearsCy = max(0, round($s->currentBalance - $s->currentBill - $s->penaltyAmount - $s->maintenance - $s->arrearsPy, 2));
                    }
                }
        
                // No billing in selected month OR no schedule: reconcile breakdown to current balance only when the
                // DB breakdown has no PY/CY data. If the DB already returned non-zero PY or CY, trust those values
                // so the same formula (year-based PY, year+month for CY) is used regardless of which month is selected.
                $dbHasArrears = (round($s->arrearsCy, 2) + round($s->arrearsPy, 2)) > 0;
                $applyBalanceSplit = ($s->isNoBillingInMonth || $s->schedulesInRange->isEmpty()) && $s->currentBalance > 0 && !$dbHasArrears;
                // Latest unpaid bill stays current until next-month billing exists.
                // Do not reclassify that current amount into arrears just because the
                // viewed month has no schedule yet.
                if ($hasDbCurrentBillForSelectedMonth || round($s->currentBill, 2) > 0) {
                    $applyBalanceSplit = false;
                }
                if ($applyBalanceSplit) {
                    $s->currentBill = 0;
                    $remainder = round($s->currentBalance - $s->currentBill - $s->penaltyAmount - $s->maintenance, 2);
                    $remainder = max(0, $remainder);
                    $s->arrearsPy = min(max(0, round($balanceEndOfPreviousYear, 2)), $remainder);
                    $s->arrearsCy = max(0, round($remainder - $s->arrearsPy, 2));
                }
                // 1-month carried balance: only overwrite PY/CY when dbBreakdown returned both zero
                // (so we reconcile from displayed current balance).
                // NOTE: single bill-month requests are normalized into dateRangeMode earlier,
                // so allow this fallback when a single bill month key is selected.
                $isSingleBillMonthSelection = ($s->billMonthFromKey !== null && $s->billMonthFromKey === $s->billMonthToKey);
                if (
                    !$applyBalanceSplit
                    && (!$s->dateRangeMode || $isSingleBillMonthSelection)
                    && $s->schedulesInRange->isNotEmpty()
                    && $s->currentBill > 0
                    && round($s->arrearsCy, 2) == 0
                    && round($s->arrearsPy, 2) == 0
                    && $s->currentBalance > $s->currentBill
                    && !$hasDbCurrentBillForSelectedMonth
                ) {
                    // Carried balance should only be the remainder after selected-month charges
                    // (current bill + penalty + maintenance), not just current bill alone.
                    $carried = round($s->currentBalance - $s->currentBill - $s->penaltyAmount - $s->maintenance, 2);
                    $carried = max(0, $carried);
                    $s->arrearsPy = min(max(0, round($balanceEndOfPreviousYear, 2)), $carried);
                    $s->arrearsCy = max(0, round($carried - $s->arrearsPy, 2));
                }
    }

    private function applyOrNumberAndWmcLogic(Request $request, BillMonthDetailsState $s): void
    {
        $s->orNumberInput = trim((string) $request->input('or_number', ''));
                $s->orPayment = null;
                if ($s->orNumberInput !== '') {
                    $s->orPayment = ConsumerPayment::forConsumerZone($s->consumer->id)
                        ->where(mr_col('or_number'), $s->orNumberInput)
                        ->first();
                    // Fallback for legacy/misaligned records where consumer_zone_id is null/wrong but OR is valid.
                    if (!$s->orPayment) {
                        $s->orPayment = ConsumerPayment::query()->where(mr_col('or_number'), $s->orNumberInput)
                            ->orderBy(mr_col('paid_at'), 'desc')
                            ->orderBy(mr_col('id'), 'desc')
                            ->first();
                    }
                }
        
                // Paid-month fallback from consumer_payments:
                // apply only when remaining balance is effectively zero.
                // If balance remains, keep ledger/date-based computed breakdown (no paid_at takeover).
                // Skip this fallback when OR was explicitly provided; explicit OR should control the breakdown.
                if (
                    $s->orNumberInput === ''
                    && $s->paymentStatus === 'paid'
                    && $s->schedulesInRange->isNotEmpty()
                    && round((float) $s->currentBalance, 2) <= 0.009
                ) {
                    $readingsInRange = DB::table(mr_col('downloaded_readings'))->whereIn(mr_col('schedule_id'), $s->schedulesInRange)->pluck(mr_col('id'));
                    if ($readingsInRange->isNotEmpty()) {
                        $paidPayment = ConsumerPayment::whereIn('reading_id', $readingsInRange)
                            ->whereNotNull(mr_col('paid_at'))
                            ->orderBy(mr_col('paid_at'), 'desc')
                            ->first();
                        if ($paidPayment) {
                            $s->currentBill = (float)($paidPayment->current_billing ?? 0);
                            $s->penaltyAmount = (float)($paidPayment->current_penalty ?? 0);
                            $s->maintenance = (float)($paidPayment->mr_arrears ?? 0);
                            $s->arrearsCy = (float)($paidPayment->current_arrears ?? 0);
                            $s->arrearsPy = (float)($paidPayment->prio_years ?? 0);
                            $s->seniorCitizenDiscount = (float)($paidPayment->senior_citizen_discount ?? 0);
                        }
                    }
                }
        
                // Preserve computed ledger WMC so OR mode can fallback when OR row has no WMC.
                $ledgerComputedMaintenance = (float) $s->maintenance;
        
                // When OR # is provided, use only that OR's payment breakdown for this consumer.
                // If OR is not found, keep the computed month breakdown and only mark unpaid.
                // This keeps new/unused OR flow aligned with bill-month/date computation.
                if ($s->orNumberInput !== '') {
                    if ($s->orPayment) {
                        $s->paymentStatus = 'paid';
                        $s->currentBill = (float)($s->orPayment->current_billing ?? 0);
                        $s->penaltyAmount = (float)($s->orPayment->current_penalty ?? 0);
                        $orMaintenance = (float)($s->orPayment->mr_arrears ?? 0);
                        // OR fallback rule: if paid OR has zero WMC but ledger breakdown has one, keep ledger WMC.
                        $s->maintenance = ($orMaintenance <= 0.009 && $ledgerComputedMaintenance > 0.009)
                            ? round($ledgerComputedMaintenance, 2)
                            : $orMaintenance;
                        $s->arrearsCy = (float)($s->orPayment->current_arrears ?? 0);
                        $s->arrearsPy = (float)($s->orPayment->prio_years ?? 0);
                        $s->seniorCitizenDiscount = (float)($s->orPayment->senior_citizen_discount ?? 0);
                        $s->others = (float)($s->orPayment->current_mr ?? 0);
        
                        // Reclassification rule (same intent as penalty split):
                        // when OR has zero WMC but ledger contributes WMC, do not inflate total due.
                        // Move the fallback WMC amount out of DM/arrears bucket.
                        if ($orMaintenance <= 0.009 && $s->maintenance > 0.009) {
                            $wmcTransferredFromDm = min(round($s->maintenance, 2), round(max(0.0, (float) $s->arrearsCy), 2));
                            if ($wmcTransferredFromDm > 0.009) {
                                $s->arrearsCy = round(max(0.0, (float) $s->arrearsCy - $wmcTransferredFromDm), 2);
                            }
                        }
                    } else {
                        // Unused/new OR: keep computed ledger breakdown and only mark unpaid.
                        // Do not collapse all amounts into Current Bill; preserve month split (bill/penalty/wmc/arrears).
                        $s->paymentStatus = 'unpaid';
                    }
                }
        
                // For unpaid next-breakdown view (no explicit paid OR), when a payment exists for the
                // same current billing cycle, treat WMC as already covered in that cycle's split.
                // Keep total due unchanged by moving the same amount to Arrears CY.
                $wmcCoveredInCycle = false;
                if (!($s->orNumberInput !== '' && $s->orPayment) && $s->maintenance > 0.009 && $s->paymentStatus !== 'paid') {
                    try {
                        $cycleStart = null;
                        $cycleEnd = null;
                        $cycleScheduleId = null;
                        if (isset($s->currentBillEntry) && is_array($s->currentBillEntry)) {
                            if (!empty($s->currentBillEntry['date'])) {
                                $cycleStart = $s->currentBillEntry['date'] instanceof Carbon
                                    ? $s->currentBillEntry['date']->copy()->startOfDay()
                                    : Carbon::parse($s->currentBillEntry['date'])->startOfDay();
                            }
                            if (!empty($s->currentBillEntry['due_date'])) {
                                $cycleEnd = $s->currentBillEntry['due_date'] instanceof Carbon
                                    ? $s->currentBillEntry['due_date']->copy()->endOfDay()
                                    : Carbon::parse($s->currentBillEntry['due_date'])->endOfDay();
                            }
                            if (!empty($s->currentBillEntry['schedule_id'])) {
                                $cycleScheduleId = (int) $s->currentBillEntry['schedule_id'];
                            }
                        }
        
                        $paymentQuery = \App\Models\ConsumerLedger::query()->where(mr_col('consumer_zone_id'), $s->consumer->id)
                            ->where(DB::raw("UPPER(TRIM(trans))"), 'PAYMENT')
                            ->whereRaw('COALESCE(credit, 0) > 0');
                        if ($cycleScheduleId) {
                            $paymentQuery->where(mr_col('schedule_id'), $cycleScheduleId);
                        } elseif ($cycleStart && $cycleEnd) {
                            $paymentQuery
                                ->whereRaw('COALESCE(txtime, date) >= ?', [$cycleStart->format('Y-m-d H:i:s')])
                                ->whereRaw('COALESCE(txtime, date) <= ?', [$cycleEnd->format('Y-m-d H:i:s')]);
                        } else {
                            // Do not perform broad month-level matching when no cycle keys are available.
                            $paymentQuery->whereRaw('1 = 0');
                        }
                        $paymentExistsInCycle = $paymentQuery->exists();
        
                        if ($paymentExistsInCycle) {
                            $wmcShift = round((float) $s->maintenance, 2);
                            $s->maintenance = 0.0;
                            $s->arrearsCy = round((float) $s->arrearsCy + $wmcShift, 2);
                            $wmcCoveredInCycle = true;
                        }
                    } catch (Throwable $e) {
                        // Keep original split when cycle-payment check fails.
                    }
                }
        
                // Non-OR flow safeguard:
                // if WMC is missing in computed breakdown but latest unpaid BILLING carries "others",
                // restore WMC from ledger and reclassify it from CY arrears (do not inflate total due).
                if (!($s->orNumberInput !== '' && $s->orPayment) && $s->maintenance <= 0.009 && !$wmcCoveredInCycle) {
                    try {
                        $latestUnpaidBillingWithOthers = \App\Models\ConsumerLedger::query()->where(mr_col('consumer_zone_id'), $s->consumer->id)
                            ->whereIn(mr_col('trans'), ['BILLING', 'BILL'])
                            ->where(function ($q) {
                                $q->whereNull(mr_col('paid_at'))->orWhere(mr_col('paid_at'), '');
                            })
                            ->whereRaw('COALESCE(others, 0) > 0')
                            ->orderByRaw('COALESCE(date, txtime) DESC')
                            ->orderBy(mr_col('id'), 'desc')
                            ->first();
        
                        $ledgerWmc = round((float) ($latestUnpaidBillingWithOthers->others ?? 0), 2);
                        if ($ledgerWmc > 0.009) {
                            $s->maintenance = $ledgerWmc;
                            $wmcFromCy = min($ledgerWmc, round(max(0.0, (float) $s->arrearsCy), 2));
                            if ($wmcFromCy > 0.009) {
                                $s->arrearsCy = round(max(0.0, (float) $s->arrearsCy - $wmcFromCy), 2);
                            }
                        }
                    } catch (Throwable $e) {
                        // Keep original computed values when ledger fallback lookup fails.
                    }
                }
                
                // Senior discount based on the current billing volume only.
                // Rule:
                // - Applies automatically when consumer has SC DISCOUNT on bill_disc_percent.
                // - OSCA ID is optional and not required for eligibility.
                // - Use only the latest BILL/BILLING row (current billing). Older unpaid months are not added.
                // - Current billing is treated unpaid when FIFO payment credits do not fully cover it.
                // - 5% of WaterBillingService::calculate(min(volume, 30), category)
                //   so RES / COM-A/B/C / GOVT / INDUSTRIAL all use the same volume formula (31+ still uses 30 cu.m discount).
                if (!($s->orNumberInput !== '' && $s->orPayment) && $s->paymentStatus !== 'paid') {
                    $billDiscPercentRaw = $s->consumer->bill_disc_percent ?? null;
                    $billDiscPercentNorm = is_string($billDiscPercentRaw) ? strtoupper(trim($billDiscPercentRaw)) : null;
                    if (is_numeric($billDiscPercentRaw) && abs(((float) $billDiscPercentRaw) - 5.0) < 0.001) {
                        $billDiscPercentNorm = 'SC DISCOUNT';
                    }
                    // SC eligibility is driven by bill_disc_percent only; OSCA ID is optional.
                    $isSeniorConsumer = $billDiscPercentNorm === 'SC DISCOUNT';
        
                    if ($isSeniorConsumer) {
                        try {
                        $billingRows = DB::table(mr_col('consumer_ledgers as cl'))
                            ->where(mr_col('cl.consumer_zone_id'), $s->consumer->id)
                            ->whereIn(DB::raw("UPPER(TRIM(cl.trans))"), ['BILLING', 'BILL'])
                            ->whereNotNull(mr_col('cl.volume'))
                            ->where(mr_col('cl.volume'), '!=', '')
                            ->select('cl.id', 'cl.schedule_id', 'cl.date', 'cl.due_date', 'cl.volume', 'cl.debit', 'cl.billamount', 'cl.others')
                            ->orderBy(mr_col('cl.date'), 'asc')
                            ->orderBy(mr_col('cl.id'), 'asc')
                            ->get()
                            ->values();
        
                        $paymentRows = DB::table(mr_col('consumer_ledgers as pay'))
                            ->where(mr_col('pay.consumer_zone_id'), $s->consumer->id)
                            ->where(DB::raw("UPPER(TRIM(pay.trans))"), 'PAYMENT')
                            ->whereRaw('COALESCE(pay.credit, 0) > 0')
                            ->select('pay.date', 'pay.id', 'pay.credit')
                            ->orderBy(mr_col('pay.date'), 'asc')
                            ->orderBy(mr_col('pay.id'), 'asc')
                            ->get()
                            ->values();
        
                        $categoryCode = trim((string) ($s->consumer->category_code ?? ''));
                        $rateCode = trim((string) ($s->consumer->rate_code ?? ''));
                        $waterBilling = app(WaterBillingService::class);

                        $seniorDiscountTotal = 0.0;
                        // Allocate PAYMENT credits to BILLING charges FIFO by ledger date.
                        // Discount uses the latest billing row only (current billing), and only while that row is still unpaid.
                        $remainingPaymentCredit = (float) $paymentRows->sum(function ($p) {
                            return (float) ($p->credit ?? 0);
                        });

                        $currentBillingRow = null;
                        $currentBillingUnpaid = false;
                        foreach ($billingRows as $billingRow) {
                            $billingDebit = max(
                                0.0,
                                (float) ($billingRow->debit ?? 0),
                                (float) (($billingRow->billamount ?? 0) + ($billingRow->others ?? 0))
                            );

                            $covered = min($billingDebit, max(0.0, $remainingPaymentCredit));
                            $remainingPaymentCredit = max(0.0, $remainingPaymentCredit - $covered);
                            $billingRemaining = max(0.0, $billingDebit - $covered);

                            $currentBillingRow = $billingRow;
                            $currentBillingUnpaid = $billingRemaining > 0.01;
                        }
                        if ($currentBillingRow && $currentBillingUnpaid) {
                            $monthVolume = max(0.0, (float) ($currentBillingRow->volume ?? 0));
                            $seniorDiscountTotal = $waterBilling->seniorCitizenDiscount(
                                $monthVolume,
                                $categoryCode !== '' ? $categoryCode : null,
                                $rateCode !== '' ? $rateCode : null
                            );
                        }
                        $s->seniorCitizenDiscount = round(max(0.0, $seniorDiscountTotal), 2);
                        } catch (Throwable $e) {
                            // Keep existing seniorCitizenDiscount when lookup fails.
                        }
                    }
                }
    }

    private function applyReconciliationAndFinalize(Request $request, BillMonthDetailsState $s): void
    {
        // Current Bill stays current until the next billing cycle is posted.
                // Due date no longer moves Current → Arrears (penalty still applies separately).
        
                // Final reconciliation for non-explicit-paid-OR flows vs displayed ledger balance:
                // - If breakdown sum > balance: trim buckets (existing behavior).
                // - If breakdown sum < balance: add shortfall to Arrears â€” CY (partial payments / coverage gaps vs running balance).
                // Breakdown total excludes senior discount deduction.
                if (!($s->orNumberInput !== '' && $s->orPayment)) {
                    $currentBalanceCapped = round(max(0, (float) $s->currentBalance), 2);
                    $breakdownTotal = round(
                        max(0.0, (float) $s->currentBill)
                        + max(0.0, (float) $s->arrearsCy)
                        + max(0.0, (float) $s->arrearsPy)
                        + max(0.0, (float) $s->penaltyAmount)
                        + max(0.0, (float) $s->maintenance)
                        + max(0.0, (float) $s->others),
                        2
                    );
        
                    if ($breakdownTotal > $currentBalanceCapped) {
                        $excess = round($breakdownTotal - $currentBalanceCapped, 2);
                        // Prefer reclassification from CY arrears before trimming WMC:
                        // when WMC belongs to current billing, keep it visible and reduce carry/DM bucket first.
                        if ($excess > 0.009 && $s->maintenance > 0.009 && $s->arrearsCy > 0.009) {
                            $reclassFromCy = min(round($excess, 2), round((float) $s->arrearsCy, 2));
                            if ($reclassFromCy > 0.009) {
                                $s->arrearsCy = round(max(0.0, (float) $s->arrearsCy - $reclassFromCy), 2);
                                $excess = round($excess - $reclassFromCy, 2);
                            }
                        }
                        foreach (['maintenance', 'penaltyAmount', 'others', 'arrearsCy', 'arrearsPy', 'currentBill'] as $field) {
                            if ($excess <= 0) {
                                break;
                            }
                            $value = (float) $s->{$field};
                            if ($value <= 0) {
                                continue;
                            }
                            $deduct = min($value, $excess);
                            $s->{$field} = round(max(0.0, $value - $deduct), 2);
                            $excess = round($excess - $deduct, 2);
                        }
                    } elseif ($currentBalanceCapped > 0.009 && $breakdownTotal + 0.009 < $currentBalanceCapped) {
                        $shortfall = round($currentBalanceCapped - $breakdownTotal, 2);
                        if ($shortfall > 0.009) {
                            $s->arrearsCy = round($s->arrearsCy + $shortfall, 2);
                        }
                    }
                    
                    // Normalize split for unpaid/non-OR flow:
                    // - Keep current month's principal as Current Bill (from billing period principal)
                    // - Allocate the remaining balance to Arrears CY
                    // - Preserve penalty/WMC as already computed (including paid/covered logic)
                    if ($s->paymentStatus !== 'paid') {
                        // Anchor Current Bill to the selected bill-month principal (if available),
                        // so breakdown does not drift to a different period's principal.
                        $selectedMonthPrincipal = null;
                        if (!empty($s->schedulesInRange) && $s->schedulesInRange->isNotEmpty()) {
                            $selectedMonthPrincipal = DB::table(mr_col('downloaded_readings'))
                                ->whereIn(mr_col('schedule_id'), $s->schedulesInRange->toArray())
                                ->orderBy(mr_col('id'), 'desc')
                                ->value('current_billing');
                        }
                        $principalForCurrentBill = round(max(0.0, (float) (
                            $selectedMonthPrincipal ?? $s->principalFromBilling ?? $s->currentBill
                        )), 2);
                        $fixedCharges = round(
                            max(0.0, (float) $s->arrearsPy)
                            + max(0.0, (float) $s->penaltyAmount)
                            + max(0.0, (float) $s->maintenance)
                            + max(0.0, (float) $s->others),
                            2
                        );
                        $maxCurrentBillAllowed = round(max(0.0, $currentBalanceCapped - $fixedCharges), 2);
                        $s->currentBill = round(min($principalForCurrentBill, $maxCurrentBillAllowed), 2);
                        $s->arrearsCy = round(max(0.0, $currentBalanceCapped - ($s->currentBill + $fixedCharges)), 2);
                    }
                }
        
                // Hard rule: when current balance is zero, breakdown fields must be zero.
                // Exception: explicit paid OR lookup should keep that OR's saved breakdown.
                $hasExplicitOrPaidBreakdown = ($s->orNumberInput !== '' && $s->orPayment);
                if (round((float) $s->currentBalance, 2) <= 0 && !$hasExplicitOrPaidBreakdown) {
                    $s->currentBill = 0.0;
                    $s->penaltyAmount = 0.0;
                    $s->maintenance = 0.0;
                    $s->others = 0.0;
                    $s->arrears = 0.0;
                    $s->arrearsCy = 0.0;
                    $s->arrearsPy = 0.0;
                    $s->seniorCitizenDiscount = 0.0;
                }
    }

    private function buildSuccessResponse(BillMonthDetailsState $s): JsonResponse
    {
        // Resolve downloaded_reading id for the selected bill month so the frontend can submit payment for that month (avoids "Payment already exists" when paying December after November).
                $downloadedId = null;
                $selectedConsumption = null;
                $firstReading = null;
                if (!empty($s->schedulesInRange) && $s->schedulesInRange->isNotEmpty()) {
                    $firstReading = DownloadedReading::whereIn('schedule_id', $s->schedulesInRange)
                        ->orderByDesc('id')
                        ->first();
                    if ($firstReading) {
                        $downloadedId = $firstReading->id;
                        if (isset($firstReading->consumption) && $firstReading->consumption !== null && $firstReading->consumption !== '') {
                            $selectedConsumption = (float) $firstReading->consumption;
                        }
                    }
                }

                [$overlaySchedule, $overlayDownloaded] = $this->resolveScheduleAndDownloaded($s, $firstReading);
                if ($overlayDownloaded) {
                    $downloadedId = $overlayDownloaded->id;
                    if ($selectedConsumption === null && $overlayDownloaded->consumption !== null && $overlayDownloaded->consumption !== '') {
                        $selectedConsumption = (float) $overlayDownloaded->consumption;
                    }
                }

                $hasExplicitOrPaidBreakdown = ($s->orNumberInput !== '' && $s->orPayment);
                $paidAfter = $overlaySchedule?->created_at
                    ? Carbon::parse($overlaySchedule->created_at)
                    : $s->fromMonthDate->copy()->startOfMonth();

                if ($hasExplicitOrPaidBreakdown) {
                    $overlay = [
                        'current_billing' => round((float) ($s->orPayment->current_billing ?? 0), 2),
                        'current_meter_rental' => round((float) ($s->orPayment->current_mr ?? 0), 2),
                        'prio_years' => round((float) ($s->orPayment->prio_years ?? 0), 2),
                        'current_arrears' => round((float) ($s->orPayment->current_arrears ?? 0), 2),
                        'penalty' => round((float) ($s->orPayment->current_penalty ?? 0), 2),
                        'meter_rental_arrears' => round((float) ($s->orPayment->mr_arrears ?? 0), 2),
                    ];
                } else {
                    $overlay = $this->formatScheduleDownloadedBreakdown(
                        $overlaySchedule,
                        $overlayDownloaded,
                        $s->currentBalance,
                        (int) $s->consumer->id,
                        $paidAfter
                    );
                    $overlay = $this->preferLedgerBreakdownWhenOverlayEmpty($overlay, $s);
                    $overlay = $this->mergeUnpaidPenaltyIntoOverlay($overlay, $s);
                    // Past (schedule/DM) + current posted surcharge — do not leave past penalty in arrears.
                    $overlay['penalty'] = app(LedgerDmComponentsService::class)->unpaidPenaltyForPaymentBreakdown(
                        (int) $s->consumer->id,
                        (float) ($overlay['penalty'] ?? 0)
                    );
                    $overlay = $this->reconcileOverlayToBalance($overlay, $s->currentBalance);
                }

                // New collection with a zero balance shows no arrears.
                // An explicit OR lookup keeps the amounts recorded on that payment.
                if (!$hasExplicitOrPaidBreakdown && round((float) $s->currentBalance, 2) <= 0.009) {
                    $overlay['current_arrears'] = 0.0;
                    $overlay['prio_years'] = 0.0;
                }

                $responsePaymentStatus = $hasExplicitOrPaidBreakdown
                    ? 'paid'
                    : ((round((float) $s->currentBalance, 2) <= 0.009) ? $s->paymentStatus : 'unpaid');

                return response()->json([
                    'success' => true,
                    'data' => array_merge([
                        'bill_month_from' => $s->billMonthFromKey,
                        'bill_month_to' => $s->billMonthToKey,
                        'current_billing' => $overlay['current_billing'],
                        'current_meter_rental' => $overlay['current_meter_rental'],
                        'penalty' => $overlay['penalty'],
                        'maintenance' => $overlay['current_meter_rental'],
                        'others' => round($s->others, 2),
                        'arrears' => $overlay['current_arrears'],
                        'current_arrears' => $overlay['current_arrears'],
                        'prio_years' => $overlay['prio_years'],
                        'meter_rental_arrears' => $overlay['meter_rental_arrears'],
                        'senior_citizen_discount' => round($s->seniorCitizenDiscount, 2),
                        'current_consumption' => $selectedConsumption,
                        'payment_status' => $responsePaymentStatus,
                        'downloaded_id' => $downloadedId,
                    ], $s->dateRangeMode ? [
                        'from_date' => $s->fromMonthDate->format('Y-m-d'),
                        'to_date' => $s->toMonthDate->format('Y-m-d'),
                    ] : []),
                ]);
    }

    /**
     * Payment Breakdown: downloaded_readings (current bill / current MR)
     * and meter_reading_schedules (PY, arrears, penalty, MR arrears).
     * Current Penalty is then expanded to past (schedule/DM) + current posted surcharge.
     *
     * Negative arrears (CM credit) display as 0.00 and reduce Current Billing
     * so the breakdown total matches the ledger balance.
     *
     * Remaining due subtracts consumer_payments from the same column that was paid.
     *
     * @return array{current_billing: float, current_meter_rental: float, prio_years: float, current_arrears: float, penalty: float, meter_rental_arrears: float}
     */
    private function formatScheduleDownloadedBreakdown(
        ?MeterReadingSchedule $schedule,
        ?DownloadedReading $downloaded,
        ?float $currentBalance = null,
        ?int $consumerZoneId = null,
        $paidAfter = null
    ): array {
        $currentBilling = $downloaded && $downloaded->current_billing !== null
            ? (float) $downloaded->current_billing
            : (float) ($schedule?->current_billing ?? 0);

        $currentMeterRental = 0.0;
        if ($downloaded && Schema::hasColumn('downloaded_readings', 'current_meter_rental')) {
            $currentMeterRental = (float) ($downloaded->current_meter_rental ?? 0);
        }

        $prioYears = round((float) ($schedule?->prior_years ?? 0), 2);
        $currentArrears = round((float) ($schedule?->arrears ?? 0), 2);
        $penalty = round((float) ($schedule?->penalty ?? 0), 2);
        $meterRentalArrears = round((float) ($schedule?->meter_rental_arrears ?? 0), 2);
        if ($consumerZoneId && $consumerZoneId > 0) {
            $penalty = round(max(0.0, $penalty - ConsumerPayment::paidPenaltyForConsumer((int) $consumerZoneId, $paidAfter)), 2);
        }

        // Schedule may store a single lumped Arrears total — restore DM PY / Arrears / MR / Penalty.
        if ($consumerZoneId && $consumerZoneId > 0) {
            $looksCollapsed = $prioYears <= 0.009
                && $meterRentalArrears <= 0.009
                && $currentArrears > 0.01;
            $dm = app(LedgerDmComponentsService::class)->computeForConsumers(
                [(int) $consumerZoneId],
                LedgerDmComponentsService::billYearFromDate($schedule?->bill_month)
            );
            $dmRow = $dm[(int) $consumerZoneId] ?? null;
            if ($dmRow && ($looksCollapsed || ($prioYears <= 0.009 && (float) ($dmRow['prio_years'] ?? 0) > 0.009))) {
                $currentArrears = round((float) ($dmRow['current_arrears'] ?? $currentArrears), 2);
                $prioYears = round((float) ($dmRow['prio_years'] ?? $prioYears), 2);
                $meterRentalArrears = round((float) ($dmRow['others'] ?? $meterRentalArrears), 2);
                if ((float) ($dmRow['penalty'] ?? 0) > $penalty) {
                    $penalty = round((float) $dmRow['penalty'], 2);
                }
                // Current bill / Current MR are shown on their own lines — peel them out of carry.
                if ($currentBilling > 0.009) {
                    $peel = min($currentArrears, $currentBilling);
                    $currentArrears = round($currentArrears - $peel, 2);
                }
                if ($currentMeterRental > 0.009) {
                    $peel = min($meterRentalArrears, $currentMeterRental);
                    $meterRentalArrears = round($meterRentalArrears - $peel, 2);
                }
            }
        }

        if ($currentArrears < 0) {
            $currentBilling = round(max(0.0, $currentBilling - abs($currentArrears)), 2);
            $currentArrears = 0.0;
        }

        $paid = ($consumerZoneId && $consumerZoneId > 0)
            ? ConsumerPayment::summedBreakdownForConsumer($consumerZoneId, $paidAfter)
            : [
                'current_billing' => 0.0,
                'current_mr' => 0.0,
                'prio_years' => 0.0,
                'current_arrears' => 0.0,
                'current_penalty' => 0.0,
                'mr_arrears' => 0.0,
            ];
        $hasPaid = round(array_sum($paid), 2) > 0.009;

        $breakdownTotal = round(
            $currentBilling + $currentMeterRental + $prioYears + $currentArrears + $penalty + $meterRentalArrears,
            2
        );
        $balance = $currentBalance !== null ? round($currentBalance, 2) : null;
        if ($balance !== null && $balance <= 0.009) {
            return [
                'current_billing' => 0.0,
                'current_meter_rental' => 0.0,
                'prio_years' => 0.0,
                'current_arrears' => 0.0,
                'penalty' => 0.0,
                'meter_rental_arrears' => 0.0,
            ];
        }
        if (!$hasPaid && $balance !== null && $balance >= 0 && $breakdownTotal > $balance + 0.009) {
            $currentBilling = round(max(0.0, $currentBilling - ($breakdownTotal - $balance)), 2);
        }

        $currentBilling = round(max(0.0, $currentBilling - ($paid['current_billing'] ?? 0)), 2);
        $currentMeterRental = round(max(0.0, $currentMeterRental - ($paid['current_mr'] ?? 0)), 2);
        $prioYears = round(max(0.0, $prioYears - ($paid['prio_years'] ?? 0)), 2);
        $currentArrears = round(max(0.0, $currentArrears - ($paid['current_arrears'] ?? 0)), 2);
        $meterRentalArrears = round(max(0.0, $meterRentalArrears - ($paid['mr_arrears'] ?? 0)), 2);

        return [
            'current_billing' => $currentBilling,
            'current_meter_rental' => $currentMeterRental,
            'prio_years' => $prioYears,
            'current_arrears' => $currentArrears,
            'penalty' => $penalty,
            'meter_rental_arrears' => $meterRentalArrears,
        ];
    }

    /**
     * @return array{0: ?MeterReadingSchedule, 1: ?DownloadedReading}
     */
    private function resolveScheduleAndDownloaded(BillMonthDetailsState $s, ?DownloadedReading $downloaded): array
    {
        $monthStart = $s->fromMonthDate->copy()->startOfMonth();
        $monthEnd = $s->fromMonthDate->copy()->endOfMonth();

        $schedule = null;
        if ($s->schedulesInRange->isNotEmpty()) {
            $schedule = MeterReadingSchedule::query()
                ->whereIn('id', $s->schedulesInRange->all())
                ->orderByDesc('id')
                ->first();
        }

        if (!$schedule) {
            $schedule = MeterReadingSchedule::query()
                ->where('consumer_zone_id', $s->consumer->id)
                ->whereYear('bill_month', $monthStart->year)
                ->whereMonth('bill_month', $monthStart->month)
                ->orderByDesc('id')
                ->first();
        }

        if ($downloaded && $schedule && (int) $downloaded->schedule_id !== (int) $schedule->id) {
            $downloaded = null;
        }

        if (!$downloaded && $schedule) {
            $downloaded = DownloadedReading::query()
                ->where('schedule_id', $schedule->id)
                ->orderByDesc('id')
                ->first();
        }

        if (!$downloaded) {
            $downloadedQuery = DownloadedReading::query()
                ->where('consumer_zone_id', $s->consumer->id)
                ->orderByDesc('id');

            if ($schedule) {
                $downloadedQuery->where(function ($q) use ($schedule, $monthStart) {
                    $q->where('schedule_id', $schedule->id)
                        ->orWhereHas('schedule', function ($sq) use ($monthStart) {
                            $sq->whereYear('bill_month', $monthStart->year)
                                ->whereMonth('bill_month', $monthStart->month);
                        });
                });
            }

            $downloaded = $downloadedQuery->first();
        }

        if (!$downloaded) {
            $downloaded = DownloadedReading::query()
                ->where(function ($q) use ($s) {
                    $q->where('consumer_zone_id', $s->consumer->id)
                        ->orWhereHas('schedule', function ($sq) use ($s) {
                            $sq->where('consumer_zone_id', $s->consumer->id);
                        });
                })
                ->whereNotNull('current_billing')
                ->orderByDesc('id')
                ->first();
        }

        if ($downloaded && !$schedule && $downloaded->schedule_id) {
            $schedule = $this->scheduleById((int) $downloaded->schedule_id);
        }

        return [$schedule, $downloaded];
    }

    private function getLedgerBalanceAsOfDate(int $consumerZoneId, string $asOfDate): float
    {
        $entries = \App\Models\ConsumerLedger::query()->where(mr_col('consumer_zone_id'), $consumerZoneId)
            ->orderBy('date', 'asc')
            ->orderBy(mr_col('id'), 'asc')
            ->get();

        if ($entries->isEmpty()) {
            return 0.0;
        }

        $earliest = $entries->first();
        $firstBalance = (float) ($earliest->balance ?? 0);
        $firstDebit = (float) ($earliest->debit ?? 0);
        $firstCredit = (float) ($earliest->credit ?? 0);
        $previousBalance = $firstBalance - $firstDebit + $firstCredit;

        $balanceAsOf = null;
        foreach ($entries as $row) {
            $debit = (float) ($row->debit ?? 0);
            $credit = (float) ($row->credit ?? 0);
            $newBalance = round($previousBalance + $debit - $credit, 2);
            $rowDate = $row->date ? Carbon::parse($row->date)->format('Y-m-d') : '';
            if ($rowDate !== '' && $rowDate <= $asOfDate) {
                $balanceAsOf = $newBalance;
            }
            $previousBalance = $newBalance;
        }

        return $balanceAsOf !== null ? (float) $balanceAsOf : 0.0;
    }

    /**
     * Keep pre_due (current stays current) until a later billing cycle exists.
     * Due date does not flip the latest unpaid bill into arrears.
     */
    private function resolveBreakdownViewType(int $consumerZoneId, ?string $selectedBillMonthYmd): string
    {
        $currentBillDate = null;
        if (!empty($selectedBillMonthYmd)) {
            try {
                $currentBillDate = Carbon::createFromFormat('Y-m', $selectedBillMonthYmd)->startOfMonth();
            } catch (Throwable $e) {
                $currentBillDate = null;
            }
        }
        if (!$currentBillDate) {
            $latestBilling = \App\Models\ConsumerLedger::query()
                ->where(mr_col('consumer_zone_id'), $consumerZoneId)
                ->whereIn(mr_col('trans'), ['BILLING', 'BILL'])
                ->where(function ($q) {
                    $q->where(mr_col('billamount'), '>', 0)->orWhere(mr_col('debit'), '>', 0);
                })
                ->orderByRaw('COALESCE(date, txtime) DESC')
                ->orderBy(mr_col('id'), 'desc')
                ->first();
            if ($latestBilling && !empty($latestBilling->date)) {
                $currentBillDate = Carbon::parse($latestBilling->date)->startOfMonth();
            }
        }

        return $this->hasNextCycleBilling($consumerZoneId, $currentBillDate) ? 'post_due' : 'pre_due';
    }

    /**
     * When the selected month has no schedule/downloaded amounts (e.g. September
     * before next billing, or SC accounts with only a DM carry-forward), keep the
     * ledger-computed breakdown instead of returning 0.00 on every field.
     *
     * @param array{current_billing: float, current_meter_rental: float, prio_years: float, current_arrears: float, penalty: float, meter_rental_arrears: float} $overlay
     * @return array{current_billing: float, current_meter_rental: float, prio_years: float, current_arrears: float, penalty: float, meter_rental_arrears: float}
     */
    private function preferLedgerBreakdownWhenOverlayEmpty(array $overlay, BillMonthDetailsState $s): array
    {
        $overlayTotal = round(
            max(0.0, (float) ($overlay['current_billing'] ?? 0))
            + max(0.0, (float) ($overlay['current_meter_rental'] ?? 0))
            + max(0.0, (float) ($overlay['prio_years'] ?? 0))
            + max(0.0, (float) ($overlay['current_arrears'] ?? 0))
            + max(0.0, (float) ($overlay['penalty'] ?? 0))
            + max(0.0, (float) ($overlay['meter_rental_arrears'] ?? 0)),
            2
        );

        $wmc = round(max(0.0, (float) $s->maintenance), 2);
        $hasCurrentBilling = round(max(0.0, (float) $s->currentBill), 2) > 0.009;
        $ledger = [
            'current_billing' => round(max(0.0, (float) $s->currentBill), 2),
            // Current MR only when this cycle has a current bill. DM/carry-forward WMC → MR Arrears.
            'current_meter_rental' => $hasCurrentBilling ? $wmc : 0.0,
            'prio_years' => round(max(0.0, (float) $s->arrearsPy), 2),
            'current_arrears' => round(max(0.0, (float) $s->arrearsCy), 2),
            'penalty' => round(max(0.0, (float) $s->penaltyAmount), 2),
            'meter_rental_arrears' => round(
                max(0.0, (float) ($overlay['meter_rental_arrears'] ?? 0)) + ($hasCurrentBilling ? 0.0 : $wmc),
                2
            ),
        ];
        $ledgerTotal = round(
            $ledger['current_billing']
            + $ledger['current_meter_rental']
            + $ledger['prio_years']
            + $ledger['current_arrears']
            + $ledger['penalty']
            + $ledger['meter_rental_arrears'],
            2
        );

        if ($overlayTotal > 0.009) {
            return $this->mergeUnpaidPenaltyIntoOverlay($overlay, $s);
        }

        if ($ledgerTotal > 0.009) {
            return $ledger;
        }

        $balance = round(max(0.0, (float) $s->currentBalance), 2);
        if ($balance > 0.009) {
            $ledger['current_arrears'] = $balance;
        }

        return $ledger;
    }

    /**
     * Force breakdown buckets to equal the displayed ledger balance.
     *
     * @param array{current_billing: float, current_meter_rental: float, prio_years: float, current_arrears: float, penalty: float, meter_rental_arrears: float} $overlay
     * @return array{current_billing: float, current_meter_rental: float, prio_years: float, current_arrears: float, penalty: float, meter_rental_arrears: float}
     */
    private function reconcileOverlayToBalance(array $overlay, $balance): array
    {
        $keys = ['current_billing', 'current_meter_rental', 'prio_years', 'current_arrears', 'penalty', 'meter_rental_arrears'];
        foreach ($keys as $key) {
            $overlay[$key] = round(max(0.0, (float) ($overlay[$key] ?? 0)), 2);
        }
        $balance = round(max(0.0, (float) $balance), 2);
        $sum = round(array_sum(array_map(static fn ($key) => $overlay[$key], $keys)), 2);

        if ($balance <= 0.009) {
            foreach ($keys as $key) {
                $overlay[$key] = 0.0;
            }

            return $overlay;
        }

        if ($sum > $balance + 0.009) {
            $excess = round($sum - $balance, 2);
            foreach (['current_billing', 'current_arrears', 'prio_years', 'meter_rental_arrears', 'current_meter_rental', 'penalty'] as $key) {
                if ($excess <= 0.009) {
                    break;
                }
                $deduct = min($overlay[$key], $excess);
                $overlay[$key] = round($overlay[$key] - $deduct, 2);
                $excess = round($excess - $deduct, 2);
            }
        } elseif ($sum + 0.009 < $balance) {
            $overlay['current_arrears'] = round($overlay['current_arrears'] + ($balance - $sum), 2);
        }

        return $overlay;
    }

    /**
     * Schedule overlay often stores penalty as 0 even after surcharge is posted
     * to penalties / consumer_ledgers. Keep those unpaid amounts in Current Penalty.
     *
     * @param array{current_billing: float, current_meter_rental: float, prio_years: float, current_arrears: float, penalty: float, meter_rental_arrears: float} $overlay
     * @return array{current_billing: float, current_meter_rental: float, prio_years: float, current_arrears: float, penalty: float, meter_rental_arrears: float}
     */
    private function mergeUnpaidPenaltyIntoOverlay(array $overlay, BillMonthDetailsState $s): array
    {
        $overlayPenalty = round(max(0.0, (float) ($overlay['penalty'] ?? 0)), 2);
        $ledgerPenalty = round(max(0.0, (float) $s->penaltyAmount), 2);
        if ($overlayPenalty > 0.009) {
            $overlay['penalty'] = max($overlayPenalty, $ledgerPenalty);
            return $overlay;
        }
        if ($ledgerPenalty > 0.009) {
            $overlay['penalty'] = $ledgerPenalty;
            return $overlay;
        }

        try {
            $fromTable = (float) Penalty::query()
                ->where(mr_col('consumer_zone_id'), $s->consumer->id)
                ->where(function ($q) {
                    $q->whereNull(mr_col('paid_at'))->orWhere(mr_col('paid_at'), '');
                })
                ->sum('penalty_amount');
            if ($fromTable > 0.009) {
                $overlay['penalty'] = round($fromTable, 2);
            }
        } catch (Throwable $e) {
            // Keep overlay penalty when the penalties table cannot be read.
        }

        return $overlay;
    }

    /**
     * True when a BILLING/BILL row exists in a later month than $currentBillDate.
     */
    private function hasNextCycleBilling(int $consumerZoneId, ?Carbon $currentBillDate): bool
    {
        if (!$currentBillDate) {
            return false;
        }

        $nextMonthStart = $currentBillDate->copy()->startOfMonth()->addMonth()->format('Y-m-d');

        return \App\Models\ConsumerLedger::query()
            ->where(mr_col('consumer_zone_id'), $consumerZoneId)
            ->whereIn(mr_col('trans'), ['BILLING', 'BILL'])
            ->where(function ($q) {
                $q->where(mr_col('billamount'), '>', 0)->orWhere(mr_col('debit'), '>', 0);
            })
            ->whereRaw('DATE(COALESCE(date, txtime)) >= ?', [$nextMonthStart])
            ->exists();
    }

    private function preloadSchedulesFromLedgers($ledgers): void
    {
        $ids = [];
        foreach ($ledgers as $ledger) {
            $id = (int) ($ledger->schedule_id ?? 0);
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if ($ids === []) {
            return;
        }

        $rows = MeterReadingSchedule::query()->whereIn('id', array_values($ids))->get();
        foreach ($rows as $row) {
            $this->scheduleById[(int) $row->id] = $row;
        }
        foreach ($ids as $id) {
            if (!array_key_exists($id, $this->scheduleById)) {
                $this->scheduleById[$id] = null;
            }
        }
    }

    private function scheduleById(int $id): ?MeterReadingSchedule
    {
        if ($id <= 0) {
            return null;
        }
        if (!array_key_exists($id, $this->scheduleById)) {
            $this->scheduleById[$id] = MeterReadingSchedule::find($id);
        }

        return $this->scheduleById[$id];
    }
}
