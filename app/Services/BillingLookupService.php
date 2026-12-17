<?php

namespace App\Services;

use App\Data\BillingReadingRecord;
use App\Data\BillingLookupState;
use App\Http\Controllers\ConsumerLedgerController;
use App\Models\ConsumerLedger;
use App\Models\ConsumerPayment;
use App\Models\ConsumerZone;
use App\Models\DownloadedReading;
use App\Models\LROLedger;
use App\Models\MeterReadingSchedule;
use App\Support\SundryLedgerRemarks;
use App\Models\Penalty;
use App\Models\User;
use Carbon\Carbon;
use Exception;
use Illuminate\Database\Eloquent\Builder;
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

class BillingLookupService
{
    public function lookup(Request $request): JsonResponse
    {
        $accountNumber = null;
        $accountName = null;

        try {
            return $this->performLookup($request);
        } catch (Throwable $e) {
            $accountNumber = $request->input('account_number') ? strtoupper(trim((string) $request->input('account_number'))) : null;
            $accountName = $request->input('account_name') ? strtoupper(trim((string) $request->input('account_name'))) : null;

            Log::error('lookupBillingRecord error', [
                'message' => $e->getMessage(),
                'account' => $accountNumber ?: $accountName,
                'trace' => $e->getTraceAsString(),
            ]);

            $userMessage = 'Unable to fetch billing record.';
            if (config('app.debug')) {
                $userMessage .= ' ' . $e->getMessage();
            } else {
                $userMessage .= ' Please verify the account number and bill month, or try again later.';
            }

            return response()->json([
                'success' => false,
                'message' => $userMessage,
            ], 200);
        }
    }

    private function performLookup(Request $request): JsonResponse
    {
        $parsed = $this->parseLookupRequest($request);
        if ($parsed instanceof JsonResponse) {
            return $parsed;
        }

        $state = $parsed;

        if ($state->orNumberInput !== '') {
            $orResponse = $this->lookupReadingByOrNumber($state);
            if ($orResponse instanceof JsonResponse) {
                return $orResponse;
            }
        }

        if ($state->reading === null) {
            $accountResponse = $this->lookupReadingByAccount($state);
            if ($accountResponse instanceof JsonResponse) {
                return $accountResponse;
            }
        }

        if (!$state->reading) {
            return response()->json([
                'success' => false,
                'message' => 'Billing record could not be loaded for this account. Please try again or select a bill month.',
            ], 200);
        }

        return $this->buildLookupJsonResponse($state);
    }

    /**
     * @return JsonResponse|BillingLookupState
     */
    private function parseLookupRequest(Request $request): JsonResponse|BillingLookupState
    {
        $request->validate([
            'account_number' => ['nullable', 'string'],
            'account_name' => ['nullable', 'string'],
            'bill_month' => ['nullable', 'string'],
            'or_number' => ['nullable', 'string'],
        ]);

        $accountNumber = $request->input('account_number') ? strtoupper(trim($request->input('account_number'))) : null;
        $accountName = $request->input('account_name') ? strtoupper(trim($request->input('account_name'))) : null;
        $billMonthInput = trim((string) $request->input('bill_month', ''));
        $orNumberInput = trim((string) $request->input('or_number', ''));

        // Require either account_number, account_name, or or_number
        if (!$accountNumber && !$accountName && $orNumberInput === '') {
            return response()->json([
                'success' => false,
                'message' => 'Either account number, account name, or OR number is required.',
            ], 422);
        }
        
        $normalizedAccount = $accountNumber ? str_replace('-', '', $accountNumber) : null;

        // Resolve bill month if provided - handle multiple formats
        $billMonth = $billMonthInput !== '' ? $this->resolveBillMonth($billMonthInput) : null;

        if ($billMonthInput !== '' && !$billMonth) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid bill month format. Use MM-YYYY, MM/YYYY, or DD/MM/YYYY.',
            ], 422);
        }

        $billMonthDate = $billMonth?->copy()->startOfMonth();
        return new BillingLookupState(
            accountNumber: $accountNumber,
            accountName: $accountName,
            normalizedAccount: $normalizedAccount,
            billMonthDate: $billMonthDate,
            orNumberInput: $orNumberInput,
        );
    }

    private function lookupReadingByOrNumber(BillingLookupState $state): ?JsonResponse
    {
        // Lookup by OR # from consumer_payments table
            $payment = ConsumerPayment::query()->where(mr_col('or_number'), $state->orNumberInput)->first();
            if (!$payment) {
                return response()->json([
                    'success' => false,
                    'message' => 'OR number not found.',
                ], 404);
            }
            $state->orLookupPayment = $payment;
            if ($payment->reading_id) {
                $dr = DB::table(mr_col('downloaded_readings'))->where(mr_col('id'), $payment->reading_id)->first();
                if (!$dr) {
                    // Linked reading missing: fall back to consumer_payment + consumer so the form can still load and be updated
                    $consumer = $this->resolvePaymentConsumer($payment);
                    if (!$consumer) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Payment record found but linked reading and consumer not found. Cannot load form.',
                    ], 404);
                }
                $state->accountNumber = $consumer->account_no ? strtoupper(trim($consumer->account_no)) : null;
                    $state->normalizedAccount = $state->accountNumber ? str_replace('-', '', $state->accountNumber) : null;
                    $billMonthDateObj = $state->billMonthDate ? $state->billMonthDate->format('Y-m-d') : null;
                    $state->reading = BillingReadingRecord::make([
                        'downloaded_id' => null,
                        'schedule_id' => null,
                        'reader_id' => null,
                        'account_number' => $consumer->account_no,
                        'account_name' => $consumer->account_name,
                        'zone' => $consumer->zone_code ?? null,
                        'previous_reading' => 0,
                        'current_reading' => null,
                        'consumption' => 0,
                        'downloaded_current_billing' => (float) ($payment->current_billing ?? 0),
                        'reading_date' => null,
                        'status' => 'Prepared',
                        'reader_notes' => null,
                        'completed_at' => null,
                        'payment_method' => $payment->payment_method ?? null,
                        'payment_amount' => $payment->payment_amount ?? null,
                        'amount_tendered' => $payment->amount_tendered ?? null,
                        'change_amount' => $payment->change_amount ?? null,
                        'official_receipt_number' => $payment->or_number,
                        'payment_remarks' => $payment->remarks ?? null,
                        'paid_at' => $payment->paid_at ?? null,
                        'schedule_account_name' => $consumer->account_name,
                        'address' => $consumer->address ?? '',
                        'category' => $consumer->category_code ?? '',
                        'meter_number' => $consumer->meter_number ?? null,
                        'bill_month' => $billMonthDateObj,
                        'bill_date' => null,
                        'due_date' => null,
                        'disconnection_date' => null,
                        'previous_reading_date' => null,
                        'schedule_current_billing' => (float) ($payment->current_billing ?? 0),
                        'arrears' => null,
                        'total_amount' => null,
                        'schedule_status' => null,
                        'sedr_number' => null,
                        'downloaded_created_at' => null,
                        'downloaded_updated_at' => null,
                        'payment_reference' => null,
                    ]);
                } else {
                    $drQuery = DB::table(mr_col('downloaded_readings as dr'));
                    $this->applyDownloadedReadingConsumerJoin($drQuery, 'dr');
                    $drRow = $drQuery
                        ->where(mr_col('dr.id'), $payment->reading_id)
                        ->select(
                            'dr.id as downloaded_id',
                            'dr.schedule_id',
                            'dr.reader_id',
                            'cz.account_no as account_number',
                            'cz.account_name',
                            'cz.zone_code as zone',
                            'cz.address',
                            'cz.category_code as category',
                            'cz.meter_number',
                            'dr.previous_reading',
                            'dr.current_reading',
                            'dr.consumption',
                            'dr.current_billing as downloaded_current_billing',
                            'dr.reading_date',
                            'dr.status',
                            'dr.reader_notes',
                            'dr.created_at as downloaded_created_at',
                            'dr.updated_at as downloaded_updated_at',
                            'mrs.sedr_number',
                            'mrs.bill_month',
                            'mrs.bill_date',
                            'mrs.due_date',
                            'mrs.disconnection_date',
                            'mrs.previous_reading_date',
                            'mrs.current_billing as schedule_current_billing',
                            'mrs.arrears',
                            'mrs.total_amount',
                            'mrs.status as schedule_status'
                        )
                        ->first();

                    $consumerForDr = null;
                    if ($drRow && !empty($dr->consumer_zone_id)) {
                        $consumerForDr = ConsumerZone::find($dr->consumer_zone_id);
                    } elseif ($drRow && $drRow->schedule_id) {
                        $czId = DB::table(mr_col('meter_reading_schedules'))->where(mr_col('id'), $drRow->schedule_id)->value(mr_col('consumer_zone_id'));
                        if ($czId) {
                            $consumerForDr = ConsumerZone::find($czId);
                        }
                    }

                    $state->reading = BillingReadingRecord::make([
                        'downloaded_id' => $drRow->downloaded_id ?? $dr->id,
                        'schedule_id' => $drRow->schedule_id ?? $dr->schedule_id,
                        'reader_id' => $drRow->reader_id ?? $dr->reader_id ?? null,
                        'account_number' => $drRow->account_number ?? $consumerForDr?->account_no,
                        'account_name' => $drRow->account_name ?? $consumerForDr?->account_name,
                        'zone' => $drRow->zone ?? $consumerForDr?->zone_code,
                        'previous_reading' => $drRow->previous_reading ?? $dr->previous_reading ?? 0,
                        'current_reading' => $drRow->current_reading ?? $dr->current_reading ?? null,
                        'consumption' => $drRow->consumption ?? $dr->consumption ?? 0,
                        'downloaded_current_billing' => $drRow->downloaded_current_billing ?? $dr->current_billing ?? ($drRow->schedule_current_billing ?? 0),
                        'reading_date' => $drRow->reading_date ?? $dr->reading_date ?? null,
                        'status' => $drRow->status ?? $dr->status ?? 'Prepared',
                        'reader_notes' => $drRow->reader_notes ?? $dr->reader_notes ?? null,
                        'completed_at' => $this->downloadedReadingsHasCompletedAt() ? ($dr->completed_at ?? null) : null,
                        'payment_method' => $payment->payment_method ?? null,
                        'payment_amount' => $payment->payment_amount ?? null,
                        'amount_tendered' => $payment->amount_tendered ?? null,
                        'change_amount' => $payment->change_amount ?? null,
                        'official_receipt_number' => $payment->or_number,
                        'payment_remarks' => $payment->remarks ?? null,
                        'paid_at' => $payment->paid_at ?? null,
                        'downloaded_created_at' => $drRow->downloaded_created_at ?? $dr->created_at ?? null,
                        'downloaded_updated_at' => $drRow->downloaded_updated_at ?? $dr->updated_at ?? null,
                        'sedr_number' => $drRow->sedr_number ?? null,
                        'schedule_account_name' => $drRow->account_name ?? $consumerForDr?->account_name,
                        'address' => $drRow->address ?? $consumerForDr?->address,
                        'category' => $drRow->category ?? $consumerForDr?->category_code,
                        'meter_number' => $drRow->meter_number ?? $consumerForDr?->meter_number,
                        'bill_month' => $drRow->bill_month ?? null,
                        'bill_date' => $drRow->bill_date ?? null,
                        'due_date' => $drRow->due_date ?? null,
                        'disconnection_date' => $drRow->disconnection_date ?? null,
                        'previous_reading_date' => $drRow->previous_reading_date ?? null,
                        'schedule_current_billing' => $drRow->schedule_current_billing ?? null,
                        'arrears' => $drRow->arrears ?? null,
                        'total_amount' => $drRow->total_amount ?? null,
                        'schedule_status' => $drRow->schedule_status ?? null,
                    ]);
                    $state->accountNumber = $state->reading->account_number ? strtoupper(trim($state->reading->account_number)) : null;
                    $state->normalizedAccount = $state->accountNumber ? str_replace('-', '', $state->accountNumber) : null;
                }
            } else {
                $consumer = $this->resolvePaymentConsumer($payment);
                if (!$consumer) {
                    // Support "Others" payments where consumer_id is null and only account_name is stored.
                    $paidAt = $payment->paid_at ? Carbon::parse($payment->paid_at) : null;
                    $billMonthDateObj = $state->billMonthDate
                        ? $state->billMonthDate->format('Y-m-d')
                        : ($paidAt ? $paidAt->copy()->startOfMonth()->format('Y-m-d') : null);

                    $state->accountNumber = null;
                    $state->normalizedAccount = null;
                    $state->reading = BillingReadingRecord::make([
                        'downloaded_id' => null,
                        'schedule_id' => null,
                        'reader_id' => null,
                        'account_number' => null,
                        'account_name' => $payment->account_name ?? '',
                        'zone' => null,
                        'previous_reading' => 0,
                        'current_reading' => null,
                        'consumption' => 0,
                        'downloaded_current_billing' => (float) ($payment->current_billing ?? 0),
                        'reading_date' => null,
                        'status' => 'Prepared',
                        'reader_notes' => null,
                        'completed_at' => null,
                        'payment_method' => $payment->payment_method ?? null,
                        'payment_amount' => $payment->payment_amount ?? null,
                        'amount_tendered' => $payment->amount_tendered ?? null,
                        'change_amount' => $payment->change_amount ?? null,
                        'official_receipt_number' => $payment->or_number,
                        'payment_remarks' => $payment->remarks ?? null,
                        'paid_at' => $payment->paid_at ?? null,
                        'schedule_account_name' => $payment->account_name ?? '',
                        'address' => '',
                        'category' => '',
                        'meter_number' => null,
                        'bill_month' => $billMonthDateObj,
                        'bill_date' => null,
                        'due_date' => null,
                        'disconnection_date' => null,
                        'previous_reading_date' => null,
                        'schedule_current_billing' => (float) ($payment->current_billing ?? 0),
                        'arrears' => null,
                        'total_amount' => null,
                        'schedule_status' => null,
                        'sedr_number' => null,
                        'downloaded_created_at' => null,
                        'downloaded_updated_at' => null,
                        'payment_reference' => null,
                    ]);
                } else {
                    $state->accountNumber = $consumer->account_no ? strtoupper(trim($consumer->account_no)) : null;
                    $state->normalizedAccount = $state->accountNumber ? str_replace('-', '', $state->accountNumber) : null;
                    $billMonthDateObj = $state->billMonthDate ? $state->billMonthDate->format('Y-m-d') : null;
                    $state->reading = BillingReadingRecord::make([
                        'downloaded_id' => null,
                        'schedule_id' => null,
                        'reader_id' => null,
                        'account_number' => $consumer->account_no,
                        'account_name' => $consumer->account_name,
                        'zone' => $consumer->zone_code ?? null,
                        'previous_reading' => 0,
                        'current_reading' => null,
                        'consumption' => 0,
                    'downloaded_current_billing' => 0.0,
                    'reading_date' => null,
                    'status' => 'Prepared',
                    'reader_notes' => null,
                    'completed_at' => null,
                    'payment_method' => $payment->payment_method ?? null,
                    'payment_amount' => $payment->payment_amount ?? null,
                    'amount_tendered' => $payment->amount_tendered ?? null,
                    'change_amount' => $payment->change_amount ?? null,
                    'official_receipt_number' => $payment->or_number,
                    'payment_remarks' => $payment->remarks ?? null,
                    'paid_at' => $payment->paid_at ?? null,
                    'schedule_account_name' => $consumer->account_name,
                    'address' => $consumer->address ?? '',
                    'category' => $consumer->category_code ?? '',
                    'meter_number' => $consumer->meter_number ?? null,
                    'bill_month' => $billMonthDateObj,
                    'bill_date' => null,
                    'due_date' => null,
                    'disconnection_date' => null,
                    'previous_reading_date' => null,
                    'schedule_current_billing' => 0.0,
                    'arrears' => null,
                    'total_amount' => null,
                    'schedule_status' => null,
                    'sedr_number' => null,
                    'downloaded_created_at' => null,
                    'downloaded_updated_at' => null,
                    'payment_reference' => null,
                ]);
                    
                }
            }
            $state->lookupSuccessMessage = 'Billing record loaded by OR number.';
        return null;
    }

    private function lookupReadingByAccount(BillingLookupState $state): ?JsonResponse
    {
        if ($state->reading !== null) {
            return null;
        }

        // Query downloaded_readings table with LEFT JOIN to handle cases where schedule might not exist
        $readingQuery = DB::table(mr_col('downloaded_readings as dr'))
            ->leftJoin(mr_col('consumer_payments as cp'), mr_col('cp.reading_id'), '=', mr_col('dr.id'))
            ->leftJoin(mr_col('meter_reading_schedules as mrs'), mr_col('dr.schedule_id'), '=', mr_col('mrs.id'))
            ->leftJoin(mr_col('consumer_zone as cz'), function ($join) {
                $join->on(mr_col('cz.id'), '=', mr_col('dr.consumer_zone_id'))
                    ->orOn('cz.id', '=', 'mrs.consumer_zone_id');
            })
            ->select(array_merge($this->downloadedReadingBaseSelectColumns(), [
                'mrs.sedr_number',
                'cz.account_name as schedule_account_name',
                'cz.address',
                'cz.category_code as category',
                'cz.meter_number',
                'mrs.bill_month',
                'mrs.bill_date',
                'mrs.due_date',
                'mrs.disconnection_date',
                'mrs.previous_reading_date',
                'mrs.current_billing as schedule_current_billing',
                'mrs.arrears',
                'mrs.total_amount',
                'mrs.status as schedule_status',
            ]))
            ->where(function ($query) use ($state) {
                if ($state->accountNumber) {
                    $query->where(mr_col('cz.account_no'), $state->accountNumber)
                          ->orWhereRaw("REPLACE(cz.account_no, '-', '') = ?", [$state->normalizedAccount])
                          ->orWhereRaw("UPPER(TRIM(cz.account_no)) = ?", [strtoupper(trim($state->accountNumber))]);
                }
                if ($state->accountName) {
                    $query->orWhereRaw("UPPER(TRIM(cz.account_name)) LIKE ?", ['%' . $state->accountName . '%']);
                }
            });

        // Filter by bill month if provided - check both schedule bill_month and reading_date
        if ($state->billMonthDate) {
            $readingQuery->where(function ($query) use ($state) {
                $query->whereDate(mr_col('mrs.bill_month'), $state->billMonthDate->format('Y-m-d'))
                      ->orWhere(function ($q) use ($state) {
                          // Also match by reading_date if bill_month doesn't match
                          $q->whereNull(mr_col('mrs.bill_month'))
                            ->whereYear('dr.reading_date', $state->billMonthDate->year)
                            ->whereMonth('dr.reading_date', $state->billMonthDate->month);
                      });
            });
        }

        // Order by most recent reading first
        $state->reading = ($__row = $this->applyDownloadedReadingRecencyOrder($readingQuery)->first()) ? BillingReadingRecord::fromStdClass($__row) : null;

        // If no result with schedule join, try querying downloaded_readings directly
        if (!$state->reading) {
            $directQuery = DB::table(mr_col('downloaded_readings as dr'))
                ->leftJoin(mr_col('consumer_payments as cp'), mr_col('cp.reading_id'), '=', mr_col('dr.id'))
                ->leftJoin(mr_col('meter_reading_schedules as mrs'), mr_col('dr.schedule_id'), '=', mr_col('mrs.id'))
                ->leftJoin(mr_col('consumer_zone as cz'), function ($join) {
                    $join->on(mr_col('cz.id'), '=', mr_col('dr.consumer_zone_id'))
                        ->orOn('cz.id', '=', 'mrs.consumer_zone_id');
                })
                ->select($this->downloadedReadingBaseSelectColumns())
                ->where(function ($query) use ($state) {
                    if ($state->accountNumber) {
                        $query->where(mr_col('cz.account_no'), $state->accountNumber)
                              ->orWhereRaw("REPLACE(cz.account_no, '-', '') = ?", [$state->normalizedAccount])
                              ->orWhereRaw("UPPER(TRIM(cz.account_no)) = ?", [strtoupper(trim($state->accountNumber))]);
                    }
                    if ($state->accountName) {
                        $query->orWhereRaw("UPPER(TRIM(cz.account_name)) LIKE ?", ['%' . $state->accountName . '%']);
                    }
                });

            // Filter by reading_date if bill month provided
            if ($state->billMonthDate) {
                $directQuery->where(function ($query) use ($state) {
                    $query->whereYear('dr.reading_date', $state->billMonthDate->year)
                          ->whereMonth('dr.reading_date', $state->billMonthDate->month);
                });
            }

            $state->reading = ($__row = $this->applyDownloadedReadingRecencyOrder($directQuery)->first()) ? BillingReadingRecord::fromStdClass($__row) : null;

            // If still no result, try to get schedule data separately
            if ($state->reading && $state->reading->schedule_id) {
                $schedule = DB::table(mr_col('meter_reading_schedules'))
                    ->where(mr_col('id'), $state->reading->schedule_id)
                    ->first();
                
                if ($schedule) {
                    $consumer = null;
                    if (!empty($schedule->consumer_zone_id)) {
                        $consumer = ConsumerZone::find($schedule->consumer_zone_id);
                    }
                    $readingArray = (array) $state->reading;
                    $readingArray['sedr_number'] = $schedule->sedr_number ?? null;
                    $readingArray['schedule_account_name'] = $consumer?->account_name;
                    $readingArray['address'] = $consumer?->address;
                    $readingArray['category'] = $consumer?->category_code;
                    $readingArray['meter_number'] = $consumer?->meter_number;
                    $readingArray['bill_month'] = $schedule->bill_month ?? null;
                    $readingArray['bill_date'] = $schedule->bill_date ?? null;
                    $readingArray['due_date'] = $schedule->due_date ?? null;
                    $readingArray['disconnection_date'] = $schedule->disconnection_date ?? null;
                    $readingArray['previous_reading_date'] = $schedule->previous_reading_date ?? null;
                    // Keep downloaded_current_billing if exists, otherwise use schedule's current_bill
                    $readingArray['schedule_current_billing'] = $schedule->current_billing ?? null;
                    $readingArray['arrears'] = $schedule->arrears ?? null;
                    $readingArray['total_amount'] = $schedule->total_amount ?? null;
                    $readingArray['schedule_status'] = $schedule->status ?? null;
                    $state->reading = BillingReadingRecord::make($readingArray);
                }
            }
        }

        if (!$state->reading) {
            $searchTerm = $state->accountNumber ?: $state->accountName;
            $searchType = $state->accountNumber ? 'account number' : 'account name';

            // Check if account exists in consumer_zone table
            $consumerExists = false;
            if ($state->accountNumber) {
                $state->normalizedAccount = str_replace('-', '', $state->accountNumber);
                $consumerExists = ConsumerZone::query()->where(function ($query) use ($state) {
                    $query->where(mr_col('account_no'), $state->accountNumber)
                          ->orWhereRaw("REPLACE(account_no, '-', '') = ?", [$state->normalizedAccount])
                          ->orWhereRaw("UPPER(TRIM(account_no)) = ?", [strtoupper(trim($state->accountNumber))]);
                })->exists();
            } elseif ($state->accountName) {
                $consumerExists = ConsumerZone::whereRaw("UPPER(TRIM(account_name)) LIKE ?", ['%' . $state->accountName . '%'])->exists();
            }

            // Check if schedule exists for this account (any month)
            $scheduleExists = false;
            if ($state->accountNumber) {
                $state->normalizedAccount = str_replace('-', '', $state->accountNumber);
                $scheduleExists = DB::table(mr_col('meter_reading_schedules as mrs'))
                    ->join(mr_col('consumer_zone as cz'), mr_col('mrs.consumer_zone_id'), '=', mr_col('cz.id'))
                    ->where(function ($query) use ($state) {
                        $query->where(mr_col('cz.account_no'), $state->accountNumber)
                              ->orWhereRaw("REPLACE(cz.account_no, '-', '') = ?", [$state->normalizedAccount])
                              ->orWhereRaw("UPPER(TRIM(cz.account_no)) = ?", [strtoupper(trim($state->accountNumber))]);
                    })
                    ->exists();
            } elseif ($state->accountName) {
                $scheduleExists = DB::table(mr_col('meter_reading_schedules as mrs'))
                    ->join(mr_col('consumer_zone as cz'), mr_col('mrs.consumer_zone_id'), '=', mr_col('cz.id'))
                    ->whereRaw("UPPER(TRIM(cz.account_name)) LIKE ?", ['%' . $state->accountName . '%'])
                    ->exists();
            }

            if (!$consumerExists) {
                return response()->json([
                    'success' => false,
                    'message' => 'Account ' . $searchType . ' "' . $searchTerm . '" not found in the system. Please verify the account number.',
                ], 404);
            }
            if (!$scheduleExists) {
                // Allow form to load so user can record payment; breakdown/arrears (e.g. Arrears â€” Previous Year) will come from ledger via bill-month-details.
                $consumer = null;
                if ($state->accountNumber) {
                    $state->normalizedAccount = str_replace('-', '', $state->accountNumber);
                    $consumer = ConsumerZone::query()->where(function ($q) use ($state) {
                        $q->where(mr_col('account_no'), $state->accountNumber)
                          ->orWhereRaw("REPLACE(account_no, '-', '') = ?", [$state->normalizedAccount])
                          ->orWhereRaw("UPPER(TRIM(account_no)) = ?", [strtoupper(trim($state->accountNumber))]);
                    })->first();
                } elseif ($state->accountName) {
                    $consumer = ConsumerZone::whereRaw("UPPER(TRIM(account_name)) LIKE ?", ['%' . $state->accountName . '%'])->first();
                }
                if ($consumer) {
                    $state->reading = BillingReadingRecord::make([
                        'downloaded_id' => null,
                        'schedule_id' => null,
                        'reader_id' => null,
                        'account_number' => $consumer->account_no,
                        'account_name' => $consumer->account_name,
                        'zone' => $consumer->zone_code,
                        'previous_reading' => 0,
                        'current_reading' => null,
                        'consumption' => 0,
                        'downloaded_current_billing' => 0.0,
                        'reading_date' => null,
                        'status' => 'Prepared',
                        'reader_notes' => null,
                        'completed_at' => null,
                        'payment_method' => null,
                        'payment_amount' => null,
                        'amount_tendered' => null,
                        'change_amount' => null,
                        'official_receipt_number' => null,
                        'payment_remarks' => null,
                        'paid_at' => null,
                        'schedule_account_name' => $consumer->account_name,
                        'address' => $consumer->address ?? '',
                        'category' => $consumer->category_code ?? '',
                        'meter_number' => $consumer->meter_number ?? '',
                        'bill_month' => $state->billMonthDate ? $state->billMonthDate->format('Y-m-d') : null,
                        'bill_date' => null,
                        'due_date' => null,
                        'disconnection_date' => null,
                        'previous_reading_date' => null,
                        'schedule_current_billing' => 0.0,
                        'arrears' => null,
                        'total_amount' => null,
                        'schedule_status' => null,
                        'sedr_number' => null,
                        'downloaded_created_at' => null,
                        'downloaded_updated_at' => null,
                        'payment_reference' => null,
                    ]);
                    $state->lookupSuccessMessage = 'Account "' . $searchTerm . '" exists but has no billing schedule. The account may need to be added to a billing cycle first. Unpaid amounts from previous years can be entered in Arrears â€” Previous Year.';
                }
            } else {
            // No completed meter reading yet â€“ use schedule for this bill month so payment form can open (breakdown from ledger)
            if ($state->billMonthDate && ($state->accountNumber || $state->accountName)) {
                $scheduleQuery = DB::table(mr_col('meter_reading_schedules as mrs'))
                    ->leftJoin(mr_col('consumer_zone as cz'), mr_col('mrs.consumer_zone_id'), '=', mr_col('cz.id'))
                    ->whereDate(mr_col('mrs.bill_month'), $state->billMonthDate->format('Y-m-d'));
                if ($state->accountNumber) {
                    $state->normalizedAccount = str_replace('-', '', $state->accountNumber);
                    $scheduleQuery->where(function ($q) use ($state) {
                        $q->where(mr_col('cz.account_no'), $state->accountNumber)
                          ->orWhereRaw("REPLACE(cz.account_no, '-', '') = ?", [$state->normalizedAccount])
                          ->orWhereRaw("UPPER(TRIM(cz.account_no)) = ?", [strtoupper(trim($state->accountNumber))]);
                    });
                } else {
                    $scheduleQuery->whereRaw("UPPER(TRIM(cz.account_name)) LIKE ?", ['%' . $state->accountName . '%']);
                }
                $scheduleRow = $scheduleQuery->select('mrs.*', 'cz.account_no', 'cz.account_name', 'cz.zone_code', 'cz.address', 'cz.category_code', 'cz.meter_number')->first();
                if ($scheduleRow) {
                    $scheduleId = $scheduleRow->id;
                    $dr = DownloadedReading::query()->where(mr_col('schedule_id'), $scheduleId)->first();
                    if (!$dr) {
                        $dr = DownloadedReading::create([
                            'consumer_zone_id' => $scheduleRow->consumer_zone_id,
                            'schedule_id' => $scheduleId,
                            'previous_reading' => $scheduleRow->previous_reading ?? 0,
                            'current_reading' => $scheduleRow->current_reading ?? null,
                            'consumption' => $scheduleRow->consumption ?? 0,
                            'current_billing' => $scheduleRow->current_billing ?? 0,
                            'current_meter_rental' => ($scheduleRow->current_billing ?? 0) > 0
                                ? \App\Services\WaterBillingService::METER_RENTAL
                                : 0,
                            'reading_date' => $scheduleRow->bill_date ?? $state->billMonthDate->format('Y-m-d'),
                            'status' => 'Prepared',
                        ]);
                    }
                    $base = (array) $dr->toArray();
                    $state->reading = BillingReadingRecord::make(array_merge($base, [
                        'downloaded_id' => $dr->id,
                        'downloaded_current_billing' => $dr->current_billing ?? $scheduleRow->current_billing ?? null,
                        'schedule_id' => $dr->schedule_id,
                        'account_number' => $scheduleRow->account_no ?? $state->accountNumber,
                        'account_name' => $scheduleRow->account_name ?? '',
                        'zone' => $scheduleRow->zone_code ?? '',
                        'bill_month' => $scheduleRow->bill_month ?? null,
                        'bill_date' => $scheduleRow->bill_date ?? null,
                        'due_date' => $scheduleRow->due_date ?? null,
                        'disconnection_date' => $scheduleRow->disconnection_date ?? null,
                        'previous_reading_date' => $scheduleRow->previous_reading_date ?? null,
                        'schedule_current_billing' => $scheduleRow->current_billing ?? null,
                        'arrears' => $scheduleRow->arrears ?? null,
                        'total_amount' => $scheduleRow->total_amount ?? null,
                        'schedule_status' => $scheduleRow->status ?? null,
                        'sedr_number' => $scheduleRow->sedr_number ?? null,
                        'schedule_account_name' => $scheduleRow->account_name ?? null,
                        'address' => $scheduleRow->address ?? null,
                        'category' => $scheduleRow->category_code ?? null,
                        'meter_number' => $scheduleRow->meter_number ?? null,
                    ]));
                    $paymentRow = DB::table(mr_col('consumer_payments'))->where(mr_col('reading_id'), $dr->id)->first();
                    if ($paymentRow) {
                        $state->reading->payment_method = $paymentRow->payment_method ?? null;
                        $state->reading->payment_amount = $paymentRow->payment_amount ?? null;
                        $state->reading->amount_tendered = $paymentRow->amount_tendered ?? null;
                        $state->reading->change_amount = $paymentRow->change_amount ?? null;
                        $state->reading->official_receipt_number = $paymentRow->or_number ?? null;
                        $state->reading->payment_remarks = $paymentRow->remarks ?? null;
                        $state->reading->paid_at = $paymentRow->paid_at ?? null;
                    }
                }
            }

            if (!$state->reading) {
                // Still no downloaded/schedule reading for this bill month, but account + schedules exist.
                // Build a minimal virtual "reading" from the consumer record so payment can still proceed
                // and the breakdown will come purely from the ledger (paid_at-only logic).
                // Use same normalized matching as consumerExists so we find consumer when account_no format differs (e.g. 011-12-250 vs 11-12-250).
                $consumer = null;
                if ($state->accountNumber) {
                    $state->normalizedAccount = str_replace('-', '', $state->accountNumber);
                    $consumer = ConsumerZone::query()->where(function ($q) use ($state) {
                        $q->where(mr_col('account_no'), $state->accountNumber)
                          ->orWhereRaw("REPLACE(account_no, '-', '') = ?", [$state->normalizedAccount])
                          ->orWhereRaw("UPPER(TRIM(account_no)) = ?", [strtoupper(trim($state->accountNumber))]);
                    })->first();
                } elseif ($state->accountName) {
                    $consumer = ConsumerZone::whereRaw("UPPER(TRIM(account_name)) LIKE ?", ['%' . $state->accountName . '%'])->first();
                }
                if ($consumer) {
                    $state->reading = BillingReadingRecord::make([
                        'downloaded_id' => null,
                        'schedule_id' => null,
                        'reader_id' => null,
                        'account_number' => $consumer->account_no,
                        'account_name' => $consumer->account_name,
                        'zone' => $consumer->zone_code,
                        'previous_reading' => 0,
                        'current_reading' => null,
                        'consumption' => 0,
                        'downloaded_current_billing' => 0.0,
                        'reading_date' => null,
                        'status' => 'Prepared',
                        'reader_notes' => null,
                        'completed_at' => null,
                        'payment_method' => null,
                        'payment_amount' => null,
                        'amount_tendered' => null,
                        'change_amount' => null,
                        'official_receipt_number' => null,
                        'payment_remarks' => null,
                        'paid_at' => null,
                        'schedule_account_name' => $consumer->account_name,
                        'address' => $consumer->address ?? '',
                        'category' => $consumer->category_code ?? '',
                        'meter_number' => $consumer->meter_number ?? '',
                        'bill_month' => $state->billMonthDate ? $state->billMonthDate->format('Y-m-d') : null,
                        'bill_date' => null,
                        'due_date' => null,
                        'disconnection_date' => null,
                        'previous_reading_date' => null,
                        'schedule_current_billing' => 0.0,
                        'arrears' => null,
                        'total_amount' => null,
                        'schedule_status' => null,
                        'sedr_number' => null,
                        'downloaded_created_at' => null,
                        'downloaded_updated_at' => null,
                        'payment_reference' => null,
                    ]);
                }
            }
        }
        }

        return null;
    }

    private function buildLookupJsonResponse(BillingLookupState $state): JsonResponse
    {
        $consumer = $this->resolveConsumerForLookup($state);

        $accountData = $this->buildLookupAccountData($state, $consumer);
        $billingData = $this->buildLookupBillingData($state, $consumer);
        $paymentData = $this->buildLookupPaymentData($state, $consumer, $billingData);
        $downloadedReadingData = $this->buildLookupDownloadedReadingData($state);

        $accountNumberForBalance = $accountData['number'] ?? $state->accountNumber;
        $consumerForBalance = $consumer ?? $this->resolveConsumerByAccountNumber($accountNumberForBalance);
        $accountData['current_balance'] = round(
            $this->resolveLookupCurrentBalance($accountNumberForBalance, $consumerForBalance),
            2
        );

        // New collection with a zero balance shows no arrears.
        // An OR # search keeps the amounts recorded on that payment.
        $isOrLookup = $state->orNumberInput !== '' && $state->orLookupPayment;
        if (!$isOrLookup && $accountData['current_balance'] <= 0.009) {
            $billingData['current_arrears'] = 0.0;
            $billingData['arrears'] = 0.0;
            $billingData['prio_years'] = 0.0;
        }

        return response()->json([
            'success' => true,
            'message' => $state->lookupSuccessMessage ?? 'Downloaded reading record loaded successfully from downloaded_readings table.',
            'data' => [
                'account' => $accountData,
                'billing' => $billingData,
                'payment' => $paymentData,
                'downloaded_reading' => $downloadedReadingData,
                'sundries' => $this->fetchLookupSundries($consumerForBalance),
                'lro_entries_by_or' => $this->fetchLroEntriesByOr($state, $consumerForBalance),
            ],
        ]);
    }

    private function resolveConsumerByAccountNumber(?string $accountNumber): ?ConsumerZone
    {
        $acc = strtoupper(trim((string) $accountNumber));
        if ($acc === '') {
            return null;
        }

        $norm = str_replace('-', '', $acc);

        return ConsumerZone::query()->where(function ($q) use ($acc, $norm) {
            $q->where(mr_col('account_no'), $acc)
                ->orWhereRaw("REPLACE(account_no, '-', '') = ?", [$norm])
                ->orWhereRaw("UPPER(TRIM(account_no)) = ?", [$acc]);
        })->first();
    }

    private function resolveConsumerForLookup(BillingLookupState $state): ?ConsumerZone
    {
        $consumer = $this->resolveConsumerByAccountNumber($state->reading->account_number ?? null);
        if (!$consumer && !empty($state->reading->schedule_id)) {
            $czId = DB::table(mr_col('meter_reading_schedules'))->where(mr_col('id'), $state->reading->schedule_id)->value(mr_col('consumer_zone_id'));
            if ($czId) {
                $consumer = ConsumerZone::find($czId);
            }
        }

        return $consumer;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildLookupAccountData(BillingLookupState $state, ?ConsumerZone $consumer): array
    {
        $reader = null;
        if ($state->reading->reader_id) {
            $reader = User::find($state->reading->reader_id);
        }

        $consumerForAddress = $consumer ?? $this->resolveConsumerByAccountNumber(
            $state->reading->account_number ?? $state->accountNumber
        );

        return [
            'number' => $state->reading->account_number ?? $state->accountNumber,
            'name' => $state->reading->account_name ?? $state->reading->schedule_account_name ?? '',
            'zone' => $state->reading->zone ?? '',
            'category' => $state->reading->category ?? '',
            'consumer_category' => $consumerForAddress?->category_code,
            'address' => $consumerForAddress?->address ?? ($state->reading->address ?? ''),
            'bill_disc_percent' => $consumerForAddress?->bill_disc_percent,
            'osca_id_no' => $consumerForAddress?->osca_id_no,
            'bill_disc_updated_at' => !empty($consumerForAddress?->bill_disc_updated_at)
                ? Carbon::parse((string) $consumerForAddress->bill_disc_updated_at)->format('Y-m-d')
                : null,
            'meter_number' => $state->reading->meter_number ?? null,
            'reader_id' => $state->reading->reader_id,
            'reader_name' => $reader ? $this->formatName($reader) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildLookupBillingData(BillingLookupState $state, ?ConsumerZone $consumer): array
    {
        $billMonthFromSchedule = $state->reading->bill_month ? Carbon::parse((string) $state->reading->bill_month) : null;
        $state->billMonthDate = $state->billMonthDate ?? ($billMonthFromSchedule ? $billMonthFromSchedule->copy()->startOfMonth() : null);

        $consumption = $state->reading->consumption ?? 0;
        $downloadedCurrentBill = isset($state->reading->downloaded_current_billing) && $state->reading->downloaded_current_billing !== null
            ? (float) $state->reading->downloaded_current_billing
            : null;
        $scheduleCurrentBill = isset($state->reading->schedule_current_billing) && $state->reading->schedule_current_billing !== null
            ? (float) $state->reading->schedule_current_billing
            : null;

        $storedCurrentBill = $downloadedCurrentBill ?? $scheduleCurrentBill ?? 0.0;
        $category = $state->reading->category ?? '';

        $schedule = !empty($state->reading->schedule_id)
            ? MeterReadingSchedule::find($state->reading->schedule_id)
            : null;
        $downloaded = !empty($state->reading->downloaded_id)
            ? DownloadedReading::find($state->reading->downloaded_id)
            : null;

        $currentBill = $downloaded && $downloaded->current_billing !== null
            ? (float) $downloaded->current_billing
            : (float) ($schedule?->current_billing ?? $storedCurrentBill);
        if ($currentBill <= 0 && $consumption > 0) {
            $currentBill = $this->calculateWaterBill($consumption, $category);
        }

        $currentMeterRental = 0.0;
        if ($downloaded && Schema::hasColumn('downloaded_readings', 'current_meter_rental')) {
            $currentMeterRental = (float) ($downloaded->current_meter_rental ?? 0);
        }

        $currentArrears = round((float) ($schedule?->arrears ?? 0), 2);
        $prioYears = round((float) ($schedule?->prior_years ?? 0), 2);
        $penalty = round((float) ($schedule?->penalty ?? 0), 2);
        if ($consumer) {
            $penalty = round(max(0.0, $penalty - ConsumerPayment::paidPenaltyForConsumer((int) $consumer->id)), 2);
        }
        if ($penalty <= 0.009) {
            $penalty = $this->resolveLookupPenalty($state, $consumer);
        }
        $meterRentalArrears = round((float) ($schedule?->meter_rental_arrears ?? 0), 2);

        // Schedule may have been collapsed into a single Arrears total — restore DM breakdown.
        if ($consumer) {
            $looksCollapsed = $prioYears <= 0.009
                && $meterRentalArrears <= 0.009
                && $currentArrears > 0.01;
            $dm = app(LedgerDmComponentsService::class)->computeForConsumers(
                [(int) $consumer->id],
                LedgerDmComponentsService::billYearFromDate($schedule?->bill_month ?? $state->billMonthDate)
            );
            $dmRow = $dm[(int) $consumer->id] ?? null;
            if ($dmRow && ($looksCollapsed || ($prioYears <= 0.009 && (float) ($dmRow['prio_years'] ?? 0) > 0.009))) {
                $currentArrears = round((float) ($dmRow['current_arrears'] ?? $currentArrears), 2);
                $prioYears = round((float) ($dmRow['prio_years'] ?? $prioYears), 2);
                $meterRentalArrears = round((float) ($dmRow['others'] ?? $meterRentalArrears), 2);
                if ((float) ($dmRow['penalty'] ?? 0) > $penalty) {
                    $penalty = round((float) $dmRow['penalty'], 2);
                }
                // Current bill / Current MR are shown separately — peel them out of DM carry.
                if ($currentBill > 0.009) {
                    $peel = min($currentArrears, $currentBill);
                    $currentArrears = round($currentArrears - $peel, 2);
                }
                if ($currentMeterRental > 0.009) {
                    $peel = min($meterRentalArrears, $currentMeterRental);
                    $meterRentalArrears = round($meterRentalArrears - $peel, 2);
                }
            }
        }

        if ($currentArrears < 0) {
            $currentBill = round(max(0.0, $currentBill - abs($currentArrears)), 2);
            $currentArrears = 0.0;
        }

        $skipPaidSubtract = ($state->orNumberInput !== '' && $state->orLookupPayment);
        $paid = (!$skipPaidSubtract && $consumer)
            ? ConsumerPayment::summedBreakdownForConsumer(
                (int) $consumer->id,
                $schedule?->created_at ? Carbon::parse($schedule->created_at) : ($state->billMonthDate?->copy()->startOfMonth())
            )
            : [
                'current_billing' => 0.0,
                'current_mr' => 0.0,
                'prio_years' => 0.0,
                'current_arrears' => 0.0,
                'current_penalty' => 0.0,
                'mr_arrears' => 0.0,
            ];
        $hasPaid = round(array_sum($paid), 2) > 0.009;

        $ledgerBalance = $consumer ? round((float) $consumer->getLedgerBalance(), 2) : null;
        if ($ledgerBalance !== null && $ledgerBalance <= 0.009 && !$skipPaidSubtract) {
            $currentBill = 0.0;
            $currentMeterRental = 0.0;
            $prioYears = 0.0;
            $currentArrears = 0.0;
            $penalty = 0.0;
            $meterRentalArrears = 0.0;
        } else {
            $breakdownTotal = round($currentBill + $currentMeterRental + $prioYears + $currentArrears + $penalty + $meterRentalArrears, 2);
            if (!$hasPaid && $ledgerBalance !== null && $ledgerBalance >= 0 && $breakdownTotal > $ledgerBalance + 0.009) {
                $currentBill = round(max(0.0, $currentBill - ($breakdownTotal - $ledgerBalance)), 2);
            }

            $currentBill = round(max(0.0, $currentBill - ($paid['current_billing'] ?? 0)), 2);
            $currentMeterRental = round(max(0.0, $currentMeterRental - ($paid['current_mr'] ?? 0)), 2);
            $prioYears = round(max(0.0, $prioYears - ($paid['prio_years'] ?? 0)), 2);
            $currentArrears = round(max(0.0, $currentArrears - ($paid['current_arrears'] ?? 0)), 2);
            $meterRentalArrears = round(max(0.0, $meterRentalArrears - ($paid['mr_arrears'] ?? 0)), 2);
            if ($consumer) {
                // Past (schedule/DM) + current posted surcharge — do not leave past penalty in arrears.
                $penalty = app(LedgerDmComponentsService::class)->unpaidPenaltyForPaymentBreakdown(
                    (int) $consumer->id,
                    $penalty
                );
            }
            if ($ledgerBalance !== null && !$skipPaidSubtract) {
                [$currentBill, $currentMeterRental, $prioYears, $currentArrears, $penalty, $meterRentalArrears] =
                    $this->reconcileLookupBreakdownToBalance(
                        $currentBill,
                        $currentMeterRental,
                        $prioYears,
                        $currentArrears,
                        $penalty,
                        $meterRentalArrears,
                        $ledgerBalance
                    );
            }
        }

        if ($skipPaidSubtract) {
            $currentBill = round((float) ($state->orLookupPayment->current_billing ?? 0), 2);
            $currentMeterRental = round((float) ($state->orLookupPayment->current_mr ?? 0), 2);
            $prioYears = round((float) ($state->orLookupPayment->prio_years ?? 0), 2);
            $currentArrears = round((float) ($state->orLookupPayment->current_arrears ?? 0), 2);
            $penalty = round((float) ($state->orLookupPayment->current_penalty ?? 0), 2);
            $meterRentalArrears = round((float) ($state->orLookupPayment->mr_arrears ?? 0), 2);
        }

        return [
            'bill_month' => $state->billMonthDate?->format('Y-m'),
            'bill_month_input' => $state->billMonthDate?->format('m-Y'),
            'bill_month_display' => $state->billMonthDate?->format('F Y'),
            'bill_date' => $state->reading->bill_date ? Carbon::parse($state->reading->bill_date)->format('Y-m-d') : null,
            'due_date' => $state->reading->due_date ? Carbon::parse($state->reading->due_date)->format('Y-m-d') : null,
            'disconnection_date' => $state->reading->disconnection_date ? Carbon::parse($state->reading->disconnection_date)->format('Y-m-d') : null,
            'previous_reading' => $state->reading->previous_reading ?? 0,
            'previous_reading_date' => $state->reading->previous_reading_date ? Carbon::parse($state->reading->previous_reading_date)->format('Y-m-d') : null,
            'current_reading' => $state->reading->current_reading ?? null,
            'reading_date' => $state->reading->reading_date ? Carbon::parse($state->reading->reading_date)->format('Y-m-d') : null,
            'consumption' => $consumption,
            'current_billing' => round($currentBill, 2),
            'current_meter_rental' => round($currentMeterRental, 2),
            'meter_maintenance_charge' => round($currentMeterRental, 2),
            'penalty' => $penalty,
            'current_arrears' => $currentArrears,
            'prio_years' => $prioYears,
            'meter_rental_arrears' => $meterRentalArrears,
            'arrears' => $currentArrears,
            'total_amount' => $state->reading->total_amount !== null ? (float) $state->reading->total_amount : 0.0,
            'sedr_number' => $state->reading->sedr_number ?? null,
        ];
    }

    /**
     * @return array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}
     */
    private function reconcileLookupBreakdownToBalance(
        float $currentBill,
        float $currentMeterRental,
        float $prioYears,
        float $currentArrears,
        float $penalty,
        float $meterRentalArrears,
        float $balance
    ): array {
        $buckets = [
            'current_billing' => round(max(0.0, $currentBill), 2),
            'current_meter_rental' => round(max(0.0, $currentMeterRental), 2),
            'prio_years' => round(max(0.0, $prioYears), 2),
            'current_arrears' => round(max(0.0, $currentArrears), 2),
            'penalty' => round(max(0.0, $penalty), 2),
            'meter_rental_arrears' => round(max(0.0, $meterRentalArrears), 2),
        ];
        $balance = round(max(0.0, $balance), 2);
        $sum = round(array_sum($buckets), 2);

        if ($balance <= 0.009) {
            return [0.0, 0.0, 0.0, 0.0, 0.0, 0.0];
        }

        if ($sum > $balance + 0.009) {
            $excess = round($sum - $balance, 2);
            foreach (['current_billing', 'current_arrears', 'prio_years', 'meter_rental_arrears', 'current_meter_rental', 'penalty'] as $key) {
                if ($excess <= 0.009) {
                    break;
                }
                $deduct = min($buckets[$key], $excess);
                $buckets[$key] = round($buckets[$key] - $deduct, 2);
                $excess = round($excess - $deduct, 2);
            }
        } elseif ($sum + 0.009 < $balance) {
            $buckets['current_arrears'] = round($buckets['current_arrears'] + ($balance - $sum), 2);
        }

        return [
            $buckets['current_billing'],
            $buckets['current_meter_rental'],
            $buckets['prio_years'],
            $buckets['current_arrears'],
            $buckets['penalty'],
            $buckets['meter_rental_arrears'],
        ];
    }

    private function resolveLookupPenalty(BillingLookupState $state, ?ConsumerZone $consumer): float
    {
        $penalty = 0.0;

        $penaltiesHasDownloadedReadingId = Schema::hasColumn('penalties', 'downloaded_reading_id');
        if ($consumer && (!empty($state->reading->schedule_id) || ($penaltiesHasDownloadedReadingId && !empty($state->reading->downloaded_id)))) {
            $penaltyQuery = Penalty::query()->where(mr_col('consumer_zone_id'), $consumer->id)
                ->where(function ($q) use ($state, $penaltiesHasDownloadedReadingId) {
                    if (!empty($state->reading->schedule_id)) {
                        $q->where(mr_col('schedule_id'), $state->reading->schedule_id);
                    }
                    if ($penaltiesHasDownloadedReadingId && !empty($state->reading->downloaded_id)) {
                        if (!empty($state->reading->schedule_id)) {
                            $q->orWhere(mr_col('downloaded_reading_id'), $state->reading->downloaded_id);
                        } else {
                            $q->where(mr_col('downloaded_reading_id'), $state->reading->downloaded_id);
                        }
                    }
                });
            foreach ($penaltyQuery->get() as $rec) {
                if (!empty($rec->paid_at)) {
                    continue;
                }
                if ($rec->penalty_amount !== null) {
                    $penalty += (float) $rec->penalty_amount;
                }
            }
            $penalty = round($penalty, 2);
        }

        $billMonthForPenalty = $state->billMonthDate ?? ($state->reading->bill_month ? Carbon::parse($state->reading->bill_month)->startOfMonth() : null);
        if (!$billMonthForPenalty || !$consumer) {
            return $penalty;
        }

        $monthStart = $billMonthForPenalty->copy()->startOfMonth();
        $monthEnd = $billMonthForPenalty->copy()->endOfMonth();
        $ledgerPenaltyQuery = ConsumerLedger::query()->where(mr_col('consumer_zone_id'), $consumer->id)
            ->where(mr_col('trans'), 'PENALTY')
            ->whereBetween(mr_col('date'), [$monthStart->format('Y-m-d'), $monthEnd->format('Y-m-d')]);
        if (!empty($state->reading->schedule_id) || !empty($state->reading->downloaded_id)) {
            $ledgerPenaltyQuery->where(function ($q) use ($state) {
                if (!empty($state->reading->schedule_id)) {
                    $q->where(mr_col('schedule_id'), $state->reading->schedule_id);
                }
                if (!empty($state->reading->downloaded_id)) {
                    if (!empty($state->reading->schedule_id)) {
                        $q->orWhere(mr_col('downloaded_reading_id'), $state->reading->downloaded_id);
                    } else {
                        $q->where(mr_col('downloaded_reading_id'), $state->reading->downloaded_id);
                    }
                }
            });
        }

        $ledgerPenaltySum = $ledgerPenaltyQuery->get()->sum(function ($row) {
            $p = (float) ($row->penalty ?? 0);
            $d = (float) ($row->debit ?? 0);

            return $p > 0 ? $p : $d;
        });
        if ($ledgerPenaltySum > 0) {
            return round($ledgerPenaltySum, 2);
        }

        $ledgerPenaltySum = ConsumerLedger::query()->where(mr_col('consumer_zone_id'), $consumer->id)
            ->where(mr_col('trans'), 'PENALTY')
            ->whereBetween(mr_col('date'), [$monthStart->format('Y-m-d'), $monthEnd->format('Y-m-d')])
            ->get()
            ->sum(function ($row) {
                $p = (float) ($row->penalty ?? 0);
                $d = (float) ($row->debit ?? 0);

                return $p > 0 ? $p : $d;
            });
        if ($ledgerPenaltySum > 0) {
            return round($ledgerPenaltySum, 2);
        }

        return $penalty;
    }

    /**
     * @return array{current_billing: float|null, meter_maintenance_charge: float|null}
     */
    private function applyLedgerBillingOverrides(BillingLookupState $state, ?ConsumerZone $consumer): array
    {
        $billMonthForLedger = $state->billMonthDate ?? ($state->reading->bill_month ? Carbon::parse($state->reading->bill_month)->startOfMonth() : null);
        if (!$consumer || !$billMonthForLedger) {
            return ['current_billing' => null, 'meter_maintenance_charge' => null];
        }

        $monthStart = $billMonthForLedger->copy()->startOfMonth();
        $monthEnd = $billMonthForLedger->copy()->endOfMonth();
        $billingEntry = ConsumerLedger::query()->where(mr_col('consumer_zone_id'), $consumer->id)
            ->whereIn(mr_col('trans'), ['BILLING', 'BILL'])
            ->whereBetween(mr_col('date'), [$monthStart->format('Y-m-d'), $monthEnd->format('Y-m-d')])
            ->when(!empty($state->reading->schedule_id), function ($q) use ($state) {
                $q->where(mr_col('schedule_id'), $state->reading->schedule_id);
            })
            ->orderBy('date', 'desc')
            ->first();

        if (!$billingEntry) {
            return ['current_billing' => null, 'meter_maintenance_charge' => null];
        }

        $currentBill = null;
        $meterMaintenanceCharge = null;
        $ledgerBillAmount = (float) ($billingEntry->billamount ?? 0);
        $ledgerOthers = (float) ($billingEntry->others ?? 0);
        if ($ledgerBillAmount > 0) {
            $currentBill = round($ledgerBillAmount, 2);
        }
        if ($ledgerOthers >= 0) {
            $meterMaintenanceCharge = round($ledgerOthers, 2);
        }

        return [
            'current_billing' => $currentBill,
            'meter_maintenance_charge' => $meterMaintenanceCharge,
        ];
    }

    /**
     * @param  array<string, mixed>  $billingData
     * @return array<string, mixed>
     */
    private function buildLookupPaymentData(BillingLookupState $state, ?ConsumerZone $consumer, array $billingData): array
    {
        $paymentAmount = $state->reading->payment_amount !== null
            ? (float) $state->reading->payment_amount
            : ($state->reading->total_amount !== null ? (float) $state->reading->total_amount : ($billingData['current_billing'] + $billingData['arrears']));

        $paymentRow = ConsumerPayment::query()->where(mr_col('reading_id'), $state->reading->downloaded_id ?? null)
            ->whereNotNull(mr_col('paid_at'))
            ->orderBy(mr_col('paid_at'), 'desc')
            ->first();

        $ledgerPaymentRow = null;
        if (!$paymentRow || !$paymentRow->paid_at) {
            $ledgerPaymentRow = ConsumerLedger::query()->where(mr_col('downloaded_reading_id'), $state->reading->downloaded_id ?? 0)
                ->where(mr_col('trans'), 'PAYMENT')
                ->whereNotNull(mr_col('paid_at'))
                ->orderBy(mr_col('paid_at'), 'desc')
                ->first();
            if (!$ledgerPaymentRow && $consumer && !empty($state->reading->schedule_id)) {
                $ledgerPaymentRow = ConsumerLedger::query()->where(mr_col('consumer_zone_id'), $consumer->id)
                    ->where(mr_col('schedule_id'), $state->reading->schedule_id)
                    ->where(mr_col('trans'), 'PAYMENT')
                    ->whereNotNull(mr_col('paid_at'))
                    ->where(function ($q) {
                        $q->whereNull(mr_col('reference'))
                            ->orWhere(function ($q2) {
                                $q2->whereRaw("reference NOT LIKE '%-SC'")
                                    ->whereRaw("reference NOT LIKE '%-tx'");
                            });
                    })
                    ->orderBy(mr_col('paid_at'), 'desc')
                    ->first();
                if (!$ledgerPaymentRow) {
                    $ledgerPaymentRow = ConsumerLedger::query()->where(mr_col('consumer_zone_id'), $consumer->id)
                        ->where(mr_col('schedule_id'), $state->reading->schedule_id)
                        ->where(mr_col('trans'), 'PAYMENT')
                        ->whereNotNull(mr_col('paid_at'))
                        ->orderBy(mr_col('paid_at'), 'desc')
                        ->first();
                }
            }
        }

        $isPaid = ($paymentRow && $paymentRow->paid_at) || ($ledgerPaymentRow && $ledgerPaymentRow->paid_at);
        $paidAtSource = $paymentRow && $paymentRow->paid_at
            ? $paymentRow->paid_at
            : ($ledgerPaymentRow && $ledgerPaymentRow->paid_at ? $ledgerPaymentRow->paid_at : null);

        if ($isPaid && $paidAtSource) {
            $paymentData = [
                'amount' => $paymentRow ? round((float) ($paymentRow->payment_amount ?? 0), 2) : (isset($ledgerPaymentRow) ? round((float) ($ledgerPaymentRow->credit ?? 0), 2) : round($paymentAmount, 2)),
                'tendered' => $paymentRow ? (float) ($paymentRow->amount_tendered ?? 0) : 0.0,
                'change' => $paymentRow ? (float) ($paymentRow->change_amount ?? 0) : 0.0,
                'method' => $paymentRow->payment_method ?? $state->reading->payment_method ?? null,
                'remarks' => $paymentRow->remarks ?? $state->reading->payment_remarks ?? $state->reading->reader_notes ?? null,
                'reference' => $paymentRow->or_number ?? (isset($ledgerPaymentRow) ? $ledgerPaymentRow->reference : null) ?? $state->reading->payment_reference ?? null,
                'status' => 'paid',
                'paid_at' => Carbon::parse($paidAtSource)->format('Y-m-d H:i:s'),
            ];
            if ($paymentRow) {
                $paymentData['current_billing'] = round((float) ($paymentRow->current_billing ?? 0), 2);
                $paymentData['current_penalty'] = round((float) ($paymentRow->current_penalty ?? 0), 2);
                $paymentData['mr_arrears'] = round((float) ($paymentRow->mr_arrears ?? 0), 2);
                $paymentData['current_arrears'] = round((float) ($paymentRow->current_arrears ?? 0), 2);
                $paymentData['prio_years'] = round((float) ($paymentRow->prio_years ?? 0), 2);
                $paymentData['advances'] = round((float) ($paymentRow->advances ?? 0), 2);
                $paymentData['senior_citizen_discount'] = round((float) ($paymentRow->senior_citizen_discount ?? 0), 2);
                $paymentData['tax_discount'] = $this->resolveTaxDiscountAmount($paymentRow);
                $paymentData['current_mr'] = round((float) ($paymentRow->current_mr ?? 0), 2);
            }
        } else {
            $paymentData = [
                'amount' => round($paymentAmount, 2),
                'tendered' => $state->reading->amount_tendered !== null ? (float) $state->reading->amount_tendered : 0.0,
                'change' => $state->reading->change_amount !== null ? (float) $state->reading->change_amount : 0.0,
                'method' => $state->reading->payment_method ?? null,
                'remarks' => $state->reading->payment_remarks ?? $state->reading->reader_notes ?? null,
                'reference' => $state->reading->payment_reference ?? null,
                'status' => 'unpaid',
                'paid_at' => null,
            ];
        }

        if ($state->orNumberInput !== '' && $state->orLookupPayment) {
            $paymentData['status'] = 'paid';
            $paymentData['reference'] = $state->orLookupPayment->or_number ?? $state->orNumberInput;
            $paymentData['amount'] = round((float) ($state->orLookupPayment->payment_amount ?? $paymentData['amount'] ?? 0), 2);
            $paymentData['tendered'] = (float) ($state->orLookupPayment->amount_tendered ?? $paymentData['tendered'] ?? 0);
            $paymentData['change'] = (float) ($state->orLookupPayment->change_amount ?? $paymentData['change'] ?? 0);
            $paymentData['method'] = $state->orLookupPayment->payment_method ?? ($paymentData['method'] ?? null);
            $paymentData['remarks'] = $state->orLookupPayment->remarks ?? ($paymentData['remarks'] ?? null);
            $paymentData['paid_at'] = $state->orLookupPayment->paid_at
                ? Carbon::parse($state->orLookupPayment->paid_at)->format('Y-m-d H:i:s')
                : ($paymentData['paid_at'] ?? null);

            $paymentData['current_billing'] = round((float) ($state->orLookupPayment->current_billing ?? 0), 2);
            $paymentData['current_penalty'] = round((float) ($state->orLookupPayment->current_penalty ?? 0), 2);
            $paymentData['mr_arrears'] = round((float) ($state->orLookupPayment->mr_arrears ?? 0), 2);
            $paymentData['current_arrears'] = round((float) ($state->orLookupPayment->current_arrears ?? 0), 2);
            $paymentData['prio_years'] = round((float) ($state->orLookupPayment->prio_years ?? 0), 2);
            $paymentData['advances'] = round((float) ($state->orLookupPayment->advances ?? 0), 2);
            $paymentData['senior_citizen_discount'] = round((float) ($state->orLookupPayment->senior_citizen_discount ?? 0), 2);
            $paymentData['tax_discount'] = $this->resolveTaxDiscountAmount($state->orLookupPayment);
            $this->ensureTaxLedgerRow($state->orLookupPayment, (float) $paymentData['tax_discount']);
            $paymentData['current_mr'] = round((float) ($state->orLookupPayment->current_mr ?? 0), 2);
        }

        return $paymentData;
    }

    private function resolveTaxDiscountAmount(object $paymentRow): float
    {
        $remarks = (string) ($paymentRow->remarks ?? '');
        if (preg_match('/Tax 2%(?: of Current Billing)?:\s*([0-9,]+(?:\.\d+)?)/i', $remarks, $match)) {
            return round((float) str_replace(',', '', $match[1]), 2);
        }

        $orNumber = preg_replace('/-(?:SC|tx)$/i', '', trim((string) ($paymentRow->or_number ?? '')));
        if ($orNumber === '') {
            return 0.0;
        }

        $taxCredit = ConsumerLedger::query()
            ->where(mr_col('trans'), 'PAYMENT')
            ->where(mr_col('reference'), $orNumber . '-tx')
            ->value(mr_col('credit'));

        return round((float) ($taxCredit ?? 0), 2);
    }

    private function ensureTaxLedgerRow(object $paymentRow, float $taxDiscount): void
    {
        if ($taxDiscount <= 0) {
            return;
        }

        $orNumber = preg_replace('/-(?:SC|tx)$/i', '', trim((string) ($paymentRow->or_number ?? '')));
        $consumerId = (int) ($paymentRow->consumer_zone_id ?? 0);
        if ($orNumber === '' || $consumerId <= 0) {
            return;
        }

        $taxReference = $orNumber . '-tx';
        $existing = ConsumerLedger::query()
            ->where(mr_col('consumer_zone_id'), $consumerId)
            ->where(mr_col('trans'), 'PAYMENT')
            ->where(mr_col('reference'), $taxReference)
            ->exists();
        if ($existing) {
            return;
        }

        $mainRow = ConsumerLedger::query()
            ->where(mr_col('consumer_zone_id'), $consumerId)
            ->where(mr_col('trans'), 'PAYMENT')
            ->where(mr_col('reference'), $orNumber)
            ->orderBy(mr_col('id'), 'desc')
            ->first();

        $paidAt = !empty($paymentRow->paid_at) ? Carbon::parse($paymentRow->paid_at) : now();
        $balanceAfterTax = $mainRow
            ? round((float) ($mainRow->balance ?? 0) - $taxDiscount, 2)
            : 0.0;

        ConsumerLedger::create([
            'consumer_zone_id' => $consumerId,
            'consumer_payment_id' => $paymentRow->id ?? null,
            'downloaded_reading_id' => $paymentRow->reading_id ?? null,
            'trans' => 'PAYMENT',
            'date' => $paidAt->format('Y-m-d'),
            'due_date' => null,
            'reference' => $taxReference,
            'reading' => 0,
            'volume' => 0,
            'billamount' => 0,
            'debit' => 0,
            'credit' => $taxDiscount,
            'balance' => $balanceAfterTax,
            'username' => $paymentRow->created_by ?? null,
            'txtime' => $paidAt->format('Y-m-d H:i:s'),
            'paid_at' => $paidAt,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildLookupDownloadedReadingData(BillingLookupState $state): array
    {
        return [
            'id' => $state->reading->downloaded_id,
            'schedule_id' => $state->reading->schedule_id,
            'reader_id' => $state->reading->reader_id,
            'reader_notes' => $state->reading->reader_notes ?? null,
            'completed_at' => (is_object($state->reading) && property_exists($state->reading, 'completed_at') && $state->reading->completed_at)
                ? Carbon::parse($state->reading->completed_at)->format('Y-m-d H:i:s')
                : null,
            'created_at' => $state->reading->downloaded_created_at ? Carbon::parse($state->reading->downloaded_created_at)->format('Y-m-d H:i:s') : null,
            'updated_at' => $state->reading->downloaded_updated_at ? Carbon::parse($state->reading->downloaded_updated_at)->format('Y-m-d H:i:s') : null,
        ];
    }

    private function resolveLookupCurrentBalance(?string $accountNumber, ?ConsumerZone $consumer): float
    {
        if (!$consumer) {
            return 0.00;
        }

        try {
            $ledgerRequest = new Request();
            $ledgerRequest->merge([
                'account_no' => $accountNumber,
                'year' => '',
            ]);

            $ledgerController = new ConsumerLedgerController();
            $ledgerResponse = $ledgerController->getLedger($ledgerRequest);
            $ledgerData = json_decode($ledgerResponse->getContent(), true);

            if (isset($ledgerData['summary']['balance'])) {
                return (float) $ledgerData['summary']['balance'];
            }
        } catch (Exception $e) {
            Log::error('Error getting balance from ledger: ' . $e->getMessage());
        }

        return 0.00;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchLroEntriesByOr(BillingLookupState $state, ?ConsumerZone $consumer): array
    {
        if ($state->orNumberInput === '') {
            return [];
        }

        $orRemarks = 'Payment OR#' . trim($state->orNumberInput);
        $consumerZoneId = $consumer?->id;

        $baseLroQuery = LROLedger::with('consumerZone')
            ->whereRaw("UPPER(TRIM(COALESCE(ledger, ''))) = 'LRO'")
            ->where(mr_col('remarks'), 'like', $orRemarks . '%')
            ->orderBy('date', 'asc')
            ->orderBy(mr_col('id'), 'asc');

        $candidateRows = $consumerZoneId
            ? (clone $baseLroQuery)->forConsumerZone($consumerZoneId)->get()
            : (clone $baseLroQuery)->get();

        return $candidateRows->map(function ($row) {
            $chargeId = SundryLedgerRemarks::chargeIdFromRemarks($row->remarks);
            $displayRemarks = null;
            if ($chargeId > 0) {
                $chargeRow = LROLedger::query()->find($chargeId, ['remarks']);
                $displayRemarks = trim((string) ($chargeRow?->remarks ?? ''));
                if ($displayRemarks === '') {
                    $displayRemarks = null;
                }
            }

            return [
                'id' => $row->id,
                'lro_ledger_id' => $chargeId,
                'ledger' => $row->ledger ?? 'LRO',
                'type' => $row->type,
                'date' => $row->date,
                'account' => $row->account_no,
                'name' => $row->account_name,
                'bam_no' => $row->bam_no,
                'amount' => (float) ($row->amount ?? 0),
                'ar_type' => $row->ar_type,
                'acct_code' => $row->acct_code,
                'reference' => $row->acct_code,
                'remarks' => $displayRemarks,
                'status' => $row->status,
            ];
        })->values()->toArray();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchLookupSundries(?ConsumerZone $consumer): array
    {
        $consumerZoneId = $consumer?->id;
        if (!$consumerZoneId) {
            return [];
        }

        try {
            $sundries = [];
            $dmRows = LROLedger::forConsumerZone($consumerZoneId)
                ->whereRaw("UPPER(TRIM(COALESCE(ledger, ''))) = 'LRO'")
                ->where(mr_col('type'), 'DM')
                ->where(mr_col('status'), 'Approved')
                ->orderBy('date', 'asc')
                ->orderBy(mr_col('id'), 'asc')
                ->get(['id', 'ledger', 'acct_code', 'bam_no', 'amount', 'status', 'remarks']);

            foreach ($dmRows as $row) {
                $dmAmount = (float) ($row->amount ?? 0);
                $bamRef = $row->bam_no;
                $chargeId = (int) $row->id;

                $paidAmount = SundryLedgerRemarks::paidAmountForCharge($consumerZoneId, $chargeId);
                if ($paidAmount <= 0) {
                    $paidAmount = (float) LROLedger::forConsumerZone($consumerZoneId)
                        ->where(mr_col('type'), 'CM')
                        ->where(mr_col('acct_code'), $row->acct_code)
                        ->where(mr_col('bam_no'), $bamRef)
                        ->sum(mr_col('amount'));
                }

                $remaining = round($dmAmount - $paidAmount, 2);
                if ($remaining <= 0) {
                    continue;
                }

                $sundries[] = [
                    'id' => $chargeId,
                    'lro_ledger_id' => $chargeId,
                    'ledger' => $row->ledger ?? 'LRO',
                    'acct_code' => $row->acct_code,
                    'bam_no' => $bamRef,
                    'amount' => $remaining,
                    'name' => $consumer->account_name ?? '',
                    'remarks' => $row->remarks,
                ];

                if (count($sundries) >= 4) {
                    break;
                }
            }

            return $sundries;
        } catch (Throwable $e) {
            Log::warning('lookupBillingRecord: LRO ledger sundries fetch failed', ['message' => $e->getMessage()]);

            return [];
        }
    }
    private function downloadedReadingsHasCompletedAt(): bool
    {
        return Schema::hasColumn('downloaded_readings', 'completed_at');
    }

    private function applyDownloadedReadingConsumerJoin($query, string $drAlias = 'dr', string $mrsAlias = 'mrs', string $czAlias = 'cz')
    {
        $baseQuery = $query instanceof Builder
            ? $query->getQuery()
            : $query;

        $joins = $baseQuery->joins ?? [];
        $joined = collect($joins)->map(fn ($j) => (string) ($j->table ?? ''))->implode(mr_col(' '));

        if (!str_contains($joined, "{$mrsAlias}")) {
            $query->leftJoin(mr_col("meter_reading_schedules as {$mrsAlias}"), mr_col("{$drAlias}.schedule_id"), '=', mr_col("{$mrsAlias}.id"));
        }

        if (!str_contains($joined, "{$czAlias}")) {
            $query->leftJoin(mr_col("consumer_zone as {$czAlias}"), function ($join) use ($drAlias, $mrsAlias, $czAlias) {
                $join->on("{$czAlias}.id", '=', "{$drAlias}.consumer_zone_id")
                    ->orOn("{$czAlias}.id", '=', "{$mrsAlias}.consumer_zone_id");
            });
        }

        return $query;
    }

    private function downloadedReadingBaseSelectColumns(): array
    {
        $cols = [
            'dr.id as downloaded_id',
            'dr.schedule_id',
            'dr.reader_id',
            'dr.consumer_zone_id',
            'cz.account_no as account_number',
            'cz.account_name',
            'cz.zone_code as zone',
            'dr.previous_reading',
            'dr.current_reading',
            'dr.consumption',
            'dr.current_billing as downloaded_current_billing',
            'dr.reading_date',
            'dr.status',
            'dr.reader_notes',
        ];

        if ($this->downloadedReadingsHasCompletedAt()) {
            $cols[] = 'dr.completed_at';
        }

        return array_merge($cols, [
            'cp.payment_method',
            'cp.payment_amount',
            'cp.amount_tendered',
            'cp.change_amount',
            'cp.or_number as official_receipt_number',
            'cp.remarks as payment_remarks',
            'cp.paid_at',
            'dr.created_at as downloaded_created_at',
            'dr.updated_at as downloaded_updated_at',
        ]);
    }

    private function applyDownloadedReadingRecencyOrder($query)
    {
        $query->orderByDesc(mr_col('dr.reading_date'));
        if ($this->downloadedReadingsHasCompletedAt()) {
            $query->orderByDesc(mr_col('dr.completed_at'));
        }

        return $query->orderByDesc(mr_col('dr.created_at'));
    }

    private function resolvePaymentConsumer(?ConsumerPayment $payment): ?ConsumerZone
    {
        if (!$payment) {
            return null;
        }

        $consumerZoneId = $payment->consumer_zone_id ?? $payment->consumer_id;
        if ($consumerZoneId) {
            return ConsumerZone::find($consumerZoneId);
        }

        return null;
    }

    private function formatName(User $user): string
    {
        $name = strtoupper($user->last_name) . ', ' . strtoupper($user->first_name);

        if ($user->middle_name) {
            $name .= ' ' . strtoupper(substr($user->middle_name, 0, 1)) . '.';
        }

        if ($user->extension) {
            $name .= ' ' . strtoupper($user->extension);
        }

        return $name;
    }

    private function calculateWaterBill(float $consumption, ?string $category = null, ?string $rateCode = null): float
    {
        return app(WaterBillingService::class)->calculate($consumption, $category, $rateCode);
    }

    private function resolveBillMonth(string $billMonthInput): ?Carbon
    {
        $formats = [
            'm-Y',
            'm/Y',
            'Y-m',
            'Y/m',
            'm/d/Y',
            'd/m/Y',
            'Y-m-d',
            'Y/m/d',
        ];

        foreach ($formats as $format) {
            try {
                $parsed = Carbon::createFromFormat($format, $billMonthInput);

                return $parsed->startOfMonth();
            } catch (Throwable $e) {
                continue;
            }
        }

        try {
            return Carbon::parse($billMonthInput)->startOfMonth();
        } catch (Throwable $e) {
            return null;
        }
    }
}
