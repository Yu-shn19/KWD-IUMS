<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\ConsumerLedgerController;
use App\Models\User;
use App\Models\MeterReadingSchedule;
use App\Models\DownloadedReading;
use App\Models\ConsumerLedger;
use App\Services\LedgerDmComponentsService;
use App\Services\WaterBillingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Carbon\Carbon;

if (!function_exists(__NAMESPACE__ . '\mr_col')) {
    /**
     * Column/table name helper for static analysis.
     */
    function mr_col(string $name): string
    {
        return $name;
    }
}

class MeterReadingApiController extends Controller
{
    /**
     * Reader Login - For mobile app authentication
     */
    public function login(Request $request)
    {
        // Accept both 'username' and 'email' for backward compatibility
        $request->validate([
            'password' => 'required'
        ]);

        // Get username or email from request
        $username = $request->input('username') ?? $request->input('email');
        
        if (!$username) {
            return response()->json([
                'success' => false,
                'message' => 'Username or email is required'
            ], 422);
        }

        // Find user by email (username field contains email)
        $user = User::query()->where(mr_col('email'), $username)->first();

        if (!$user || !Hash::check($request->password, $user->password)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid credentials'
            ], 401);
        }

        // Check if user is a reader or disconnector
        $userRole = strtolower($user->role ?? '');
        if ($userRole !== 'reader' && $userRole !== 'disconnector') {
            return response()->json([
                'success' => false,
                'message' => 'Access denied. Only readers and disconnectors can use this app.'
            ], 403);
        }

        // For simplicity, we'll use user ID as token
        // In production, use Laravel Sanctum or Passport
        $token = base64_encode($user->id . ':' . time());

        // Return data in same format as old api-login.php for compatibility
        return response()->json([
            'success' => true,
            'message' => 'Login successful',
            'data' => [
                'token' => $token,
                'user' => [
                    'id' => $user->id,
                    'name' => $this->formatName($user),
                    'email' => $user->email,
                    'role' => $user->role
                ]
            ]
        ]);
    }

      /**
     * Get assigned schedules for a reader with downloaded reading status
     */
    public function getAssignedSchedules(Request $request)
    {
        $request->validate([
            'reader_id' => 'required|exists:users,id'
        ]);

        $readerId = $request->reader_id;
        $zone = $request->get('zone');
        $billMonth = $request->get('bill_month');

        // Verify reader/disconnector exists
        $reader = User::find($readerId);
        $userRole = strtolower($reader->role ?? '');
        if (!$reader || ($userRole !== 'reader' && $userRole !== 'disconnector')) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid reader/disconnector ID'
            ], 403);
        }

        // Match Download Reading (getReaderAssignments): latest bill month by year/month,
        // including Completed — do NOT prefer "Assigned-only" months (that makes reinstall
        // show a newer empty Assigned cycle as Pending while July Completed still exists).
        $latestBillMonth = null;
        $billMonthNormalized = null;

        $query = MeterReadingSchedule::with('consumerZone')
            ->where(mr_col('assigned_reader_id'), $readerId)
            ->whereIn(mr_col('status'), ['Prepared', 'Assigned', 'In Progress', 'Completed']);

        if ($billMonth) {
            try {
                $bm = Carbon::parse($billMonth);
                $query->whereYear(mr_col('bill_month'), $bm->year)
                    ->whereMonth(mr_col('bill_month'), $bm->month);
                $billMonthNormalized = $bm->copy()->startOfMonth()->format('Y-m-d');
            } catch (\Throwable $e) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid bill_month',
                ], 422);
            }
        } else {
            $latestBillMonth = MeterReadingSchedule::query()
                ->where(mr_col('assigned_reader_id'), $readerId)
                ->whereIn(mr_col('status'), ['Prepared', 'Assigned', 'In Progress', 'Completed'])
                ->orderBy(mr_col('bill_month'), 'DESC')
                ->value(mr_col('bill_month'));

            if ($latestBillMonth) {
                $lm = Carbon::parse($latestBillMonth);
                $query->whereYear(mr_col('bill_month'), $lm->year)
                    ->whereMonth(mr_col('bill_month'), $lm->month);
                $billMonthNormalized = $lm->copy()->startOfMonth()->format('Y-m-d');
            }
        }

        // Optional zone filter only when the app explicitly requests a zone
        if ($zone) {
            $query->forZoneCode($zone);
        }

        // Select schedule columns only — orderByAccountNumberTail joins consumer_zone and
        // would otherwise overwrite meter_reading_schedules.id with cz.id (breaks wave filter).
        $mrsTable = (new MeterReadingSchedule())->getTable();
        $query->select("{$mrsTable}.*");

        // Order by status priority (active routes first), then by account # tail (after last "-")
        $schedules = $query->orderByRaw("
            CASE 
                WHEN {$mrsTable}.status = 'Assigned' THEN 1
                WHEN {$mrsTable}.status = 'In Progress' THEN 2
                WHEN {$mrsTable}.status = 'Completed' THEN 3
                ELSE 4
            END
        ")->orderByAccountNumberTail()->get();

        $latestBillMonth = $billMonthNormalized ?: ($latestBillMonth ? Carbon::parse($latestBillMonth)->format('Y-m-d') : null);

        // When the reader has a new/active assignment:
        // 1) Drop zones that are fully Completed (old finished zones).
        // 2) Within an active zone, drop prior-wave Completed rows (same zone re-assigned
        //    creates new schedule IDs while old Completed rows stay on the reader).
        // Completed accounts from the CURRENT wave (id >= min active id) stay visible.
        $activeStatuses = ['Prepared', 'Assigned', 'In Progress'];
        $hasActiveAssignment = $schedules->contains(
            static fn ($s) => in_array((string) $s->status, $activeStatuses, true)
        );
        if ($hasActiveAssignment) {
            $zoneKeyFn = static function ($s): string {
                $z = strtolower(trim((string) (
                    $s->zone
                    ?? $s->consumerZone?->zone_code
                    ?? ''
                )));

                return $z !== '' ? $z : 'unknown-zone';
            };

            $kept = collect();
            foreach ($schedules->groupBy($zoneKeyFn) as $rows) {
                $activeRows = $rows->filter(
                    static fn ($s) => in_array((string) $s->status, $activeStatuses, true)
                );
                if ($activeRows->isEmpty()) {
                    continue; // fully completed old zone — remove from mobile
                }
                // Use getKey() — Collection::min('id') can be wrong after joins/order scopes.
                $waveMinId = (int) $activeRows
                    ->map(static fn ($s) => (int) $s->getKey())
                    ->filter(static fn ($id) => $id > 0)
                    ->min();
                if ($waveMinId <= 0) {
                    $kept = $kept->merge($activeRows);
                    continue;
                }
                $kept = $kept->merge($rows->filter(static function ($s) use ($activeStatuses, $waveMinId) {
                    if (in_array((string) $s->status, $activeStatuses, true)) {
                        return true;
                    }
                    // Keep Completed only if it belongs to this assignment wave
                    return (int) $s->getKey() >= $waveMinId;
                }));
            }
            $schedules = $kept->values();
        }

        // Source of truth for mobile "Completed": downloaded_readings (Download Reading).
        // Match by schedule_id, consumer_zone_id, or account number for this bill month.
        $downloadedByScheduleId = collect();
        $downloadedByConsumerZoneId = collect();
        $downloadedByAccount = collect();
        if ($schedules->isNotEmpty()) {
            $scheduleIds = $schedules->pluck('id')->map(fn ($id) => (int) $id)->all();
            $consumerZoneIds = $schedules->pluck('consumer_zone_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
            $billMonthFilter = $billMonth
                ? Carbon::parse($billMonth)->format('Y-m-d')
                : ($latestBillMonth ? Carbon::parse($latestBillMonth)->format('Y-m-d') : null);

            $downloadRows = DB::table(mr_col('downloaded_readings as dr'))
                ->leftJoin(mr_col('meter_reading_schedules as mrs'), 'mrs.id', '=', 'dr.schedule_id')
                ->leftJoin(mr_col('consumer_zone as cz'), function ($join) {
                    $join->whereRaw('cz.id = COALESCE(dr.consumer_zone_id, mrs.consumer_zone_id)');
                })
                ->where(function ($q) use ($scheduleIds, $consumerZoneIds, $billMonthFilter) {
                    // Prefer exact schedule match for the currently assigned schedules.
                    $q->whereIn('dr.schedule_id', $scheduleIds);

                    // Same consumer may only count as completed for THIS bill month.
                    // Without this, a prior-month download marks a newly assigned schedule Completed.
                    if (!empty($consumerZoneIds) && $billMonthFilter) {
                        $q->orWhere(function ($q2) use ($consumerZoneIds, $billMonthFilter) {
                            $q2->whereIn('dr.consumer_zone_id', $consumerZoneIds)
                                ->whereDate('mrs.bill_month', $billMonthFilter);
                        });
                    }
                })
                ->where(function ($q) {
                    $q->whereNotNull('dr.current_reading')
                        ->orWhereRaw('LOWER(COALESCE(dr.status, "")) IN (?, ?)', ['completed', 'verified']);
                })
                ->orderByDesc('dr.id')
                ->select([
                    'dr.id',
                    'dr.schedule_id',
                    'dr.consumer_zone_id',
                    'dr.reader_id',
                    'dr.previous_reading',
                    'dr.current_reading',
                    'dr.consumption',
                    'dr.current_billing',
                    'dr.reading_date',
                    'dr.status',
                    'dr.reader_notes',
                    ...(Schema::hasColumn('downloaded_readings', 'current_meter_rental')
                        ? ['dr.current_meter_rental']
                        : []),
                    'mrs.consumer_zone_id as schedule_consumer_zone_id',
                    'mrs.bill_month as schedule_bill_month',
                    'cz.account_no',
                    'cz.id as resolved_consumer_zone_id',
                ])
                ->get();

            foreach ($downloadRows as $dr) {
                $sid = (int) ($dr->schedule_id ?? 0);
                $czid = (int) ($dr->consumer_zone_id
                    ?: ($dr->schedule_consumer_zone_id ?? 0)
                    ?: ($dr->resolved_consumer_zone_id ?? 0));
                $acct = strtolower(trim((string) ($dr->account_no ?? '')));

                $preferThis = function ($existing) use ($dr, $readerId) {
                    if (!$existing) {
                        return true;
                    }
                    return (int) ($dr->reader_id ?? 0) === (int) $readerId
                        && (int) ($existing->reader_id ?? 0) !== (int) $readerId;
                };

                if ($sid > 0 && (!$downloadedByScheduleId->has($sid) || $preferThis($downloadedByScheduleId->get($sid)))) {
                    $downloadedByScheduleId->put($sid, $dr);
                }
                if ($czid > 0 && (!$downloadedByConsumerZoneId->has($czid) || $preferThis($downloadedByConsumerZoneId->get($czid)))) {
                    $downloadedByConsumerZoneId->put($czid, $dr);
                }
                if ($acct !== '' && (!$downloadedByAccount->has($acct) || $preferThis($downloadedByAccount->get($acct)))) {
                    $downloadedByAccount->put($acct, $dr);
                }
            }
        }

        // Get rate codes / SC discount flags from consumer_zone for all schedules
        $rateCodes = collect();
        if ($schedules->isNotEmpty()) {
            $consumerZoneIds = $schedules->pluck('consumer_zone_id')->filter()->unique()->values()->toArray();
            $rateCodes = DB::table(mr_col('consumer_zone'))
                ->whereIn(mr_col('id'), $consumerZoneIds)
                ->select('id', 'account_no', 'rate_code', 'bill_disc_percent', 'osca_id_no')
                ->get()
                ->keyBy(mr_col('id'));
        }

        // Live ledger + DM breakdown so mobile receipt keeps PY / Arrears / Penalty / MR.
        $footerBalances = collect();
        $dmByConsumer = [];
        $peeledByConsumer = [];
        if ($schedules->isNotEmpty()) {
            $consumerIdsForBalance = $schedules->pluck('consumer_zone_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
            $footerBalances = ConsumerLedgerController::computeAccountLedgerFooterBalancesBulk($consumerIdsForBalance);
            $dmByConsumer = app(LedgerDmComponentsService::class)->computeForConsumers($consumerIdsForBalance);
            $scheduleIdsByConsumer = [];
            foreach ($schedules as $scheduleRow) {
                $rowCid = (int) ($scheduleRow->consumer_zone_id ?? 0);
                if ($rowCid <= 0) {
                    continue;
                }
                $scheduleIdsByConsumer[$rowCid][] = (int) $scheduleRow->id;
            }
            $cycleBillMonth = $billMonthNormalized
                ?: ($schedules->first()?->bill_month
                    ? Carbon::parse($schedules->first()->bill_month)->format('Y-m-d')
                    : '');
            $peeledByConsumer = app(LedgerDmComponentsService::class)->peelPostedCycleForConsumers(
                $dmByConsumer,
                (string) $cycleBillMonth,
                $scheduleIdsByConsumer
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Schedules retrieved successfully',
            'version' => '1.10-fix-schedule-id-after-zone-join',
            'bill_month' => $latestBillMonth,
            'reader' => [
                'id' => $reader->id,
                'name' => $this->formatName($reader)
            ],
            'total_schedules' => $schedules->count(),
            'schedules' => $schedules->map(function ($schedule) use (
                $downloadedByScheduleId,
                $downloadedByConsumerZoneId,
                $downloadedByAccount,
                $rateCodes,
                $footerBalances,
                $dmByConsumer,
                $peeledByConsumer
            ) {
                $accountKey = strtolower(trim((string) ($schedule->account_number ?? '')));
                $scheduleBillYm = $schedule->bill_month
                    ? Carbon::parse($schedule->bill_month)->format('Y-m')
                    : null;

                $downloaded = $downloadedByScheduleId->get((int) $schedule->id);
                // Only reuse consumer/account downloads from the same bill month.
                if (!$downloaded && $schedule->consumer_zone_id) {
                    $byCz = $downloadedByConsumerZoneId->get((int) $schedule->consumer_zone_id);
                    if ($byCz) {
                        $drYm = !empty($byCz->schedule_bill_month)
                            ? Carbon::parse($byCz->schedule_bill_month)->format('Y-m')
                            : null;
                        if ($scheduleBillYm && $drYm && $scheduleBillYm === $drYm) {
                            $downloaded = $byCz;
                        } elseif ((int) ($byCz->schedule_id ?? 0) === (int) $schedule->id) {
                            $downloaded = $byCz;
                        }
                    }
                }
                if (!$downloaded && $accountKey !== '') {
                    $byAcct = $downloadedByAccount->get($accountKey);
                    if ($byAcct) {
                        $drYm = !empty($byAcct->schedule_bill_month)
                            ? Carbon::parse($byAcct->schedule_bill_month)->format('Y-m')
                            : null;
                        if ($scheduleBillYm && $drYm && $scheduleBillYm === $drYm) {
                            $downloaded = $byAcct;
                        } elseif ((int) ($byAcct->schedule_id ?? 0) === (int) $schedule->id) {
                            $downloaded = $byAcct;
                        }
                    }
                }

                $czRow = $rateCodes->get($schedule->consumer_zone_id);
                $rateCode = $czRow?->rate_code ?? null;

                // Same truth as Download Reading page (meter_reading_schedules + downloaded_readings):
                // Completed if download exists OR schedule is Completed OR schedule already has a current reading.
                // Never convert schedule "Completed" back to Assigned/Pending.
                $scheduleHasReading = $schedule->current_reading !== null && $schedule->current_reading !== '';
                $scheduleCompleted = strcasecmp((string) $schedule->status, 'Completed') === 0
                    || strcasecmp((string) $schedule->status, 'Verified') === 0;
                $hasDownloadedReading = (bool) $downloaded;
                $isReallyCompleted = $hasDownloadedReading || $scheduleCompleted || $scheduleHasReading;
                $displayStatus = $isReallyCompleted ? 'completed' : $schedule->status;

                $readingDate = null;
                if ($downloaded && !empty($downloaded->reading_date)) {
                    try {
                        $readingDate = Carbon::parse($downloaded->reading_date)->format('Y-m-d');
                    } catch (\Throwable $e) {
                        $readingDate = (string) $downloaded->reading_date;
                    }
                } elseif ($schedule->reading_date) {
                    $readingDate = $schedule->reading_date?->format('Y-m-d');
                }

                $arrears = (float) ($schedule->arrears ?? 0);
                $priorYears = (float) ($schedule->prior_years ?? 0);
                $penalty = (float) ($schedule->penalty ?? 0);
                $meterRentalArrears = (float) ($schedule->meter_rental_arrears ?? 0);

                // Always prefer live DM breakdown for mobile receipt (unread + completed).
                // Same PY / Arrears / Penalty / MR Arrears as Billing Payment — never lump into Arrears.
                $cid = (int) ($schedule->consumer_zone_id ?? 0);
                $ledgerBalance = round((float) ($footerBalances[$cid] ?? 0), 2);
                $dm = $dmByConsumer[$cid] ?? null;
                $peeled = $peeledByConsumer[$cid] ?? null;
                $looksCollapsed = $priorYears <= 0.009
                    && $meterRentalArrears <= 0.009
                    && $arrears > 0.01;
                if (is_array($peeled) || is_array($dm) || $looksCollapsed) {
                    // This month's posted bill stays off Arrears / MR Arrears. The receipt
                    // prints it as Current Bill and Water Maintenance.
                    $srcArrears = is_array($peeled)
                        ? (float) $peeled['current_arrears']
                        : (is_array($dm) ? (float) ($dm['current_arrears'] ?? $arrears) : $arrears);
                    $srcPenalty = is_array($peeled)
                        ? (float) $peeled['penalty']
                        : (is_array($dm) ? (float) ($dm['penalty'] ?? $penalty) : $penalty);
                    $srcOthers = is_array($peeled)
                        ? (float) $peeled['others']
                        : (is_array($dm) ? (float) ($dm['others'] ?? $meterRentalArrears) : $meterRentalArrears);
                    $srcPrior = is_array($peeled)
                        ? (float) $peeled['prio_years']
                        : (is_array($dm) ? (float) ($dm['prio_years'] ?? $priorYears) : $priorYears);
                    $currentBillAmt = is_array($peeled) ? round((float) $peeled['current_bill'], 2) : 0.0;
                    $currentMrAmt = is_array($peeled) ? round((float) $peeled['current_meter_rental'], 2) : 0.0;
                    $reconciled = app(LedgerDmComponentsService::class)->reconcileOutstandingToLedgerBalance(
                        $srcArrears,
                        $srcPenalty,
                        $srcOthers,
                        $srcPrior,
                        $ledgerBalance,
                        $currentBillAmt,
                        $currentMrAmt
                    );
                    $arrears = (float) $reconciled['current_arrears'];
                    $priorYears = (float) $reconciled['prio_years'];
                    $penalty = (float) $reconciled['penalty'];
                    $meterRentalArrears = (float) $reconciled['others'];
                }

                return [
                    'id' => $schedule->id,
                    'sedr_number' => $schedule->sedr_number,
                    'account_number' => $schedule->account_number,
                    'account_name' => $schedule->account_name,
                    'address' => $schedule->address,
                    'zone' => $schedule->zone,
                    'category' => $schedule->category,
                    'rate_code' => $rateCode,
                    'bill_disc_percent' => $czRow->bill_disc_percent ?? null,
                    'osca_id_no' => $czRow->osca_id_no ?? null,
                    'meter_number' => $schedule->meter_number,
                    'previous_reading' => $schedule->previous_reading,
                    'previous_reading_date' => $schedule->previous_reading_date?->format('Y-m-d'),
                    // Prefer download reading; fall back to schedule (same as Download Reading page)
                    'current_reading' => $downloaded
                        ? $downloaded->current_reading
                        : ($scheduleHasReading ? $schedule->current_reading : null),
                    'reading_date' => $readingDate,
                    'consumption' => $downloaded
                        ? $downloaded->consumption
                        : ($scheduleHasReading ? $schedule->consumption : null),
                    'status' => $displayStatus,
                    // Raw schedule fields so the app can match Download Reading even if mapping changes
                    'schedule_status' => $schedule->status,
                    'schedule_current_reading' => $schedule->current_reading,
                    'schedule_consumption' => $schedule->consumption,
                    'has_downloaded_reading' => $hasDownloadedReading || $isReallyCompleted,
                    'downloaded_reading_id' => $downloaded->id ?? null,
                    'downloaded_reading_status' => $downloaded->status ?? ($isReallyCompleted ? 'completed' : null),
                    'bill_month' => $schedule->bill_month->format('Y-m-d'),
                    'bill_date' => $schedule->bill_date->format('Y-m-d'),
                    'due_date' => $schedule->due_date->format('Y-m-d'),
                    'arrears' => $arrears,
                    'prior_years' => $priorYears,
                    'penalty' => $penalty,
                    'meter_rental_arrears' => $meterRentalArrears,
                    'reader_notes' => $downloaded->reader_notes ?? null,
                ];
            })
        ]);
    }

    /**
     * Submit meter reading from mobile app.
     * Writes meter_reading_schedules + downloaded_readings (and ledger when present).
     */
    public function submitReading(Request $request)
    {
        Log::info('📥 Submit Reading Request Received', [
            'schedule_id' => $request->input('schedule_id'),
            'account_number' => $request->input('account_number'),
            'current_reading' => $request->input('current_reading'),
            'reader_id' => $request->input('reader_id'),
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent()
        ]);

        $request->validate([
            'schedule_id' => 'nullable|integer',
            'account_number' => 'nullable|string|max:50',
            'current_reading' => 'required|integer|min:0',
            'reading_date' => 'nullable|date',
            'read_at' => 'nullable|string|max:32',
            'senior_citizen_discount' => 'nullable|numeric|min:0',
            'reader_notes' => 'nullable|string',
            'current_meter_rental' => 'nullable|numeric|min:0',
            'reader_id' => 'required|exists:users,id'
        ]);

        if (!$request->filled('schedule_id') && !$request->filled('account_number')) {
            return response()->json([
                'success' => false,
                'message' => 'schedule_id or account_number is required'
            ], 422);
        }

        try {
            return DB::transaction(function () use ($request) {
                $schedule = $this->resolveScheduleForSubmit($request);

                if (!$schedule) {
                    return response()->json([
                        'success' => false,
                        'message' => 'The selected schedule id is invalid. No matching meter_reading_schedules row found for this reader/account on this server.'
                    ], 422);
                }

                Log::info('📋 Schedule Found', [
                    'schedule_id' => $schedule->id,
                    'account_number' => $schedule->account_number,
                    'previous_reading' => $schedule->previous_reading,
                    'resolved_from' => (int) $request->input('schedule_id') === (int) $schedule->id
                        ? 'schedule_id'
                        : 'account_number'
                ]);

                // Verify this schedule belongs to the requesting reader (if assigned_reader_id is set)
                if ($schedule->assigned_reader_id && (int) $schedule->assigned_reader_id !== (int) $request->reader_id) {
                    return response()->json([
                        'success' => false,
                        'message' => 'You are not authorized to update this schedule'
                    ], 403);
                }

                $currentReading = (int) $request->current_reading;
                $previousReading = (int) ($schedule->previous_reading ?? 0);
                $consumption = max(0, $currentReading - $previousReading);

                $rateCode = null;
                $consumer = $schedule->consumerZone;
                if (!$consumer && $schedule->consumer_zone_id) {
                    $consumer = \App\Models\ConsumerZone::find($schedule->consumer_zone_id);
                }
                if ($consumer) {
                    $rateCode = $consumer->rate_code;
                }

                $currentBill = round(
                    $this->calculateWaterBill($consumption, $schedule->category, $rateCode),
                    2
                );

                $currentMeterRental = $request->filled('current_meter_rental')
                    ? round((float) $request->input('current_meter_rental'), 2)
                    : ($currentBill > 0 ? WaterBillingService::METER_RENTAL : 0.0);

                $seniorCitizenDiscount = $this->resolveSeniorCitizenDiscount(
                    $request,
                    $consumption,
                    $schedule->category,
                    $rateCode,
                    $consumer
                );

                // STEP 1: meter_reading_schedules
                $schedule->update(MeterReadingSchedule::filterTableAttributes([
                    'current_reading' => $currentReading,
                    'reading_date' => $request->reading_date ?? now(),
                    'consumption' => $consumption,
                    'current_billing' => $currentBill,
                    'status' => 'Completed',
                ]));
                $schedule->refresh();

                // STEP 2: downloaded_readings
                $reader = User::find($request->reader_id);
                $readAtManila = $this->resolveManilaReadAt($request);

                $downloadedPayload = [
                    'consumer_zone_id' => $schedule->consumer_zone_id,
                    'previous_reading' => $previousReading,
                    'current_reading' => $currentReading,
                    'consumption' => $consumption,
                    'current_billing' => $currentBill,
                    'reading_date' => $request->reading_date ?? now(),
                    'status' => 'completed',
                    'reader_notes' => $request->reader_notes,
                    'prepared_by' => $reader ? $this->formatName($reader) : 'READER',
                ];
                if (Schema::hasColumn('downloaded_readings', 'current_meter_rental')) {
                    $downloadedPayload['current_meter_rental'] = $currentMeterRental;
                }
                if (Schema::hasColumn('downloaded_readings', 'senior_citizen_discount')) {
                    $downloadedPayload['senior_citizen_discount'] = $seniorCitizenDiscount;
                }
                if (Schema::hasColumn('downloaded_readings', 'completed_at')) {
                    $downloadedPayload['completed_at'] = now('Asia/Manila');
                }
                if (Schema::hasColumn('downloaded_readings', 'read_at')) {
                    $downloadedPayload['read_at'] = $readAtManila;
                }

                $downloaded = DownloadedReading::updateOrCreate(
                    [
                        'schedule_id' => $schedule->id,
                        'reader_id' => $request->reader_id,
                    ],
                    $downloadedPayload
                );

                // STEP 3: consumer_ledgers — update existing BILL/BILLING or create if missing
                if ($consumer) {
                    $ledgerEntry = ConsumerLedger::query()
                        ->where(mr_col('consumer_zone_id'), $consumer->id)
                        ->where(mr_col('schedule_id'), $schedule->id)
                        ->whereIn(mr_col('trans'), ['BILL', 'BILLING'])
                        ->first();

                    $previousEntry = ConsumerLedger::query()
                        ->where(mr_col('consumer_zone_id'), $consumer->id)
                        ->when($ledgerEntry, function ($q) use ($ledgerEntry) {
                            $q->where(mr_col('id'), '<', $ledgerEntry->id);
                        })
                        ->orderBy(mr_col('id'), 'desc')
                        ->first();

                    $previousBalance = $previousEntry
                        ? (float) $previousEntry->balance
                        : (float) ($consumer->balance ?? 0);

                    $others = 20.00; // Water Maintenance Charge
                    $debit = $currentBill + $others;
                    $newBalance = $previousBalance + $debit;
                    $readerName = $reader ? $this->formatName($reader) : 'READER';

                    $ledgerPayload = [
                        'trans' => 'BILLING',
                        'reference' => $schedule->sedr_number ?? ($ledgerEntry->reference ?? ''),
                        'reading' => $currentReading,
                        'volume' => $consumption,
                        'billamount' => $currentBill,
                        'others' => $others,
                        'debit' => $debit,
                        'credit' => $ledgerEntry ? (float) ($ledgerEntry->credit ?? 0) : 0,
                        'balance' => $newBalance,
                        'username' => $readerName,
                        // Server time (not receipt read_at)
                        'txtime' => now(),
                    ];

                    if (Schema::hasColumn('consumer_ledgers', 'downloaded_reading_id')) {
                        $ledgerPayload['downloaded_reading_id'] = $downloaded->id;
                    }

                    if ($ledgerEntry) {
                        $ledgerEntry->update($ledgerPayload);

                        $subsequentEntries = ConsumerLedger::query()
                            ->where(mr_col('consumer_zone_id'), $consumer->id)
                            ->where(mr_col('id'), '>', $ledgerEntry->id)
                            ->orderBy(mr_col('id'), 'asc')
                            ->get();

                        $runningBalance = $newBalance;
                        foreach ($subsequentEntries as $entry) {
                            $entryDebit = (float) ($entry->debit ?? 0);
                            $entryCredit = (float) ($entry->credit ?? 0);
                            $runningBalance = $runningBalance + $entryDebit - $entryCredit;
                            $entry->update(['balance' => $runningBalance]);
                        }
                    } else {
                        // No prepared BILLING row — create one so ledger has reading data
                        $createPayload = array_merge([
                            'consumer_zone_id' => $consumer->id,
                            'schedule_id' => $schedule->id,
                            'date' => $schedule->bill_date
                                ? Carbon::parse($schedule->bill_date)->format('Y-m-d')
                                : now()->format('Y-m-d'),
                            'due_date' => $schedule->due_date
                                ? Carbon::parse($schedule->due_date)->format('Y-m-d')
                                : null,
                            'penalty' => 0,
                        ], $ledgerPayload);

                        ConsumerLedger::create($createPayload);

                        Log::info('📒 Created missing BILLING ledger on submit', [
                            'schedule_id' => $schedule->id,
                            'consumer_zone_id' => $consumer->id,
                            'current_reading' => $currentReading,
                            'consumption' => $consumption,
                        ]);
                    }
                } else {
                    Log::warning('⚠️ No consumer_zone for schedule — ledger not updated', [
                        'schedule_id' => $schedule->id,
                    ]);
                }

                Log::info('✅ Reading Submitted Successfully', [
                    'schedule_id' => $schedule->id,
                    'downloaded_reading_id' => $downloaded->id,
                    'account_number' => $schedule->account_number,
                    'current_reading' => $schedule->current_reading,
                    'consumption' => $schedule->consumption,
                    'current_billing' => $currentBill,
                    'status' => $schedule->status
                ]);

                return response()->json([
                    'success' => true,
                    'message' => 'Meter reading submitted successfully',
                    'schedule' => [
                        'id' => $schedule->id,
                        'account_number' => $schedule->account_number,
                        'current_reading' => $schedule->current_reading,
                        'consumption' => $schedule->consumption,
                        'current_billing' => $schedule->current_billing,
                        'status' => $schedule->status
                    ],
                    'downloaded_reading' => [
                        'id' => $downloaded->id,
                        'schedule_id' => $downloaded->schedule_id,
                        'reader_id' => $downloaded->reader_id,
                        'current_reading' => $downloaded->current_reading,
                        'consumption' => $downloaded->consumption,
                        'current_billing' => $downloaded->current_billing,
                        'current_meter_rental' => $downloaded->current_meter_rental,
                        'senior_citizen_discount' => $downloaded->senior_citizen_discount ?? null,
                        'read_at' => $downloaded->read_at,
                        'status' => $downloaded->status,
                    ]
                ]);
            });
        } catch (\Exception $e) {
            Log::error('❌ Error Submitting Reading', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'schedule_id' => $request->schedule_id ?? 'N/A',
                'account_number' => $request->account_number ?? 'N/A',
                'reader_id' => $request->reader_id ?? 'N/A'
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error submitting reading: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Manila wall-clock for downloaded_readings.read_at (never store as UTC Z).
     * Prefers mobile read_at when provided; otherwise Asia/Manila now.
     */
    private function resolveManilaReadAt(Request $request): string
    {
        $raw = trim((string) $request->input('read_at', ''));
        if ($raw !== '' && preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})(?::(\d{2}))?/', $raw, $m)) {
            $seconds = isset($m[3]) && $m[3] !== '' ? $m[3] : '00';

            return $m[1] . ' ' . $m[2] . ':' . $seconds;
        }

        return now('Asia/Manila')->format('Y-m-d H:i:s');
    }

    /**
     * SC discount saved on downloaded_readings — same rule as mobile receipt.
     * Prefer amount from the app; otherwise compute from consumer_zone.bill_disc_percent.
     */
    private function resolveSeniorCitizenDiscount(
        Request $request,
        float $consumption,
        ?string $category,
        ?string $rateCode,
        $consumer
    ): float {
        if ($request->filled('senior_citizen_discount')) {
            return round(max(0, (float) $request->input('senior_citizen_discount')), 2);
        }

        $billDiscRaw = $consumer->bill_disc_percent ?? null;
        $billDiscNorm = is_string($billDiscRaw) ? strtoupper(trim($billDiscRaw)) : null;
        if (is_numeric($billDiscRaw) && abs(((float) $billDiscRaw) - 5.0) < 0.001) {
            $billDiscNorm = 'SC DISCOUNT';
        }
        if ($billDiscNorm !== 'SC DISCOUNT') {
            return 0.0;
        }

        return app(WaterBillingService::class)->seniorCitizenDiscount(
            $consumption,
            $category,
            $rateCode
        );
    }

    /**
     * Resolve schedule by id, or rematch by account_number for this reader
     * (handles stale mobile schedule IDs after switching databases/hosts).
     */
    private function resolveScheduleForSubmit(Request $request): ?MeterReadingSchedule
    {
        $scheduleId = $request->input('schedule_id');
        $readerId = (int) $request->input('reader_id');
        $account = trim((string) $request->input('account_number', ''));

        if ($scheduleId) {
            $byId = MeterReadingSchedule::with('consumerZone')->find($scheduleId);
            if ($byId) {
                return $byId;
            }
        }

        if ($account === '') {
            return null;
        }

        $query = MeterReadingSchedule::with('consumerZone')
            ->where(mr_col('assigned_reader_id'), $readerId)
            ->whereHas('consumerZone', function ($q) use ($account) {
                $q->where(mr_col('account_no'), $account);
            })
            ->whereIn(mr_col('status'), ['Assigned', 'In Progress', 'Completed'])
            ->orderByDesc(mr_col('bill_month'))
            ->orderByDesc(mr_col('id'));

        $matched = $query->first();
        if ($matched) {
            return $matched;
        }

        // Last resort: any schedule for this account (unassigned / other statuses)
        return MeterReadingSchedule::with('consumerZone')
            ->whereHas('consumerZone', function ($q) use ($account) {
                $q->where(mr_col('account_no'), $account);
            })
            ->orderByDesc(mr_col('bill_month'))
            ->orderByDesc(mr_col('id'))
            ->first();
    }

    /**
     * Update schedule status (e.g., mark as "In Progress")
     */
    public function updateStatus(Request $request)
    {
        $request->validate([
            'schedule_id' => 'required|exists:meter_reading_schedules,id',
            'status' => 'required|in:Assigned,In Progress,Completed',
            'reader_id' => 'required|exists:users,id'
        ]);

        try {
            $schedule = MeterReadingSchedule::find($request->schedule_id);

            // Verify authorization
            if ($schedule->assigned_reader_id != $request->reader_id) {
                return response()->json([
                    'success' => false,
                    'message' => 'You are not authorized to update this schedule'
                ], 403);
            }

            $schedule->update(MeterReadingSchedule::filterTableAttributes([
                'status' => $request->status,
            ]));

            return response()->json([
                'success' => true,
                'message' => 'Status updated successfully',
                'schedule' => [
                    'id' => $schedule->id,
                    'status' => $schedule->status
                ]
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error updating status: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get reader statistics
     */
    public function getReaderStats(Request $request)
    {
        $request->validate([
            'reader_id' => 'required|exists:users,id'
        ]);

        $readerId = $request->reader_id;

        $stats = [
            'total_assigned' => MeterReadingSchedule::query()
                ->where(mr_col('assigned_reader_id'), $readerId)
                ->whereIn(mr_col('status'), ['Assigned', 'In Progress', 'Completed'])
                ->count(),
            'pending' => MeterReadingSchedule::query()
                ->where(mr_col('assigned_reader_id'), $readerId)
                ->where(mr_col('status'), 'Assigned')
                ->count(),
            'in_progress' => MeterReadingSchedule::query()
                ->where(mr_col('assigned_reader_id'), $readerId)
                ->where(mr_col('status'), 'In Progress')
                ->count(),
            'completed' => MeterReadingSchedule::query()
                ->where(mr_col('assigned_reader_id'), $readerId)
                ->where(mr_col('status'), 'Completed')
                ->count()
        ];

        return response()->json([
            'success' => true,
            'stats' => $stats
        ]);
    }

    /**
     * Calculate water bill based on consumption (cubic meters), category, and rate_code
     * Uses database pricing tiers if available, falls back to hardcoded calculations
     * Category mapping: 12=Residential, 22=Government, 32=Industrial, 33=Commercial A,
     * 34=Commercial B, 35=Commercial D, 36=Wholesale
     */
    private function calculateWaterBill($consumption, $category = null, $rateCode = null)
    {
        $cu = (int) $consumption;
        if ($cu < 0) return 0;
        
        $catId = $this->resolveCategoryId($category);
        
        // Try to get pricing tier from database first
        $pricingTier = \App\Models\PricingTier::getByCategoryAndRateCode($catId, $rateCode);
        
        if ($pricingTier) {
            // Use database pricing tier
            return $pricingTier->calculateBill($cu);
        }
        
        // Fallback to unified water billing service
        return app(WaterBillingService::class)->calculate($cu, $category, $rateCode);
    }

    /**
     * Resolve category ID from category string (for pricing_tiers lookup).
     */
    private function resolveCategoryId($category)
    {
        if ($category === null || $category === '') {
            return null;
        }
        
        $raw = strtoupper(trim($category));
        if ($raw === '') {
            return null;
        }
        
        if (is_numeric($raw)) {
            return (int) $raw;
        }

        return match ($raw) {
            'RES', 'RESIDENTIAL' => 12,
            'GOVT', 'GOVT-LGU', 'GOVERNMENT' => 22,
            'INDUSTRIAL' => 32,
            'COM-A', 'COMMERCIAL A', 'COMMERCIAL_A' => 33,
            'COM-B', 'COMMERCIAL B', 'COMMERCIAL_B' => 34,
            'COM-C', 'COMMERCIAL C', 'COMMERCIAL_C' => 35,
            default => $this->resolveLegacyCategoryId($raw),
        };
    }

    private function resolveLegacyCategoryId(string $raw): ?int
    {
        if (strpos($raw, 'RES') !== false) return 12;
        if (strpos($raw, 'GOV') !== false) return 22;
        if (strpos($raw, 'IND') !== false) return 32;
        if (strpos($raw, 'COMA') !== false) return 33;
        if (strpos($raw, 'COMB') !== false) return 34;
        if (strpos($raw, 'COMC') !== false) return 35;
        if (strpos($raw, 'COMD') !== false) return 35;
        if (strpos($raw, 'COM') !== false) return 32;
        if (strpos($raw, 'WHOLESALE') !== false || strpos($raw, 'BULK') !== false) return 36;

        return null;
    }

    /**
     * Format user name
     */
    private function formatName($user)
    {
        if (!$user) {
            return 'READER';
        }

        $name = strtoupper($user->last_name ?? '') . ', ' . strtoupper($user->first_name ?? '');
        
        if ($user->middle_name) {
            $name .= ' ' . strtoupper(substr($user->middle_name, 0, 1)) . '.';
        }
        
        if ($user->extension) {
            $name .= ' ' . strtoupper($user->extension);
        }
        
        return $name;
    }
}
