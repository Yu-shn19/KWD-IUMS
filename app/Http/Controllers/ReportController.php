<?php

namespace App\Http\Controllers;

use App\Exports\ConsumerLedgerMultiSheetExport;
use App\Services\ConsumerLedgerCardBuilder;
use App\Services\StatementOfAccountReportService;
use App\Models\ConsumerZone;
use App\Models\DisconnectionOrder;
use App\Models\MeterReadingSchedule;
use App\Models\DownloadedReading;
use App\Models\User;
use App\Support\SundryLedgerRemarks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Collection;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\View\View;

if (!function_exists(__NAMESPACE__ . '\mr_col')) {
    /**
     * Column/table name helper for static analysis.
     */
    function mr_col(string $name): string
    {
        return $name;
    }
}

class ReportController extends Controller
{
    protected function resolveConsumption($item): float
    {
        $consumption = (float) ($item->consumption ?? 0);
        if ($consumption <= 0) {
            $current = (float) ($item->current_reading ?? 0);
            $previous = (float) ($item->previous_reading ?? 0);
            $derived = $current - $previous;
            if ($derived > 0) {
                $consumption = $derived;
            }
        }
        return max($consumption, 0);
    }

    protected function calculateWaterBill(float $consumption): float
    {
        $minimumCharge = 150.00; // For 0-10 cubic meters
        $rate = 15.00; // Per cubic meter beyond minimum

        if ($consumption <= 10) {
            return $minimumCharge;
        }

        return $minimumCharge + (($consumption - 10) * $rate);
    }

    protected function resolveCurrentBill($item, Carbon $asOfDate): float
    {
        $storedCurrentBill = (float) ($item->current_billing ?? 0);
        if ($storedCurrentBill > 0) {
            return $storedCurrentBill;
        }

        $consumption = $this->resolveConsumption($item);
        $baseBill = $this->calculateWaterBill($consumption);

        $dueDate = $item->due_date instanceof Carbon
            ? $item->due_date
            : ($item->due_date ? Carbon::parse($item->due_date) : null);

        $penaltyAmount = 19.50;
        $penalty = ($dueDate && $asOfDate->copy()->startOfDay()->greaterThanOrEqualTo($dueDate->copy()->startOfDay()))
            ? $penaltyAmount
            : 0.00;

        return round($baseBill + $penalty, 2);
    }
    
    protected function resolveMonthlyBillingTotalAmount(Carbon $monthStart, string $zone = '', ?Carbon $asOf = null): float
    {
        $monthStart = $monthStart->copy()->startOfMonth();
        $monthEnd = $monthStart->copy()->endOfMonth();
        $asOfDate = ($asOf ?? Carbon::now())->copy()->endOfDay();

        $query = DB::table(mr_col('meter_reading_schedules as mrs'))
            ->leftJoin(mr_col('downloaded_readings as dr'), mr_col('mrs.id'), '=', mr_col('dr.schedule_id'))
            ->leftJoin(mr_col('consumer_zone as cz'), mr_col('mrs.consumer_zone_id'), '=', mr_col('cz.id'))
            ->leftJoin(mr_col('consumer_ledgers as cl'), function ($join) {
                $join->on(mr_col('mrs.id'), '=', mr_col('cl.schedule_id'))
                    ->whereIn(mr_col('cl.trans'), ['BILL', 'BILLING']);
            })
            ->select(
                'cz.zone_code as zone',
                'mrs.bill_date',
                'mrs.due_date',
                'mrs.previous_reading as mrs_previous_reading',
                'mrs.current_reading as mrs_current_reading',
                'mrs.consumption as mrs_consumption',
                'mrs.current_billing as mrs_current_billing',
                'mrs.arrears',
                'mrs.total_amount',
                'dr.previous_reading as dr_previous_reading',
                'dr.current_reading as dr_current_reading',
                'dr.consumption as dr_consumption',
                'dr.current_billing as dr_current_billing',
                'dr.reading_date',
                'cl.debit as ledger_debit',
                'cl.others as ledger_others'
            )
            ->whereBetween(mr_col('mrs.bill_month'), [$monthStart, $monthEnd]);

        if ($zone !== '') {
            $query->where(mr_col('cz.zone_code'), $zone);
        }

        $rows = $query->get();

        return (float) $rows->sum(function ($item) use ($asOfDate) {
            $previousReading = $item->dr_previous_reading ?? $item->mrs_previous_reading ?? 0;
            $currentReading = $item->dr_current_reading ?? $item->mrs_current_reading ?? 0;
            $consumption = $item->dr_consumption ?? $item->mrs_consumption ?? 0;

            if ($consumption <= 0 && $currentReading > 0 && $previousReading >= 0) {
                $consumption = max(0, $currentReading - $previousReading);
            }

            $baseCurrentBill = 0.0;
            if ($item->ledger_debit !== null) {
                $others = (float) ($item->ledger_others ?? 20.00);
                $debit = (float) $item->ledger_debit;
                $baseCurrentBill = max(0, $debit - $others);
            } else {
                $storedCurrentBill = $item->dr_current_billing ?? $item->mrs_current_billing ?? 0;
                $baseCurrentBill = (float) $storedCurrentBill;

                if ($baseCurrentBill <= 0 && $consumption > 0) {
                    $baseCurrentBill = $this->calculateWaterBill((float) $consumption);
                    $dueDate = $item->due_date ? Carbon::parse($item->due_date) : null;
                    if ($dueDate && $asOfDate->copy()->startOfDay()->greaterThanOrEqualTo($dueDate->copy()->startOfDay())) {
                        $baseCurrentBill += round($baseCurrentBill * 0.10, 2);
                    }
                }
            }

            $currentBill = $baseCurrentBill > 0 ? ($baseCurrentBill + 20.00) : 0.0;
            $arrears = (float) ($item->arrears ?? 0);
            $totalAmountStored = (float) ($item->total_amount ?? 0);
            $computedTotal = round($currentBill + $arrears, 2);

            return $totalAmountStored > 0 ? round($totalAmountStored, 2) : $computedTotal;
        });
    }

    /**
     * Billing Status report: one row per zone from meter_reading_schedules for a given bill month.
     * Columns: ZONE, Bill Date, Due Date, Discon Date, Meter Reading Preparation, Reading Download,
     * Reading Upload, Reading Posting, Bill Printing, Surcharge Generation, Status.
     */
    public function billingStatus(Request $request)
    {
        $billMonthInput = $request->input('bill_month', Carbon::now()->format('Y-m'));
        $billMonth = Carbon::createFromFormat('Y-m', $billMonthInput);
        $billMonthStart = $billMonth->copy()->startOfMonth()->format('Y-m-d');
        $billMonthEnd = $billMonth->copy()->endOfMonth()->format('Y-m-d');

        $rows = DB::table(mr_col('meter_reading_schedules as mrs'))
            ->leftJoin(mr_col('downloaded_readings as dr'), mr_col('mrs.id'), '=', mr_col('dr.schedule_id'))
            ->leftJoin(mr_col('consumer_zone as cz'), mr_col('mrs.consumer_zone_id'), '=', mr_col('cz.id'))
            ->whereBetween(mr_col('mrs.bill_month'), [$billMonthStart, $billMonthEnd])
            ->whereNotNull(mr_col('cz.zone_code'))
            ->select([
                'cz.zone_code as zone',
                DB::raw('MIN(mrs.bill_date) as bill_date'),
                DB::raw('MIN(mrs.due_date) as due_date'),
                DB::raw('MIN(mrs.disconnection_date) as disconnection_date'),
                DB::raw('COUNT(DISTINCT mrs.id) as preparation'),
                DB::raw('COUNT(DISTINCT CASE WHEN dr.id IS NOT NULL THEN mrs.id END) as reading_download'),
                DB::raw('COUNT(DISTINCT CASE WHEN dr.id IS NOT NULL THEN mrs.id END) as reading_upload'),
                DB::raw("COUNT(DISTINCT CASE WHEN mrs.status = 'Completed' THEN mrs.id END) as reading_posting"),
                DB::raw('COUNT(DISTINCT CASE WHEN dr.id IS NOT NULL THEN mrs.id END) as bill_printing_count'),
            ])
            ->groupBy(mr_col('cz.zone_code'))
            ->orderBy(mr_col('cz.zone_code'))
            ->get();

        $periodLabel = $billMonth->format('F-Y');

        $data = $rows->map(function ($row) {
            $preparation = (int) $row->preparation;
            $downloaded = (int) $row->reading_download;
            $posting = (int) $row->reading_posting;
            $billPrinted = (int) $row->bill_printing_count;
            $billPending = $preparation - $billPrinted;
            $billPrintingDisplay = $billPrinted;
            if ($billPending > 0) {
                $billPrintingDisplay = $billPrinted . ' (' . $billPending . ')';
            }
            return [
                'zone' => $row->zone,
                'bill_date' => $row->bill_date ? Carbon::parse($row->bill_date)->format('m/d/Y') : '',
                'due_date' => $row->due_date ? Carbon::parse($row->due_date)->format('m/d/Y') : '',
                'discon_date' => $row->disconnection_date ? Carbon::parse($row->disconnection_date)->format('m/d/Y') : '',
                'preparation' => $preparation,
                'reading_download' => $downloaded,
                'reading_upload' => (int) $row->reading_upload,
                'reading_posting' => $posting,
                'bill_printing' => $billPrintingDisplay,
                'surcharge_generation' => '',
                'status' => '',
            ];
        });

        return view('reports.billing-status', [
            'rows' => $data,
            'period' => $periodLabel,
        ]);
    }

    public function monthlyBillingReport(Request $request)
    {
        $zones = DB::table(mr_col('consumer_zone'))
            ->select('zone_code')
            ->whereNotNull(mr_col('zone_code'))
            ->where(mr_col('zone_code'), '!=', '')
            ->distinct()
            ->orderBy(mr_col('zone_code'))
            ->pluck('zone_code')
            ->toArray();

        $defaultZone = $zones[0] ?? null;
        $zone = $request->input('zone', $defaultZone);

        $billMonthInput = $request->input('bill_month', Carbon::now()->format('Y-m'));
        $billMonth = Carbon::createFromFormat('Y-m', $billMonthInput);
        $billMonthStart = $billMonth->copy()->startOfMonth();
        $billMonthEnd = $billMonth->copy()->endOfMonth();

        $asOf = Carbon::parse($request->input('as_of', Carbon::now()->toDateString()));

        // Query meter_reading_schedules joined with downloaded_readings and consumer_ledgers
        // Prioritize consumer_ledgers debit data for current bill
        $query = DB::table(mr_col('meter_reading_schedules as mrs'))
            ->leftJoin(mr_col('downloaded_readings as dr'), mr_col('mrs.id'), '=', mr_col('dr.schedule_id'))
            ->leftJoin(mr_col('consumer_zone as cz'), mr_col('mrs.consumer_zone_id'), '=', mr_col('cz.id'))
            ->leftJoin(mr_col('consumer_ledgers as cl'), function($join) {
                $join->on(mr_col('mrs.id'), '=', mr_col('cl.schedule_id'))
                     ->whereIn(mr_col('cl.trans'), ['BILL', 'BILLING']);
            })
            ->select(
                'mrs.id',
                'cz.zone_code as zone',
                'mrs.bill_month',
                'mrs.bill_date',
                'mrs.due_date',
                'cz.category_code as category',
                'mrs.sedr_number',
                'cz.account_no as account_number',
                'cz.account_name',
                'cz.address',
                'mrs.previous_reading_date',
                'mrs.previous_reading as mrs_previous_reading',
                'mrs.current_reading as mrs_current_reading',
                'mrs.consumption as mrs_consumption',
                'mrs.current_billing as mrs_current_billing',
                'mrs.arrears',
                'mrs.total_amount',
                'dr.id as downloaded_id',
                'dr.previous_reading as dr_previous_reading',
                'dr.current_reading as dr_current_reading',
                'dr.consumption as dr_consumption',
                'dr.current_billing as dr_current_billing',
                'dr.reading_date',
                'cz.id as consumer_zone_id',
                'cl.debit as ledger_debit',
                'cl.others as ledger_others'
            )
            ->whereBetween(mr_col('mrs.bill_month'), [$billMonthStart, $billMonthEnd])
            ->orderBy(mr_col('cz.zone_code'))
            ->orderBy(mr_col('mrs.sedr_number'));

        if ($zone) {
            $query->where(mr_col('cz.zone_code'), $zone);
        }

        $rawRecords = $query->get();

        $records = $rawRecords->map(function ($item) use ($asOf) {
            // Prioritize downloaded_readings data over meter_reading_schedules
            $previousReading = $item->dr_previous_reading ?? $item->mrs_previous_reading ?? 0;
            $currentReading = $item->dr_current_reading ?? $item->mrs_current_reading ?? 0;
            $consumption = $item->dr_consumption ?? $item->mrs_consumption ?? 0;
            
            // Calculate consumption if not available
            if ($consumption <= 0 && $currentReading > 0 && $previousReading >= 0) {
                $consumption = max(0, $currentReading - $previousReading);
            }
            
            // Prioritize consumer_ledgers debit data for current bill
            // Debit = current_bill + others (where others = 20.00)
            // So base current_bill = debit - others
            $baseCurrentBill = 0;
            if ($item->ledger_debit !== null) {
                // Use debit from consumer_ledgers - extract base current bill (debit - others)
                $others = (float)($item->ledger_others ?? 20.00);
                $debit = (float)$item->ledger_debit;
                $baseCurrentBill = max(0, $debit - $others); // Base current bill = debit - others
            } else {
                // Fallback: use downloaded_readings.current_bill, then meter_reading_schedules.current_bill
                $storedCurrentBill = $item->dr_current_billing ?? $item->mrs_current_billing ?? 0;
                $baseCurrentBill = $storedCurrentBill;
                
                // Calculate current bill if not stored
                if ($baseCurrentBill <= 0 && $consumption > 0) {
                    $baseCurrentBill = $this->calculateWaterBill($consumption);
                    
                    // Add penalty if due date has passed
                    $dueDate = $item->due_date ? Carbon::parse($item->due_date) : null;
                    if ($dueDate && $asOf->copy()->startOfDay()->greaterThanOrEqualTo($dueDate->copy()->startOfDay())) {
                        $penalty = round($baseCurrentBill * 0.10, 2); // 10% penalty
                        $baseCurrentBill += $penalty;
                    }
                }
            }
            
            // Add 20 pesos water maintenance charge only if there's a current bill
            $currentBill = $baseCurrentBill;
            if ($currentBill > 0) {
                $currentBill += 20.00; // Add water maintenance charge
            }
            
            $arrears = (float) ($item->arrears ?? 0);
            $totalAmountStored = (float) ($item->total_amount ?? 0);
            $computedTotal = round($currentBill + $arrears, 2);
            
            // Use reading_date from downloaded_readings if available, otherwise bill_date
            $readingDate = $item->reading_date ? Carbon::parse($item->reading_date) : ($item->bill_date ? Carbon::parse($item->bill_date) : null);

            // Create a unified object
            return (object) [
                'id' => $item->id,
                'zone' => $item->zone,
                'bill_month' => $item->bill_month ? Carbon::parse($item->bill_month) : null,
                'bill_date' => $item->bill_date ? Carbon::parse($item->bill_date) : null,
                'reading_date' => $readingDate,
                'category' => $item->category,
                'sedr_number' => $item->sedr_number,
                'account_number' => $item->account_number,
                'account_name' => $item->account_name,
                'address' => $item->address,
                'previous_reading_date' => $item->previous_reading_date ? Carbon::parse($item->previous_reading_date) : null,
                'previous_reading' => $previousReading,
                'current_reading' => $currentReading,
                'computed_consumption' => round($consumption, 0),
                'computed_current_billing' => round($currentBill, 2),
                'computed_arrears' => round($arrears, 2),
                'computed_total' => $totalAmountStored > 0 ? round($totalAmountStored, 2) : $computedTotal,
                'consumer_zone_id' => $item->consumer_zone_id,
            ];
        });

        $totals = [
            'accounts' => $records->count(),
            'consumption' => $records->sum(fn ($item) => $item->computed_consumption),
            'current_billing' => $records->sum(fn ($item) => $item->computed_current_billing),
            'arrears' => $records->sum(fn ($item) => $item->computed_arrears),
            'total_amount' => $records->sum(fn ($item) => $item->computed_total),
        ];

        $summaryByCategory = $records->groupBy(function ($item) {
            return $item->category ?? 'Unclassified';
        })->map(function ($items) {
            return [
                'accounts' => $items->count(),
                'consumption' => $items->sum(fn ($item) => $item->computed_consumption),
                'current_billing' => $items->sum(fn ($item) => $item->computed_current_billing),
                'arrears' => $items->sum(fn ($item) => $item->computed_arrears),
                'total_amount' => $items->sum(fn ($item) => $item->computed_total),
            ];
        })->sortKeys();

        return view('reports.system-report.monthly-billing-report', [
            'zones' => $zones,
            'selectedZone' => $zone,
            'billMonth' => $billMonth,
            'billMonthInput' => $billMonthInput,
            'asOf' => $asOf,
            'records' => $records,
            'totals' => $totals,
            'summaryByCategory' => $summaryByCategory,
        ]);
    }

    /**
     * Export monthly billing report to Excel
     */
    public function exportMonthlyBillingReport(Request $request)
    {
        $zones = DB::table(mr_col('consumer_zone'))
            ->select('zone_code')
            ->whereNotNull(mr_col('zone_code'))
            ->where(mr_col('zone_code'), '!=', '')
            ->distinct()
            ->orderBy(mr_col('zone_code'))
            ->pluck('zone_code')
            ->toArray();

        $defaultZone = $zones[0] ?? null;
        $zone = $request->input('zone', $defaultZone);

        $billMonthInput = $request->input('bill_month', Carbon::now()->format('Y-m'));
        $billMonth = Carbon::createFromFormat('Y-m', $billMonthInput);
        $billMonthStart = $billMonth->copy()->startOfMonth();
        $billMonthEnd = $billMonth->copy()->endOfMonth();

        $asOf = Carbon::parse($request->input('as_of', Carbon::now()->toDateString()));

        // Use the same query logic as monthlyBillingReport
        $query = DB::table(mr_col('meter_reading_schedules as mrs'))
            ->leftJoin(mr_col('downloaded_readings as dr'), mr_col('mrs.id'), '=', mr_col('dr.schedule_id'))
            ->leftJoin(mr_col('consumer_zone as cz'), mr_col('mrs.consumer_zone_id'), '=', mr_col('cz.id'))
            ->leftJoin(mr_col('consumer_ledgers as cl'), function($join) {
                $join->on(mr_col('mrs.id'), '=', mr_col('cl.schedule_id'))
                     ->whereIn(mr_col('cl.trans'), ['BILL', 'BILLING']);
            })
            ->select(
                'mrs.id',
                'cz.zone_code as zone',
                'mrs.bill_month',
                'mrs.bill_date',
                'mrs.due_date',
                'cz.category_code as category',
                'mrs.sedr_number',
                'cz.account_no as account_number',
                'cz.account_name',
                'cz.address',
                'mrs.previous_reading_date',
                'mrs.previous_reading as mrs_previous_reading',
                'mrs.current_reading as mrs_current_reading',
                'mrs.consumption as mrs_consumption',
                'mrs.current_billing as mrs_current_billing',
                'mrs.arrears',
                'mrs.total_amount',
                'dr.id as downloaded_id',
                'dr.previous_reading as dr_previous_reading',
                'dr.current_reading as dr_current_reading',
                'dr.consumption as dr_consumption',
                'dr.current_billing as dr_current_billing',
                'dr.reading_date',
                'cz.id as consumer_zone_id',
                'cl.debit as ledger_debit',
                'cl.others as ledger_others'
            )
            ->whereBetween(mr_col('mrs.bill_month'), [$billMonthStart, $billMonthEnd])
            ->orderBy(mr_col('cz.zone_code'))
            ->orderBy(mr_col('mrs.sedr_number'));

        if ($zone) {
            $query->where(mr_col('cz.zone_code'), $zone);
        }

        $rawRecords = $query->get();

        $records = $rawRecords->map(function ($item) use ($asOf) {
            $previousReading = $item->dr_previous_reading ?? $item->mrs_previous_reading ?? 0;
            $currentReading = $item->dr_current_reading ?? $item->mrs_current_reading ?? 0;
            $consumption = $item->dr_consumption ?? $item->mrs_consumption ?? 0;
            
            if ($consumption <= 0 && $currentReading > 0 && $previousReading >= 0) {
                $consumption = max(0, $currentReading - $previousReading);
            }
            
            // Prioritize consumer_ledgers debit data for current bill
            // Debit = current_bill + others (where others = 20.00)
            // So base current_bill = debit - others
            $baseCurrentBill = 0;
            if ($item->ledger_debit !== null) {
                // Use debit from consumer_ledgers - extract base current bill (debit - others)
                $others = (float)($item->ledger_others ?? 20.00);
                $debit = (float)$item->ledger_debit;
                $baseCurrentBill = max(0, $debit - $others); // Base current bill = debit - others
            } else {
                // Fallback: use downloaded_readings.current_bill, then meter_reading_schedules.current_bill
                $storedCurrentBill = $item->dr_current_billing ?? $item->mrs_current_billing ?? 0;
                $baseCurrentBill = $storedCurrentBill;
                
                // Calculate current bill if not stored
                if ($baseCurrentBill <= 0 && $consumption > 0) {
                    $baseCurrentBill = $this->calculateWaterBill($consumption);
                    
                    $dueDate = $item->due_date ? Carbon::parse($item->due_date) : null;
                    if ($dueDate && $asOf->copy()->startOfDay()->greaterThanOrEqualTo($dueDate->copy()->startOfDay())) {
                        $penalty = round($baseCurrentBill * 0.10, 2);
                        $baseCurrentBill += $penalty;
                    }
                }
            }
            
            // Add 20 pesos water maintenance charge only if there's a current bill
            $currentBill = $baseCurrentBill;
            if ($currentBill > 0) {
                $currentBill += 20.00; // Add water maintenance charge
            }
            
            $arrears = (float) ($item->arrears ?? 0);
            $totalAmountStored = (float) ($item->total_amount ?? 0);
            $computedTotal = round($currentBill + $arrears, 2);
            $readingDate = $item->reading_date ? Carbon::parse($item->reading_date) : ($item->bill_date ? Carbon::parse($item->bill_date) : null);

            return [
                'Zone' => $item->zone ?? '',
                'Bill Month' => $item->bill_month ? Carbon::parse($item->bill_month)->format('m-Y') : '',
                'Category' => $item->category ?? '',
                'SEDR #' => $item->sedr_number ?? '',
                'Account #' => $item->account_number ?? '',
                'Account Name' => $item->account_name ?? '',
                'Address' => $item->address ?? '',
                'Previous Reading Date' => $item->previous_reading_date ? Carbon::parse($item->previous_reading_date)->format('m/d/Y') : '',
                'Current Reading Date' => $readingDate ? $readingDate->format('m/d/Y') : '',
                'Previous Reading' => number_format($previousReading, 0),
                'Current Reading' => number_format($currentReading, 0),
                'Consumption' => number_format(round($consumption, 0), 0),
                'Current Bill' => number_format(round($currentBill, 2), 2),
                'Arrears' => number_format(round($arrears, 2), 2),
                'Total Amount' => number_format($totalAmountStored > 0 ? round($totalAmountStored, 2) : $computedTotal, 2),
            ];
        });

        // Generate filename
        $zoneText = $zone ? "Zone-{$zone}" : "All-Zones";
        $filename = "Monthly-Billing-Report-{$zoneText}-{$billMonth->format('Y-m')}-" . Carbon::now()->format('YmdHis') . ".xlsx";

        // Check if Laravel Excel is available
        if (class_exists(\Maatwebsite\Excel\Facades\Excel::class)) {
            return \Maatwebsite\Excel\Facades\Excel::download(
                new class($records) implements \Maatwebsite\Excel\Concerns\FromCollection, \Maatwebsite\Excel\Concerns\WithHeadings, \Maatwebsite\Excel\Concerns\WithTitle {
                    protected $data;

                    public function __construct($data) {
                        $this->data = collect($data);
                    }

                    public function collection() {
                        return $this->data;
                    }

                    public function headings(): array {
                        return [
                            'Zone',
                            'Bill Month',
                            'Category',
                            'SEDR #',
                            'Account #',
                            'Account Name',
                            'Address',
                            'Previous Reading Date',
                            'Current Reading Date',
                            'Previous Reading',
                            'Current Reading',
                            'Consumption',
                            'Current Bill',
                            'Arrears',
                            'Total Amount',
                        ];
                    }

                    public function title(): string {
                        return 'Billing Report';
                    }
                },
                $filename
            );
        } else {
            // Fallback to CSV if Excel package is not available
            $filename = str_replace('.xlsx', '.csv', $filename);
            $headers = [
                'Content-Type' => 'text/csv',
                'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            ];

            $callback = function() use ($records) {
                $file = fopen('php://output', 'w');
                
                // Write headers
                fputcsv($file, [
                    'Zone', 'Bill Month', 'Category', 'SEDR #', 'Account #', 'Account Name', 'Address',
                    'Previous Reading Date', 'Current Reading Date', 'Previous Reading', 'Current Reading',
                    'Consumption', 'Current Bill', 'Arrears', 'Total Amount'
                ]);
                
                // Write data
                foreach ($records as $record) {
                    fputcsv($file, array_values($record));
                }
                
                fclose($file);
            };

            return response()->stream($callback, 200, $headers);
        }
    }

    /**
     * Get consumers for disconnection (3+ months unpaid)
     */
    public function consumersForDisconnection(Request $request)
    {
        $filterType = $request->input('filter_type', 'disconnection_date');
        
        // If filter type is 3_consecutive, use DisconnectionController method
        if ($filterType === '3_consecutive') {
            $disconnectionController = new \App\Http\Controllers\DisconnectionController();
            return $disconnectionController->index($request);
        }
        
        // Get zones from consumer_zone table
        $zones = DB::table(mr_col('consumer_zone'))
            ->select('zone_code')
            ->whereNotNull(mr_col('zone_code'))
            ->distinct()
            ->orderBy(mr_col('zone_code'))
            ->pluck('zone_code')
            ->toArray();

        $zone = $request->input('zone');
        $billMonth = $request->input('bill_month'); // Format: MM-YYYY or YYYY-MM
        $status = $request->input('status');
        $asOf = Carbon::parse($request->input('as_of', Carbon::now()->toDateString()));
        $billingCutOff = Carbon::parse($request->input('billing_cutoff', Carbon::now()->toDateString()));
        $paymentCutOff = Carbon::parse($request->input('payment_cutoff', Carbon::now()->toDateString()));
        $disconDate = Carbon::parse($request->input('discon_date', Carbon::now()->toDateString()));

        // Parse bill month if provided
        $billMonthStart = null;
        $billMonthEnd = null;
        if ($billMonth) {
            if (strpos($billMonth, '-') !== false) {
                $parts = explode('-', $billMonth);
                if (strlen($parts[0]) == 2) {
                    // MM-YYYY format
                    $billMonthStart = Carbon::createFromFormat('m-Y', $billMonth)->startOfMonth();
                    $billMonthEnd = $billMonthStart->copy()->endOfMonth();
                } else {
                    // YYYY-MM format
                    $billMonthStart = Carbon::createFromFormat('Y-m', $billMonth)->startOfMonth();
                    $billMonthEnd = $billMonthStart->copy()->endOfMonth();
                }
            }
        }

        // Get all consumer accounts with their zone info for filtering
        $consumerQuery = DB::table(mr_col('consumer_zone as cz'))
            ->select(
                'cz.id as consumer_zone_id',
                'cz.account_no',
                'cz.account_name',
                'cz.zone_code',
                'cz.category_code',
                'cz.address',
                'cz.sequence',
                'cz.status_code'
            )
            ->whereNotNull(mr_col('cz.account_no'));

        // Apply filters
        if ($zone && $zone !== 'All Zones') {
            $consumerQuery->where(mr_col('cz.zone_code'), $zone);
        }

        if ($status && $status !== '') {
            $statusMap = [
                'A - Active' => ['A', 'ACTIVE', 'Active', 'active'],
                'P - Pending' => ['P', 'PENDING', 'Pending', 'pending'],
                'X - Disconnected' => ['X', 'DISCONNECTED', 'Disconnected', 'disconnected', 'D'],
            ];
            if (isset($statusMap[$status])) {
                $consumerQuery->whereIn(mr_col('cz.status_code'), $statusMap[$status]);
            } else {
                $consumerQuery->where(mr_col('cz.status_code'), $status);
            }
        }

        $consumers = $consumerQuery->get();
        
        // Get all account numbers for bulk query
        $accountNumbers = $consumers->pluck('account_no')->filter()->toArray();
        
        if (empty($accountNumbers)) {
            return view('reports.system-report.consumers-for-disconnection', [
                'zones' => $zones,
                'selectedZone' => $zone,
                'billMonth' => $billMonth,
                'status' => $status,
                'asOf' => $asOf,
                'billingCutOff' => $billingCutOff,
                'paymentCutOff' => $paymentCutOff,
                'disconDate' => $disconDate,
                'consumers' => [],
                'totalDue' => 0,
                'totalConsumers' => 0,
            ]);
        }

        // Get consumers with passed disconnection dates from meter_reading_schedules
        $today = $asOf ?? Carbon::today();
        
        // Query schedules that have passed disconnection date
        $schedulesQuery = DB::table(mr_col('meter_reading_schedules as mrs'))
            ->join(mr_col('consumer_zone as cz'), mr_col('mrs.consumer_zone_id'), '=', mr_col('cz.id'))
            ->where(mr_col('mrs.disconnection_date'), '<=', $today)
            ->whereNotNull(mr_col('mrs.disconnection_date'))
            ->select('cz.account_no')
            ->distinct();

        if ($zone && $zone !== 'All Zones') {
            $schedulesQuery->where(mr_col('cz.zone_code'), $zone);
        }

        $eligibleAccountNos = $schedulesQuery->pluck('account_no')->unique()->toArray();
        
        if (empty($eligibleAccountNos)) {
            return view('reports.system-report.consumers-for-disconnection', [
                'zones' => $zones,
                'selectedZone' => $zone,
                'billMonth' => $billMonth,
                'status' => $status,
                'asOf' => $asOf,
                'billingCutOff' => $billingCutOff,
                'paymentCutOff' => $paymentCutOff,
                'disconDate' => $disconDate,
                'consumers' => [],
                'totalDue' => 0,
                'totalConsumers' => 0,
            ]);
        }

        // Filter consumers to only those with passed disconnection dates
        $consumers = $consumers->filter(function($consumer) use ($eligibleAccountNos) {
            return in_array($consumer->account_no, $eligibleAccountNos);
        });

        // BULK QUERY: Get last payments for all accounts at once (join with consumer_zone to get account_no)
        // Use proper date ordering instead of MAX() to get the most recent payment
        // Get the most recent payment for each account by ordering by date DESC
        $lastPaymentsQuery = DB::table(mr_col('consumer_ledgers as cl'))
            ->join(mr_col('consumer_zone as cz'), mr_col('cl.consumer_zone_id'), '=', mr_col('cz.id'))
            ->whereIn(mr_col('cz.account_no'), $eligibleAccountNos)
            ->where(mr_col('cl.trans'), 'PAYMENT')
            ->whereNotNull(mr_col('cl.date'))
            ->where(mr_col('cl.date'), '!=', '')
            ->select('cz.account_no', 'cl.date', 'cl.id')
            ->orderBy(mr_col('cz.account_no'))
            ->orderByRaw('CAST(cl.date AS DATE) DESC')
            ->orderBy(mr_col('cl.id'), 'DESC');
        
        // Group by account and get the first (most recent) payment for each
        $lastPayments = [];
        $groupedPayments = $lastPaymentsQuery->get()->groupBy(mr_col('account_no'));
        
        foreach ($groupedPayments as $accountNo => $payments) {
            $mostRecent = $payments->first();
            if ($mostRecent && $mostRecent->date) {
                $lastPayments[$accountNo] = $mostRecent->date;
            }
        }

        // Get current balances using ConsumerLedgerController method
        $ledgerController = new \App\Http\Controllers\ConsumerLedgerController();
        
        // Get disconnection dates from schedules (account_no lives on consumer_zone, not mrs)
        $disconnectionSchedules = DB::table(mr_col('meter_reading_schedules as mrs'))
            ->join(mr_col('consumer_zone as cz'), mr_col('mrs.consumer_zone_id'), '=', mr_col('cz.id'))
            ->whereIn(mr_col('cz.account_no'), $eligibleAccountNos)
            ->where(mr_col('mrs.disconnection_date'), '<=', $today)
            ->whereNotNull(mr_col('mrs.disconnection_date'))
            ->select(
                'mrs.id as schedule_id',
                'cz.account_no as account_number',
                'mrs.disconnection_date',
                'mrs.due_date',
                'mrs.bill_month',
                'mrs.current_billing',
                'mrs.arrears',
                'mrs.total_amount'
            )
            ->orderBy(mr_col('cz.account_no'))
            ->orderBy(mr_col('mrs.disconnection_date'), 'desc')
            ->get()
            ->groupBy(mr_col('account_number'));
        
        // Get all payments for eligible accounts to check against schedules
        // This will be used to check if payments were made before disconnection dates
        $allPayments = DB::table(mr_col('consumer_ledgers as cl'))
            ->join(mr_col('consumer_zone as cz'), mr_col('cl.consumer_zone_id'), '=', mr_col('cz.id'))
            ->whereIn(mr_col('cz.account_no'), $eligibleAccountNos)
            ->where(mr_col('cl.trans'), 'PAYMENT')
            ->select('cz.account_no', 'cl.credit', 'cl.date', 'cl.schedule_id')
            ->orderBy(mr_col('cz.account_no'))
            ->orderBy(mr_col('cl.date'), 'desc')
            ->get()
            ->groupBy(mr_col('account_no'));

        // Get latest billing info for each account (join with consumer_zone to get account_no)
        $latestBillings = DB::table(mr_col('consumer_ledgers as cl'))
            ->join(mr_col('consumer_zone as cz'), mr_col('cl.consumer_zone_id'), '=', mr_col('cz.id'))
            ->whereIn(mr_col('cz.account_no'), $eligibleAccountNos)
            ->whereIn(mr_col('cl.trans'), ['BILL', 'BILLING'])
            ->select('cz.account_no', 'cl.debit', 'cl.billamount', 'cl.balance', 'cl.due_date', 'cl.date')
            ->orderBy(mr_col('cz.account_no'))
            ->orderBy(mr_col('cl.date'), 'desc')
            ->get()
            ->groupBy(mr_col('account_no'))
            ->map(function($group) {
                return $group->first(); // Get most recent billing
            });

        $consumersForDisconnection = [];

        foreach ($consumers as $consumer) {
            $accountNumber = $consumer->account_no;
            
            // Get schedules for this account
            $accountSchedules = $disconnectionSchedules->get($accountNumber, collect());

            if ($accountSchedules->isEmpty()) {
                continue;
            }

            // Get all payments for this account
            $accountPayments = $allPayments->get($accountNumber, collect());
            
            // Check if ALL schedules for this account have been paid before disconnection date
            $allSchedulesPaid = true;
            $unpaidSchedules = [];
            
            foreach ($accountSchedules as $schedule) {
                $scheduleId = $schedule->schedule_id;
                $disconDate = Carbon::parse($schedule->disconnection_date);
                $billAmount = (float)($schedule->total_amount ?? $schedule->current_billing ?? 0);
                $billMonth = Carbon::parse($schedule->bill_month);
                
                // Check if there's a payment made before disconnection date for this bill month
                $hasPayment = false;
                
                foreach ($accountPayments as $payment) {
                    $paymentDate = Carbon::parse($payment->date);
                    
                    // Payment must be before or on disconnection date
                    if ($paymentDate->greaterThan($disconDate)) {
                        continue;
                    }
                    
                    // Check if payment is for this schedule (by schedule_id) OR matches the bill month
                    $isForThisSchedule = ($payment->schedule_id == $scheduleId) ||
                                         ($paymentDate->year == $billMonth->year && 
                                          $paymentDate->month == $billMonth->month);
                    
                    if ($isForThisSchedule) {
                        // Check if payment amount covers the bill (allow 10% tolerance for rounding)
                        $paymentAmount = (float)($payment->credit ?? 0);
                        if ($paymentAmount >= ($billAmount * 0.9)) {
                            $hasPayment = true;
                    break;
                        }
                    }
                }
                
                if (!$hasPayment) {
                    $allSchedulesPaid = false;
                    $unpaidSchedules[] = $schedule;
                }
            }
            
            // Skip if all schedules have been paid before disconnection date
            if ($allSchedulesPaid) {
                continue;
            }
            
            // Get current balance using the same method as ledger view
            try {
                $request = new \Illuminate\Http\Request();
                $request->merge([
                    'account_no' => $accountNumber,
                    'year' => ''
                ]);
                $ledgerResponse = $ledgerController->getLedger($request);
                $ledgerData = json_decode($ledgerResponse->getContent(), true);
                $currentBalance = isset($ledgerData['summary']['balance']) ? (float)$ledgerData['summary']['balance'] : 0;
            } catch (\Exception $e) {
                // Fallback: get latest balance from consumer_ledger (join with consumer_zone)
                $latestLedger = DB::table(mr_col('consumer_ledgers as cl'))
                    ->join(mr_col('consumer_zone as cz'), mr_col('cl.consumer_zone_id'), '=', mr_col('cz.id'))
                    ->where(mr_col('cz.account_no'), $accountNumber)
                    ->select('cl.balance')
                    ->orderBy(mr_col('cl.date'), 'desc')
                    ->orderBy(mr_col('cl.id'), 'desc')
                    ->first();
                $currentBalance = $latestLedger ? (float)($latestLedger->balance ?? 0) : 0;
            }
            
            // Only include if they haven't paid (balance > 0)
            if ($currentBalance <= 0) {
                continue;
            }

            // Get disconnection date info from unpaid schedules
            $earliestDisconDate = collect($unpaidSchedules)->min(function($s) {
                return $s->disconnection_date;
            });
            $latestSchedule = collect($unpaidSchedules)->first();
            
            // Get latest billing info
            $latestBilling = $latestBillings->get($accountNumber);
            
            // Calculate totals
            $latestBillAmount = $latestBilling ? (float)($latestBilling->debit ?? $latestBilling->billamount ?? 0) : 0;
                $totalCurrentBill = $latestBillAmount;
            $totalArrears = max(0, $currentBalance - $latestBillAmount);
            $totalDue = $currentBalance;

            // Get last payment date
            $lastPaymentDate = 'Never';
            if (isset($lastPayments[$accountNumber]) && $lastPayments[$accountNumber]) {
                try {
                    $paymentDate = $lastPayments[$accountNumber];
                    // Handle different date formats
                    if (is_string($paymentDate)) {
                        $lastPaymentDate = Carbon::parse($paymentDate)->format('m/d/Y');
                    } else {
                        $lastPaymentDate = Carbon::parse($paymentDate)->format('m/d/Y');
                    }
                } catch (\Exception $e) {
                    // If parsing fails, try to get it directly from database
                    $recentPayment = DB::table(mr_col('consumer_ledgers as cl'))
                        ->join(mr_col('consumer_zone as cz'), mr_col('cl.consumer_zone_id'), '=', mr_col('cz.id'))
                        ->where(mr_col('cz.account_no'), $accountNumber)
                        ->where(mr_col('cl.trans'), 'PAYMENT')
                        ->whereNotNull(mr_col('cl.date'))
                        ->where(mr_col('cl.date'), '!=', '')
                        ->select('cl.date')
                        ->orderByRaw('CAST(cl.date AS DATE) DESC')
                        ->orderBy(mr_col('cl.id'), 'DESC')
                        ->first();
                    
                    if ($recentPayment && $recentPayment->date) {
                        try {
                            $lastPaymentDate = Carbon::parse($recentPayment->date)->format('m/d/Y');
                        } catch (\Exception $e2) {
                            $lastPaymentDate = 'Never';
                        }
                    }
                }
            }

            // Format disconnection date
            $disconDateFormatted = $earliestDisconDate 
                ? Carbon::parse($earliestDisconDate)->format('m/d/Y') 
                : $disconDate->format('m/d/Y');

            // Generate accurate remarks based on unpaid schedules and disconnection dates
            $remarks = '';
            $unpaidBillsCount = 0; // Initialize to avoid undefined variable
            
            // Count unpaid schedules (schedules with passed disconnection dates that weren't paid)
            $unpaidSchedulesCount = count($unpaidSchedules);
            
            if ($unpaidSchedulesCount > 0) {
                // Get the oldest unpaid schedule to show how long overdue
                $oldestUnpaidSchedule = collect($unpaidSchedules)->sortBy(function($schedule) {
                    return $schedule->disconnection_date;
                })->first();
                
                if ($oldestUnpaidSchedule && $oldestUnpaidSchedule->disconnection_date) {
                    $oldestDisconDate = Carbon::parse($oldestUnpaidSchedule->disconnection_date);
                    $daysOverdue = $today->diffInDays($oldestDisconDate);
                } else {
                    $daysOverdue = 0;
                }
                
                // Count actual unpaid billing months from ledger
                $unpaidBillsCount = DB::table(mr_col('consumer_ledgers as cl'))
                    ->join(mr_col('consumer_zone as cz'), mr_col('cl.consumer_zone_id'), '=', mr_col('cz.id'))
                    ->where(mr_col('cz.account_no'), $accountNumber)
                    ->whereIn(mr_col('cl.trans'), ['BILL', 'BILLING'])
                    ->where(mr_col('cl.due_date'), '<', $today)
                    ->where(function($q) {
                        $q->whereRaw('(cl.debit - COALESCE(cl.credit, 0)) > 0')
                          ->orWhere(mr_col('cl.balance'), '>', 0);
                    })
                    ->count();
                
                // Build detailed remarks
                if ($unpaidBillsCount > 0) {
                    $remarks = $unpaidBillsCount . ' month(s) unpaid';
                    
                    // Add disconnection date info if available
                    if ($daysOverdue > 0) {
                        if ($daysOverdue >= 30) {
                            $monthsOverdue = floor($daysOverdue / 30);
                            $remarks .= ', ' . $monthsOverdue . ' month(s) past disconnection date';
                        } else {
                            $remarks .= ', ' . $daysOverdue . ' day(s) past disconnection date';
                        }
                    }
                    
                    // Add schedule count if multiple
                    if ($unpaidSchedulesCount > 1) {
                        $remarks .= ' (' . $unpaidSchedulesCount . ' unpaid schedule(s))';
                    }
                } else {
                    // No unpaid bills but disconnection date passed
                    if ($daysOverdue > 0) {
                        if ($daysOverdue >= 30) {
                            $monthsOverdue = floor($daysOverdue / 30);
                            $remarks = $monthsOverdue . ' month(s) past disconnection date';
                        } else {
                            $remarks = $daysOverdue . ' day(s) past disconnection date';
                        }
                    } else {
                        $remarks = 'Disconnection date passed';
                    }
                }
            } else {
                // Fallback: count unpaid bills from ledger
                $unpaidBillsCount = DB::table(mr_col('consumer_ledgers as cl'))
                    ->join(mr_col('consumer_zone as cz'), mr_col('cl.consumer_zone_id'), '=', mr_col('cz.id'))
                    ->where(mr_col('cz.account_no'), $accountNumber)
                    ->whereIn(mr_col('cl.trans'), ['BILL', 'BILLING'])
                    ->where(mr_col('cl.due_date'), '<', $today)
                    ->where(function($q) {
                        $q->whereRaw('(cl.debit - COALESCE(cl.credit, 0)) > 0')
                          ->orWhere(mr_col('cl.balance'), '>', 0);
                    })
                    ->count();
                
                $remarks = $unpaidBillsCount > 0 
                    ? $unpaidBillsCount . ' month(s) unpaid' 
                    : 'Disconnection date passed';
            }

                $consumersForDisconnection[] = [
                    'zone' => $consumer->zone_code ?? '',
                    'sequence' => $consumer->sequence ?? 0,
                    'account_number' => $accountNumber,
                    'account_name' => $consumer->account_name ?? '',
                    'address' => $consumer->address ?? '',
                    'status' => $consumer->status_code ?? 'A',
                    'category' => $consumer->category_code ?? '',
                    'current_billing' => round($totalCurrentBill, 2),
                    'arrears' => round($totalArrears, 2),
                    'total_due' => round($totalDue, 2),
                    'last_payment' => $lastPaymentDate,
                'discon_date' => $disconDateFormatted,
                    'remarks' => $remarks,
                'unpaid_months' => $unpaidBillsCount ?? 0,
                ];
        }

        // Sort by zone, then sequence
        usort($consumersForDisconnection, function($a, $b) {
            if ($a['zone'] != $b['zone']) {
                return strcmp($a['zone'], $b['zone']);
            }
            return $a['sequence'] - $b['sequence'];
        });

        // Calculate totals
        $totalDue = array_sum(array_column($consumersForDisconnection, 'total_due'));
        $totalConsumers = count($consumersForDisconnection);

        return view('reports.system-report.consumers-for-disconnection', [
            'zones' => $zones,
            'selectedZone' => $zone,
            'billMonth' => $billMonth,
            'status' => $status,
            'asOf' => $asOf,
            'billingCutOff' => $billingCutOff,
            'paymentCutOff' => $paymentCutOff,
            'disconDate' => $disconDate,
            'consumers' => $consumersForDisconnection,
            'totalDue' => $totalDue,
            'totalConsumers' => $totalConsumers,
        ]);
    }

    /**
     * Collection Report - Get payment/collection data from downloaded_readings
     */
    public function collectionReport(Request $request)
    {
        // Get filter parameters
        $dateFrom = $request->input('date_from', Carbon::now()->format('Y-m-d'));
        $dateTo = $request->input('date_to', Carbon::now()->format('Y-m-d'));
        $zone = $request->input('zone', '');
        $collector = $request->input('collector', '');
        $paymentType = $request->input('payment_type', '');
        $status = $request->input('status', '');

        // Get available zones from consumer_zone
        $zones = DB::table(mr_col('consumer_zone'))
            ->select('zone_code')
            ->whereNotNull(mr_col('zone_code'))
            ->distinct()
            ->orderBy(mr_col('zone_code'))
            ->pluck('zone_code')
            ->toArray();

        // Get available collectors from consumer_payments (created_by field)
        $collectors = DB::table(mr_col('consumer_payments'))
            ->select('created_by')
            ->whereNotNull(mr_col('created_by'))
            ->where(mr_col('created_by'), '!=', '')
            ->distinct()
            ->orderBy(mr_col('created_by'))
            ->pluck('created_by')
            ->toArray();

        // Build query for payments from consumer_payments table
        $query = DB::table(mr_col('consumer_payments as cp'))
            ->leftJoin(mr_col('downloaded_readings as dr'), mr_col('cp.reading_id'), '=', mr_col('dr.id'))
            ->leftJoin(mr_col('meter_reading_schedules as mrs'), mr_col('dr.schedule_id'), '=', mr_col('mrs.id'))
            ->leftJoin(mr_col('consumer_zone as cz'), mr_col('cp.consumer_zone_id'), '=', mr_col('cz.id'))
            ->leftJoin(mr_col('lro_ledger as ll'), mr_col('cp.lro_ledger_id'), '=', mr_col('ll.id'))
            ->where(function ($q) {
                $q->where(mr_col('cp.payment_amount'), '>', 0)
                  ->orWhere(mr_col('cp.remarks'), 'like', 'Cancelled OR#%');
            })
            ->select(
                'cp.id',
                'cp.or_number',
                DB::raw('COALESCE(cp.paid_at, cp.created_at) as paid_date'),
                'cz.account_no as account_number',
                DB::raw('COALESCE(cz.account_name, ll.account_name) as account_name'),
                'cz.zone_code as zone',
                DB::raw('DATE_FORMAT(COALESCE(cp.paid_at, cp.created_at), "%m/%Y") as bill_month'),
                'cp.payment_amount',
                'cp.senior_citizen_discount',
                'cp.current_billing',
                'cp.current_penalty',
                'cp.mr_arrears',
                'cp.current_arrears',
                'cp.prio_years',
                'cp.advances',
                'cp.remarks',
                'cp.payment_method',
                'cp.created_by as collector',
                DB::raw('CASE
                    WHEN cp.remarks LIKE "Cancelled OR#%" THEN "cancelled"
                    WHEN cp.paid_at IS NOT NULL THEN "paid"
                    WHEN dr.status = "paid" THEN "paid"
                    ELSE "pending"
                END as status')
            );

        // Apply date filter
        if ($dateFrom) {
            $query->where(function($q) use ($dateFrom) {
                $q->whereDate(mr_col('cp.paid_at'), '>=', Carbon::parse($dateFrom)->format('Y-m-d'))
                  ->orWhere(function($q2) use ($dateFrom) {
                      $q2->whereNull(mr_col('cp.paid_at'))
                         ->whereDate(mr_col('cp.created_at'), '>=', Carbon::parse($dateFrom)->format('Y-m-d'));
                  });
            });
        }
        if ($dateTo) {
            $query->where(function($q) use ($dateTo) {
                $q->whereDate(mr_col('cp.paid_at'), '<=', Carbon::parse($dateTo)->format('Y-m-d'))
                  ->orWhere(function($q2) use ($dateTo) {
                      $q2->whereNull(mr_col('cp.paid_at'))
                         ->whereDate(mr_col('cp.created_at'), '<=', Carbon::parse($dateTo)->format('Y-m-d'));
                  });
            });
        }

        // Apply zone filter
        if ($zone && $zone !== '') {
            ConsumerZone::applyZoneCodeConstraint($query, $zone, 'cz.zone_code');
        }

        // Apply collector filter
        if ($collector && $collector !== '') {
            $query->where(mr_col('cp.created_by'), $collector);
        }

        // Apply payment type filter
        if ($paymentType && $paymentType !== '') {
            $query->where(mr_col('cp.payment_method'), $paymentType);
        }
        
        // Apply status filter
        if ($status && $status !== '') {
            if ($status === 'paid') {
                $query->where(function($q) {
                    $q->whereNotNull(mr_col('cp.paid_at'))
                      ->orWhere(mr_col('dr.status'), 'paid');
                });
            } elseif ($status === 'pending') {
                $query->whereNull(mr_col('cp.paid_at'))
                      ->where(function ($q) {
                         $q->whereNull(mr_col('cp.remarks'))
                           ->orWhere(mr_col('cp.remarks'), 'not like', 'Cancelled OR#%');
                     })
                      ->where(function($q) {
                          $q->whereNull(mr_col('dr.status'))
                            ->orWhere(mr_col('dr.status'), '!=', 'paid');
                      });
            } elseif ($status === 'cancelled') {
                $query->where(function ($q) {
                    $q->where(mr_col('dr.status'), 'cancelled')
                      ->orWhere(mr_col('cp.remarks'), 'like', 'Cancelled OR#%');
                });
            }
        }
        // Get all records
        // Get all records – order by OR number lowest to highest (numeric then string)
        $records = $query->orderByRaw('CAST(cp.or_number AS UNSIGNED) ASC')
            ->orderBy(mr_col('cp.or_number'), 'asc')
            ->get();

        // Service Rev. (648): LRO sundry CM rows in lro_ledger keyed by OR number
        $serviceRevByOr = SundryLedgerRemarks::serviceRevTotalsByOr(
            $records->pluck('or_number')->unique()->filter()->values()
        );

        // Format records for display
        $detailRecords = $records->map(function ($record) {
            $paidDate = $record->paid_date ? Carbon::parse($record->paid_date) : null;
            
            return [
                'or_number' => $record->or_number ?? 'N/A',
                'date' => $paidDate ? $paidDate->format('m/d/Y') : 'N/A',
                'account_number' => $record->account_number ?? '',
                'account_name' => $record->account_name ?? '',
                'zone' => $record->zone ?? '',
                'bill_month' => $record->bill_month ?? 'N/A',
                'amount' => '₱ ' . number_format((float)($record->payment_amount ?? 0), 2),
                'advances' => (float) ($record->advances ?? 0),
                'remarks' => (string) ($record->remarks ?? ''),
                'payment_type' => $record->payment_method ? ucfirst($record->payment_method) : '',
                'collector' => $record->collector ?? 'N/A',
                'status' => ucfirst($record->status ?? 'pending'),
            ];
        });

        // Calculate totals
        $totalAmount = $records->sum(function ($record) {
            return (float)($record->payment_amount ?? 0);
        });
        $totalTransactions = $records->count();

        // Summary by Collector
        $summaryByCollector = $records->groupBy(mr_col('collector'))->map(function ($items, $collectorName) {
            return [
                'collector' => $collectorName ?? 'Unknown',
                'transactions' => $items->count(),
                'total_amount' => $items->sum(function ($item) {
                    return (float)($item->payment_amount ?? 0);
                }),
            ];
        })->sortBy(mr_col('collector'))->values();

        // Summary by Zone
        $summaryByZone = $records->groupBy(mr_col('zone'))->map(function ($items, $zoneCode) {
            return [
                'zone' => $zoneCode ?? 'Unknown',
                'transactions' => $items->count(),
                'total_amount' => $items->sum(function ($item) {
                    return (float)($item->payment_amount ?? 0);
                }),
            ];
        })->sortBy(mr_col('zone'))->values();

        // Summary by Payment Type
        $summaryByPaymentType = $records->groupBy(mr_col('payment_method'))->map(function ($items, $paymentMethod) {
            return [
                'payment_type' => ucfirst($paymentMethod ?? 'cash'),
                'transactions' => $items->count(),
                'total_amount' => $items->sum(function ($item) {
                    return (float)($item->payment_amount ?? 0);
                }),
            ];
        })->sortBy(mr_col('payment_type'))->values();

        // Daily Summary
        $dailySummary = $records->groupBy(function ($record) {
            return $record->paid_date ? Carbon::parse($record->paid_date)->format('Y-m-d') : 'Unknown';
        })->map(function ($items, $date) {
            return [
                'date' => $date !== 'Unknown' ? Carbon::parse($date)->format('m/d/Y') : 'Unknown',
                'transactions' => $items->count(),
                'total_amount' => $items->sum(function ($item) {
                    return (float)($item->payment_amount ?? 0);
                }),
            ];
        })->sortByDesc(function ($item, $key) {
            return $key;
        })->values();

        return view('reports.system-report.collection-report', [
            'zones' => $zones,
            'collectors' => $collectors,
            'dateFrom' => $dateFrom,
            'dateTo' => $dateTo,
            'selectedZone' => $zone,
            'selectedCollector' => $collector,
            'selectedPaymentType' => $paymentType,
            'selectedStatus' => $status,
            'detailRecords' => $detailRecords,
            'serviceRevByOr' => $serviceRevByOr,
            'totalAmount' => $totalAmount,
            'totalTransactions' => $totalTransactions,
            'summaryByCollector' => $summaryByCollector,
            'summaryByZone' => $summaryByZone,
            'summaryByPaymentType' => $summaryByPaymentType,
            'dailySummary' => $dailySummary,
        ]);
    }

    /**
     * Export Collection Report to Excel using same filters and data as the on-screen report.
     */
    public function exportCollectionReport(Request $request)
    {
        // Reuse the same filters as collectionReport
        $dateFrom = $request->input('date_from', Carbon::now()->startOfMonth()->format('Y-m-d'));
        $dateTo   = $request->input('date_to', Carbon::now()->format('Y-m-d'));
        $zone     = $request->input('zone', '');
        $collector = $request->input('collector', '');
        $paymentType = $request->input('payment_type', '');
        $status   = $request->input('status', '');

        // Build the same base query as collectionReport
        $query = DB::table(mr_col('consumer_payments as cp'))
            ->leftJoin(mr_col('downloaded_readings as dr'), mr_col('cp.reading_id'), '=', mr_col('dr.id'))
            ->leftJoin(mr_col('meter_reading_schedules as mrs'), mr_col('dr.schedule_id'), '=', mr_col('mrs.id'))
            ->leftJoin(mr_col('consumer_zone as cz'), mr_col('cp.consumer_zone_id'), '=', mr_col('cz.id'))
            ->leftJoin(mr_col('lro_ledger as ll'), mr_col('cp.lro_ledger_id'), '=', mr_col('ll.id'))
            ->where(function ($q) {
                $q->where(mr_col('cp.payment_amount'), '>', 0)
                  ->orWhere(mr_col('cp.remarks'), 'like', 'Cancelled OR#%');
            })
            ->select(
                'cp.id',
                'cp.or_number',
                DB::raw('COALESCE(cp.paid_at, cp.created_at) as paid_date'),
                'cz.account_no as account_number',
                DB::raw('COALESCE(cz.account_name, ll.account_name) as account_name'),
                'cz.zone_code as zone',
                DB::raw('DATE_FORMAT(COALESCE(cp.paid_at, cp.created_at), "%m/%Y") as bill_month'),
                'cp.payment_amount',
                'cp.senior_citizen_discount',
                'cp.current_billing',
                'cp.current_penalty',
                'cp.mr_arrears',
                'cp.current_arrears',
                'cp.prio_years',
                'cp.payment_method',
                'cp.created_by as collector',
                DB::raw('CASE 
                    WHEN cp.remarks LIKE "Cancelled OR#%" THEN "cancelled"
                    WHEN cp.paid_at IS NOT NULL THEN "paid"
                    WHEN dr.status = "paid" THEN "paid"
                    ELSE "pending"
                END as status')
            );

        // Date filter (same logic as collectionReport)
        if ($dateFrom) {
            $query->where(function ($q) use ($dateFrom) {
                $q->whereDate(mr_col('cp.paid_at'), '>=', Carbon::parse($dateFrom)->format('Y-m-d'))
                  ->orWhere(function ($q2) use ($dateFrom) {
                      $q2->whereNull(mr_col('cp.paid_at'))
                         ->whereDate(mr_col('cp.created_at'), '>=', Carbon::parse($dateFrom)->format('Y-m-d'));
                  });
            });
        }
        if ($dateTo) {
            $query->where(function ($q) use ($dateTo) {
                $q->whereDate(mr_col('cp.paid_at'), '<=', Carbon::parse($dateTo)->format('Y-m-d'))
                  ->orWhere(function ($q2) use ($dateTo) {
                      $q2->whereNull(mr_col('cp.paid_at'))
                         ->whereDate(mr_col('cp.created_at'), '<=', Carbon::parse($dateTo)->format('Y-m-d'));
                  });
            });
        }

        // Zone filter
        if ($zone && $zone !== '') {
            ConsumerZone::applyZoneCodeConstraint($query, $zone, 'cz.zone_code');
        }

        // Collector filter
        if ($collector && $collector !== '') {
            $query->where(mr_col('cp.created_by'), $collector);
        }

        // Payment type filter
        if ($paymentType && $paymentType !== '') {
            $query->where(mr_col('cp.payment_method'), $paymentType);
        }

        // Status filter
        if ($status && $status !== '') {
            if ($status === 'paid') {
                $query->where(function ($q) {
                    $q->whereNotNull(mr_col('cp.paid_at'))
                      ->orWhere(mr_col('dr.status'), 'paid');
                });
            } elseif ($status === 'pending') {
                $query->whereNull(mr_col('cp.paid_at'))
                      ->where(function ($q) {
                          $q->whereNull(mr_col('cp.remarks'))
                            ->orWhere(mr_col('cp.remarks'), 'not like', 'Cancelled OR#%');
                      })
                      ->where(function ($q) {
                          $q->whereNull(mr_col('dr.status'))
                            ->orWhere(mr_col('dr.status'), '!=', 'paid');
                      });
            } elseif ($status === 'cancelled') {
                $query->where(function ($q) {
                    $q->where(mr_col('dr.status'), 'cancelled')
                      ->orWhere(mr_col('cp.remarks'), 'like', 'Cancelled OR#%');
                });
            }
        }

        $records = $query
            ->orderByRaw('CAST(cp.or_number AS UNSIGNED) ASC')
            ->orderBy(mr_col('cp.or_number'), 'asc')
            ->get();

        if ($records->isEmpty()) {
            return redirect()
                ->back()
                ->with('error', 'No collection records found for the selected criteria to export.');
        }

        // Map to flat rows matching the Detail tab columns
        $rows = $records->map(function ($record, $index) {
            $paidDate = $record->paid_date ? Carbon::parse($record->paid_date) : null;
            return [
                '#'             => $index + 1,
                'OR Number'     => $record->or_number ?? 'N/A',
                'Date'          => $paidDate ? $paidDate->format('m/d/Y') : 'N/A',
                'Account No'    => $record->account_number ?? '',
                'Account Name'  => $record->account_name ?? '',
                'Zone'          => $record->zone ?? '',
                'Bill Month'    => $record->bill_month ?? 'N/A',
                'Amount'        => round((float)($record->payment_amount ?? 0), 2),
                'Payment Type'  => $record->payment_method ? ucfirst($record->payment_method) : '',
                'Collector'     => $record->collector ?? 'N/A',
                'Status'        => ucfirst($record->status ?? 'pending'),
            ];
        });

        // Filename with date range
        $fromLabel = Carbon::parse($dateFrom)->format('Ymd');
        $toLabel   = Carbon::parse($dateTo)->format('Ymd');
        $zoneText  = $zone ? "Zone-{$zone}" : "All-Zones";
        $filename  = "Collection-Report-{$zoneText}-{$fromLabel}-to-{$toLabel}-" . Carbon::now()->format('YmdHis') . ".xlsx";

        if (class_exists(\Maatwebsite\Excel\Facades\Excel::class)) {
            return \Maatwebsite\Excel\Facades\Excel::download(
                new class($rows) implements
                    \Maatwebsite\Excel\Concerns\FromCollection,
                    \Maatwebsite\Excel\Concerns\WithHeadings,
                    \Maatwebsite\Excel\Concerns\WithTitle {
                    protected $data;

                    public function __construct($data)
                    {
                        $this->data = collect($data);
                    }

                    public function collection()
                    {
                        return $this->data;
                    }

                    public function headings(): array
                    {
                        $first = $this->data->first();
                        return $first ? array_keys($first) : [];
                    }

                    public function title(): string
                    {
                        return 'Collection Report';
                    }
                },
                $filename
            );
        }

        return redirect()
            ->back()
            ->with('error', 'Excel export is not available. Laravel Excel package is missing.');
    }
    
    /**
     * FIFO AR aging: one row per account with bucket columns and total_balance (same logic as AR Aging Summary).
     *
     * BILLING/PENALTY: CURRENT until due date; on/after due → _30 (billing + penalty added),
     * then _60, _90, _OVER90 by due month.
     * Include a charge if it was posted by the cutoff (txtime or date) or its due date is on/before the cutoff,
     * so a bill dated after cutoff but already on the ledger is not dropped.
     * DM prio_years: always PREV YEAR.
     * First DM per account (system opening): remainder always _OVER90.
     * Later DMs: remainder ages from the date entered (same month = CURRENT, then _30/_60/_90/_OVER90).
     * PAYMENT/CM apply FIFO: PREV YEAR, then _OVER90, then _90, _60, _30, CURRENT.
     * Overpayment / CM credit is kept on the report as a negative BALANCE (aging buckets 0).
     */
    protected function runArAgingFifoAccountQuery(
        Carbon $asOf,
        Carbon $billingCutOff,
        Carbon $paymentCutOff,
        string $zone = '',
        string $category = '',
        string $status = '',
        ?string $selectedBalanceFilter = null
    ): Collection {
        $selectedBalanceFilter = (string) ($selectedBalanceFilter ?? '');
        $agingFilters = [];
        $agingBindings = [];

        if ($status && $status !== '' && $status !== 'All Status') {
            $statusMap = [
                'A - ACTIVE' => ['A', 'ACTIVE', 'Active', 'active'],
                'P - PENDING' => ['P', 'PENDING', 'Pending', 'pending'],
                'X - DISCONNECTED' => ['X', 'DISCONNECTED', 'Disconnected', 'disconnected', 'D'],
            ];
            if (isset($statusMap[$status])) {
                $placeholders = implode(',', array_fill(0, count($statusMap[$status]), '?'));
                $agingFilters[] = "cz.status_code IN ({$placeholders})";
                foreach ($statusMap[$status] as $statusValue) {
                    $agingBindings[] = $statusValue;
                }
            } else {
                $agingFilters[] = 'cz.status_code = ?';
                $agingBindings[] = $status;
            }
        }
        if ($zone && $zone !== '' && $zone !== 'All Zones') {
            $agingFilters[] = 'cz.zone_code = ?';
            $agingBindings[] = $zone;
        }
        if ($category && $category !== '' && $category !== 'All Categories') {
            $agingFilters[] = 'cz.category_code = ?';
            $agingBindings[] = $category;
        }

        $chargeWhere = '';
        if (! empty($agingFilters)) {
            $chargeWhere = ' AND ' . implode(' AND ', $agingFilters);
        }

        $asOfDate = $asOf->format('Y-m-d');
        $billingCutoffDate = $billingCutOff->format('Y-m-d');
        $paymentCutoffDate = $paymentCutOff->format('Y-m-d');
        // Include a ledger row if it was already posted by the cutoff, even when
        // the bill/penalty date is later than txtime (e.g. bill date 09/24, TxTime 09/04).
        $postedOnOrBefore = 'DATE(LEAST(COALESCE(cl.`date`, DATE(COALESCE(cl.txtime, cl.`date`))), DATE(COALESCE(cl.txtime, cl.`date`)))) <= ?';
        $prioYearsSql = Schema::hasColumn('consumer_ledgers', 'prio_years')
            ? 'GREATEST(COALESCE(cl.prio_years, 0), 0)'
            : '0';

        $agingSql = "
            WITH first_dm AS (
                SELECT consumer_zone_id, id AS first_id
                FROM (
                    SELECT
                        cl.consumer_zone_id,
                        cl.id,
                        ROW_NUMBER() OVER (
                            PARTITION BY cl.consumer_zone_id
                            ORDER BY cl.`date` ASC, cl.id ASC
                        ) AS rn
                    FROM consumer_ledgers cl
                    INNER JOIN consumer_zone cz ON cz.id = cl.consumer_zone_id
                    WHERE UPPER(TRIM(cl.trans)) = 'DM'
                      AND cl.debit > 0
                      {$chargeWhere}
                ) ranked
                WHERE rn = 1
            ),
            charges AS (
                SELECT
                    cl.consumer_zone_id,
                    cz.account_no,
                    UPPER(TRIM(cl.trans)) AS trans,
                    CASE
                        WHEN DATE(COALESCE(cl.due_date, cl.`date`)) > DATE(?) THEN 'current'
                        ELSE ELT(
                            LEAST(
                                PERIOD_DIFF(
                                    DATE_FORMAT(?, '%Y%m'),
                                    DATE_FORMAT(COALESCE(cl.due_date, cl.`date`), '%Y%m')
                                ) + 1,
                                4
                            ),
                            '_30', '_60', '_90', 'over90'
                        )
                    END AS bucket,
                    cl.id,
                    cl.`date` AS trans_date,
                    COALESCE(cl.due_date, cl.`date`) AS aging_date,
                    cl.debit AS amount
                FROM consumer_ledgers cl
                INNER JOIN consumer_zone cz ON cz.id = cl.consumer_zone_id
                WHERE UPPER(TRIM(cl.trans)) IN ('BILLING', 'BILL', 'PENALTY')
                  AND cl.debit > 0
                  AND (
                      {$postedOnOrBefore}
                      OR COALESCE(cl.due_date, cl.`date`) <= ?
                  )
                  {$chargeWhere}

                UNION ALL

                SELECT
                    cl.consumer_zone_id,
                    cz.account_no,
                    'DM' AS trans,
                    'prev_year' AS bucket,
                    cl.id,
                    cl.`date` AS trans_date,
                    cl.`date` AS aging_date,
                    LEAST(cl.debit, {$prioYearsSql}) AS amount
                FROM consumer_ledgers cl
                INNER JOIN consumer_zone cz ON cz.id = cl.consumer_zone_id
                WHERE UPPER(TRIM(cl.trans)) = 'DM'
                  AND cl.debit > 0
                  AND LEAST(cl.debit, {$prioYearsSql}) > 0
                  AND {$postedOnOrBefore}
                  {$chargeWhere}

                UNION ALL

                SELECT
                    cl.consumer_zone_id,
                    cz.account_no,
                    'DM' AS trans,
                    CASE
                        WHEN fd.first_id IS NOT NULL AND cl.id = fd.first_id THEN 'over90'
                        ELSE ELT(
                            LEAST(
                                GREATEST(
                                    PERIOD_DIFF(DATE_FORMAT(?, '%Y%m'), DATE_FORMAT(cl.`date`, '%Y%m')) + 1,
                                    1
                                ),
                                5
                            ),
                            'current', '_30', '_60', '_90', 'over90'
                        )
                    END AS bucket,
                    cl.id,
                    cl.`date` AS trans_date,
                    cl.`date` AS aging_date,
                    GREATEST(0, cl.debit - LEAST(cl.debit, {$prioYearsSql})) AS amount
                FROM consumer_ledgers cl
                INNER JOIN consumer_zone cz ON cz.id = cl.consumer_zone_id
                LEFT JOIN first_dm fd ON fd.consumer_zone_id = cl.consumer_zone_id
                WHERE UPPER(TRIM(cl.trans)) = 'DM'
                  AND cl.debit > 0
                  AND GREATEST(0, cl.debit - LEAST(cl.debit, {$prioYearsSql})) > 0
                  AND {$postedOnOrBefore}
                  {$chargeWhere}
            ),
            payments AS (
                SELECT
                    cl.consumer_zone_id,
                    cz.account_no,
                    SUM(
                        CASE
                            WHEN UPPER(TRIM(cl.trans)) = 'CM'
                                THEN GREATEST(COALESCE(cl.credit, 0), COALESCE(-cl.debit, 0), 0)
                            ELSE GREATEST(COALESCE(cl.credit, 0), 0)
                        END
                    ) AS total_payment
                FROM consumer_ledgers cl
                INNER JOIN consumer_zone cz ON cz.id = cl.consumer_zone_id
                WHERE UPPER(TRIM(cl.trans)) IN ('PAYMENT', 'CM')
                  AND (
                      cl.credit > 0
                      OR (
                          UPPER(TRIM(cl.trans)) = 'CM'
                          AND (COALESCE(cl.credit, 0) <> 0 OR COALESCE(cl.debit, 0) < 0)
                      )
                  )
                  AND {$postedOnOrBefore}
                  {$chargeWhere}
                GROUP BY cl.consumer_zone_id, cz.account_no
            ),
            ordered AS (
                SELECT
                    c.*,
                    COALESCE(
                        SUM(c.amount) OVER (
                            PARTITION BY c.consumer_zone_id
                            ORDER BY
                                CASE c.bucket
                                    WHEN 'prev_year' THEN 0
                                    WHEN 'over90' THEN 1
                                    WHEN '_90' THEN 2
                                    WHEN '_60' THEN 3
                                    WHEN '_30' THEN 4
                                    WHEN 'current' THEN 5
                                    ELSE 6
                                END,
                                c.aging_date,
                                c.trans_date,
                                c.id
                            ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING
                        ),
                        0
                    ) AS prev_total,
                    SUM(c.amount) OVER (
                        PARTITION BY c.consumer_zone_id
                        ORDER BY
                            CASE c.bucket
                                WHEN 'prev_year' THEN 0
                                WHEN 'over90' THEN 1
                                WHEN '_90' THEN 2
                                WHEN '_60' THEN 3
                                WHEN '_30' THEN 4
                                WHEN 'current' THEN 5
                                ELSE 6
                            END,
                            c.aging_date,
                            c.trans_date,
                            c.id
                        ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW
                    ) AS run_total
                FROM charges c
            ),
            unpaid AS (
                SELECT
                    o.consumer_zone_id,
                    o.account_no,
                    o.bucket,
                    GREATEST(
                        0,
                        GREATEST(0, o.run_total - COALESCE(p.total_payment, 0))
                        - GREATEST(0, o.prev_total - COALESCE(p.total_payment, 0))
                    ) AS unpaid_amount
                FROM ordered o
                LEFT JOIN payments p ON p.consumer_zone_id = o.consumer_zone_id
            ),
            aged AS (
                SELECT
                    consumer_zone_id,
                    account_no,
                    ROUND(SUM(CASE WHEN unpaid_amount > 0 AND bucket = 'current' THEN unpaid_amount ELSE 0 END), 2) AS current,
                    ROUND(SUM(CASE WHEN unpaid_amount > 0 AND bucket = '_30' THEN unpaid_amount ELSE 0 END), 2) AS _30,
                    ROUND(SUM(CASE WHEN unpaid_amount > 0 AND bucket = '_60' THEN unpaid_amount ELSE 0 END), 2) AS _60,
                    ROUND(SUM(CASE WHEN unpaid_amount > 0 AND bucket = '_90' THEN unpaid_amount ELSE 0 END), 2) AS _90,
                    ROUND(SUM(CASE WHEN unpaid_amount > 0 AND bucket = 'over90' THEN unpaid_amount ELSE 0 END), 2) AS _over90,
                    ROUND(SUM(CASE WHEN unpaid_amount > 0 AND bucket = 'prev_year' THEN unpaid_amount ELSE 0 END), 2) AS prev_year,
                    ROUND(SUM(unpaid_amount), 2) AS total_balance
                FROM unpaid
                GROUP BY consumer_zone_id, account_no
            ),
            charge_tot AS (
                SELECT
                    consumer_zone_id,
                    MAX(account_no) AS account_no,
                    SUM(amount) AS total_charges
                FROM charges
                GROUP BY consumer_zone_id
            ),
            all_ar AS (
                SELECT
                    COALESCE(ct.consumer_zone_id, p.consumer_zone_id) AS consumer_zone_id,
                    COALESCE(ct.account_no, p.account_no) AS account_no,
                    CASE WHEN ROUND(COALESCE(ct.total_charges, 0) - COALESCE(p.total_payment, 0), 2) < 0
                        THEN 0 ELSE COALESCE(a.current, 0) END AS current,
                    CASE WHEN ROUND(COALESCE(ct.total_charges, 0) - COALESCE(p.total_payment, 0), 2) < 0
                        THEN 0 ELSE COALESCE(a._30, 0) END AS _30,
                    CASE WHEN ROUND(COALESCE(ct.total_charges, 0) - COALESCE(p.total_payment, 0), 2) < 0
                        THEN 0 ELSE COALESCE(a._60, 0) END AS _60,
                    CASE WHEN ROUND(COALESCE(ct.total_charges, 0) - COALESCE(p.total_payment, 0), 2) < 0
                        THEN 0 ELSE COALESCE(a._90, 0) END AS _90,
                    CASE WHEN ROUND(COALESCE(ct.total_charges, 0) - COALESCE(p.total_payment, 0), 2) < 0
                        THEN 0 ELSE COALESCE(a._over90, 0) END AS _over90,
                    CASE WHEN ROUND(COALESCE(ct.total_charges, 0) - COALESCE(p.total_payment, 0), 2) < 0
                        THEN 0 ELSE COALESCE(a.prev_year, 0) END AS prev_year,
                    ROUND(COALESCE(ct.total_charges, 0) - COALESCE(p.total_payment, 0), 2) AS total_balance
                FROM charge_tot ct
                LEFT JOIN payments p ON p.consumer_zone_id = ct.consumer_zone_id
                LEFT JOIN aged a ON a.consumer_zone_id = ct.consumer_zone_id

                UNION ALL

                SELECT
                    p.consumer_zone_id,
                    p.account_no,
                    0 AS current,
                    0 AS _30,
                    0 AS _60,
                    0 AS _90,
                    0 AS _over90,
                    0 AS prev_year,
                    ROUND(0 - p.total_payment, 2) AS total_balance
                FROM payments p
                LEFT JOIN charge_tot ct ON ct.consumer_zone_id = p.consumer_zone_id
                WHERE ct.consumer_zone_id IS NULL
            )
            SELECT
                consumer_zone_id,
                account_no,
                current,
                _30,
                _60,
                _90,
                _over90,
                prev_year,
                total_balance
            FROM all_ar
        ";

        if ($selectedBalanceFilter === 'with_balance') {
            $agingSql .= "    WHERE ABS(total_balance) > 0.009\n";
        }

        $agingSql .= "    ORDER BY account_no\n";

        $queryBindings = array_merge(
            $agingBindings,
            [$asOfDate, $asOfDate, $billingCutoffDate, $billingCutoffDate],
            $agingBindings,
            [$billingCutoffDate],
            $agingBindings,
            [$asOfDate, $billingCutoffDate],
            $agingBindings,
            [$paymentCutoffDate],
            $agingBindings
        );

        return collect(DB::select($agingSql, $queryBindings));
    }

    /**
     * AR Aging Summary - Calculate accounts receivable aging
     */
    public function arAgingSummary(Request $request)
    {
        // Log that method was called
        try {
            Log::info('AR Aging Summary method called', ['time' => now()]);
        } catch (\Throwable $e) {}
        
        $safeDefaults = function () {
            $now = Carbon::now();
            return [
                'zones' => [],
                'categories' => [],
                'status' => '',
                'selectedBalanceFilter' => '',
                'selectedZone' => '',
                'selectedCategory' => '',
                'asOf' => $now,
                'billingCutOff' => $now,
                'paymentCutOff' => $now,
                'detailRecords' => [],
                'totals' => [
                    'current' => 0, '_30' => 0, '_60' => 0, '_90' => 0,
                    '_over90' => 0, 'prev_year' => 0, 'total_balance' => 0,
                ],
                'arSummaryRecap' => [
                    'total_accounts' => 0, 'current' => 0, '_30' => 0, '_60' => 0,
                    '_90' => 0, '_over90' => 0, 'prev_year' => 0, 'total_balance' => 0,
                ],
                'arSummaryZone' => collect(),
                'arSummaryCategory' => collect(),
                'reportError' => 'Report could not be loaded. Please check storage/logs/laravel.log for details.',
            ];
        };

        try {
            // Prevent memory exhaustion on large datasets (700k+ rows)
            @ini_set('memory_limit', '1024M');
            @ini_set('max_execution_time', '300'); // 5 minutes

            $status = $request->input('status', '');
            $selectedBalanceFilter = (string) ($request->input('balance_filter') ?? '');
            $zone = $request->input('zone', '');
            $category = $request->input('category', '');
            try {
                $asOf = Carbon::parse($request->input('as_of', Carbon::now()->format('Y-m-d')));
            } catch (\Exception $e) {
                $asOf = Carbon::now();
            }
            try {
                $billingCutOff = Carbon::parse($request->input('billing_cutoff', Carbon::now()->format('Y-m-d')));
            } catch (\Exception $e) {
                $billingCutOff = Carbon::now();
            }
            try {
                $paymentCutOff = Carbon::parse($request->input('payment_cutoff', Carbon::now()->format('Y-m-d')));
            } catch (\Exception $e) {
                $paymentCutOff = Carbon::now();
            }

            $zones = [];
            $categories = [];
            $detailRecords = [];
            $totals = [
                'current' => 0,
                '_30' => 0,
                '_60' => 0,
                '_90' => 0,
                '_over90' => 0,
                'prev_year' => 0,
                'total_balance' => 0,
            ];
            $arSummaryRecap = [
                'total_accounts' => 0,
                'current' => 0,
                '_30' => 0,
                '_60' => 0,
                '_90' => 0,
                '_over90' => 0,
                'prev_year' => 0,
                'total_balance' => 0,
            ];
            $arSummaryZone = collect();
            $arSummaryCategory = collect();
            $reportError = null;

            try {
        // Get available zones
        $zones = DB::table(mr_col('consumer_zone'))
            ->select('zone_code')
            ->whereNotNull(mr_col('zone_code'))
            ->where(mr_col('zone_code'), '!=', '')
            ->distinct()
            ->orderBy(mr_col('zone_code'))
            ->pluck('zone_code')
            ->toArray();

        // Get available categories
        $categories = DB::table(mr_col('consumer_zone'))
            ->select('category_code')
            ->whereNotNull(mr_col('category_code'))
            ->where(mr_col('category_code'), '!=', '')
            ->distinct()
            ->orderBy(mr_col('category_code'))
            ->pluck('category_code')
            ->toArray();

        // OPTIMIZATION: Only get unpaid bills from last 3 years to avoid loading 700k+ rows
        $threeYearsAgo = Carbon::now()->subYears(3)->startOfYear();
        
        // Get unpaid bills from consumer_ledgers table (optimized with date filter)
        $query = DB::table(mr_col('consumer_ledgers as cl'))
            ->join(mr_col('consumer_zone as cz'), mr_col('cl.consumer_zone_id'), '=', mr_col('cz.id'))
            ->leftJoin(mr_col('meter_reading_schedules as mrs'), mr_col('cl.schedule_id'), '=', mr_col('mrs.id'))
            ->leftJoin(mr_col('downloaded_readings as dr'), mr_col('cl.downloaded_reading_id'), '=', mr_col('dr.id'))
            ->select(
                'cz.zone_code as zone',
                'cz.sequence',
                'cz.account_no as account_number',
                'cz.account_name',
                'cz.status_code',
                'cz.category_code as consumer_category',
                'cz.zone_code as schedule_zone',
                'mrs.id as schedule_id',
                'mrs.due_date as mrs_due_date',
                'cl.due_date as cl_due_date',
                'cl.trans',
                'cl.id',
                'cl.debit',
                'cl.others',
                'cl.credit',
                'cl.balance',
                'cl.date as transaction_date',
                'cl.reference',
                'mrs.bill_month',
                'cl.consumer_zone_id'
            )
            ->where(mr_col('cl.date'), '>=', $threeYearsAgo->format('Y-m-d')); // PERFORMANCE: Only last 3 years

        // Apply status filter
        if ($status && $status !== '' && $status !== 'All Status') {
            $statusMap = [
                'A - ACTIVE' => ['A', 'ACTIVE', 'Active', 'active'],
                'P - PENDING' => ['P', 'PENDING', 'Pending', 'pending'],
                'X - DISCONNECTED' => ['X', 'DISCONNECTED', 'Disconnected', 'disconnected', 'D'],
            ];
            if (isset($statusMap[$status])) {
                $query->whereIn(mr_col('cz.status_code'), $statusMap[$status]);
            } else {
                $query->where(mr_col('cz.status_code'), $status);
            }
        }

        // Apply zone filter
        if ($zone && $zone !== '' && $zone !== 'All Zones') {
            $query->where(mr_col('cz.zone_code'), $zone);
        }

        // Apply category filter (consumer_zone.category_code)
        if ($category && $category !== '' && $category !== 'All Categories') {
            $query->where(mr_col('cz.category_code'), $category);
        }

        // Apply billing cut-off filter
        if ($billingCutOff) {
            $query->where(mr_col('cl.date'), '<=', $billingCutOff->format('Y-m-d'));
        }

        // OPTIMIZATION: Use limit to prevent memory exhaustion
        // For 700k+ row table, limit to 50k most recent unpaid bills
        $records = $query->orderBy(mr_col('cl.date'), 'desc') // Most recent first
            ->orderBy(mr_col('cz.zone_code'))
            ->orderBy(mr_col('cz.sequence'))
            ->limit(50000) // Max 50k records at once
            ->get();
        
        // Log query performance for monitoring
        try {
            Log::info('AR Aging Summary query executed', [
                'record_count' => $records->count(),
                'filters' => ['zone' => $zone, 'category' => $category, 'status' => $status]
            ]);
        } catch (\Throwable $e) {}

         // FIFO aging SQL (shared with Visual Summary pending arrears via runArAgingFifoAccountQuery).
        $fifoRows = $this->runArAgingFifoAccountQuery(
            $asOf,
            $billingCutOff,
            $paymentCutOff,
            $zone ?? '',
            $category ?? '',
            $status ?? '',
            $selectedBalanceFilter
        );
        $consumerMeta = collect();
        if ($fifoRows->isNotEmpty()) {
            $consumerMeta = DB::table(mr_col('consumer_zone'))
                ->select('id', 'zone_code', 'sequence', 'account_no', 'account_name', 'status_code', 'category_code')
                ->whereIn(mr_col('id'), $fifoRows->pluck('consumer_zone_id')->filter()->map(fn ($id) => (int) $id)->unique()->values())
                ->get()
                ->keyBy(fn ($m) => (int) $m->id);
        }

        $detailRecords = [];
        $totals = [
            'current' => 0,
            '_30' => 0,
            '_60' => 0,
            '_90' => 0,
            '_over90' => 0,
            'prev_year' => 0,
            'total_balance' => 0,
        ];

        foreach ($fifoRows as $row) {
            $czId = (int) ($row->consumer_zone_id ?? 0);
            if ($czId === 0) {
                continue;
            }
            $meta = $consumerMeta->get($czId);
            if ($meta === null) {
                continue;
            }
            $current = (float) ($row->current ?? 0);
            $bucket30 = (float) ($row->_30 ?? 0);
            $bucket60 = (float) ($row->_60 ?? 0);
            $bucket90 = (float) ($row->_90 ?? 0);
            $bucketOver90 = (float) ($row->_over90 ?? 0);
            $prevYear = (float) ($row->prev_year ?? 0);
            $total_balance = (float) ($row->total_balance ?? 0);

            $detailRecords[] = [
                'zone' => $meta->zone_code ?? '',
                'sequence' => $meta->sequence ?? 0,
                'account_number' => $row->account_no ?? '',
                'account_name' => $meta->account_name ?? '',
                'status_code' => $meta->status_code ?? '',
                'category_code' => $meta->category_code ?? '',
                'current_billing' => round($current, 2),
                'current' => round($current, 2),
                '_30' => round($bucket30, 2),
                '_60' => round($bucket60, 2),
                '_90' => round($bucket90, 2),
                '_over90' => round($bucketOver90, 2),
                'prev_year' => round($prevYear, 2),
                'balance' => round($total_balance, 2),
            ];

        }

        if ($selectedBalanceFilter === 'with_balance') {
            $detailRecords = array_values(array_filter($detailRecords, function ($r) {
                return abs((float) ($r['balance'] ?? 0)) > 0.009;
            }));
        }

        $detailCollection = collect($detailRecords);
        $totals = [
            'current' => round($detailCollection->sum(mr_col('current')), 2),
            '_30' => round($detailCollection->sum(mr_col('_30')), 2),
            '_60' => round($detailCollection->sum(mr_col('_60')), 2),
            '_90' => round($detailCollection->sum(mr_col('_90')), 2),
            '_over90' => round($detailCollection->sum(mr_col('_over90')), 2),
            'prev_year' => round($detailCollection->sum(mr_col('prev_year')), 2),
            'total_balance' => round($detailCollection->sum(mr_col('balance')), 2),
        ];

        // AR Summary Recap (overall totals)
        $arSummaryRecap = [
            'total_accounts' => count($detailRecords),
            'current' => $totals['current'],
            '_30' => $totals['_30'],
            '_60' => $totals['_60'],
            '_90' => $totals['_90'],
            '_over90' => $totals['_over90'],
            'prev_year' => $totals['prev_year'],
            'total_balance' => $totals['total_balance'],
        ];

        // AR Summary per Zone
        $arSummaryZone = $detailCollection->groupBy(mr_col('zone'))->map(function ($items, $zoneCode) {
            return [
                'zone' => $zoneCode ?? 'Unknown',
                'accounts' => $items->count(),
                'current' => round($items->sum(mr_col('current')), 2),
                '_30' => round($items->sum(mr_col('_30')), 2),
                '_60' => round($items->sum(mr_col('_60')), 2),
                '_90' => round($items->sum(mr_col('_90')), 2),
                '_over90' => round($items->sum(mr_col('_over90')), 2),
                'prev_year' => round($items->sum(mr_col('prev_year')), 2),
                'total_balance' => round($items->sum(mr_col('balance')), 2),
            ];
        })->sortBy(mr_col('zone'))->values();

        // AR Summary by Category
        $arSummaryCategory = $detailCollection->groupBy(mr_col('category_code'))->map(function ($items, $categoryCode) {
            return [
                'category' => $categoryCode ?? 'Unknown',
                'accounts' => $items->count(),
                'current' => round($items->sum(mr_col('current')), 2),
                '_30' => round($items->sum(mr_col('_30')), 2),
                '_60' => round($items->sum(mr_col('_60')), 2),
                '_90' => round($items->sum(mr_col('_90')), 2),
                '_over90' => round($items->sum(mr_col('_over90')), 2),
                'prev_year' => round($items->sum(mr_col('prev_year')), 2),
                'total_balance' => round($items->sum(mr_col('balance')), 2),
            ];
        })->sortBy(mr_col('category'))->values();

            } catch (\Throwable $e) {
                try {
                    Log::error('AR Aging Summary error: ' . $e->getMessage(), [
                        'file' => $e->getFile(),
                        'line' => $e->getLine(),
                        'trace' => $e->getTraceAsString(),
                    ]);
                } catch (\Throwable $e2) {
                    // ignore logging failure
                }
                $reportError = 'Report data could not be loaded. Please try again or check your filters.';
            }

            return view('reports.system-report.ar-aging-summary', [
                'zones' => $zones,
                'categories' => $categories,
                'status' => $status,
                'selectedBalanceFilter' => $selectedBalanceFilter,
                'selectedZone' => $zone,
                'selectedCategory' => $category,
                'asOf' => $asOf,
                'billingCutOff' => $billingCutOff,
                'paymentCutOff' => $paymentCutOff,
                'detailRecords' => $detailRecords,
                'totals' => $totals,
                'arSummaryRecap' => $arSummaryRecap,
                'arSummaryZone' => $arSummaryZone,
                'arSummaryCategory' => $arSummaryCategory,
                'reportError' => $reportError,
            ]);
        } catch (\Throwable $outer) {
            try {
                Log::error('AR Aging Summary fatal: ' . $outer->getMessage(), [
                    'file' => $outer->getFile(),
                    'line' => $outer->getLine(),
                    'trace' => $outer->getTraceAsString(),
                ]);
            } catch (\Throwable $e2) {
                // ignore
            }
            // Try to show the report page with empty data; if view fails (e.g. partial throws), show minimal HTML
            try {
                return view('reports.system-report.ar-aging-summary', $safeDefaults());
            } catch (\Throwable $viewEx) {
                try {
                    Log::error('AR Aging Summary view failed: ' . $viewEx->getMessage());
                } catch (\Throwable $e2) {
                    // ignore
                }
                $homeUrl = url('/');
                $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>AR Aging Summary</title></head><body style="font-family:sans-serif;padding:2rem;"><h1>Report could not be loaded</h1><p>Please try again or check storage/logs/laravel.log for details.</p><p><a href="' . htmlspecialchars($homeUrl) . '">Go to Dashboard</a></p></body></html>';
                return response()->make($html, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
            }
        }
    }

    /**
     * Export AR Aging Summary to Excel using same filters and data as the on-screen report.
     */
    public function exportArAgingSummary(Request $request)
    {
        try {
            // Prevent memory exhaustion on large datasets
            @ini_set('memory_limit', '1024M');
            @ini_set('max_execution_time', '300');

            // Reuse the same filter logic as arAgingSummary
            $status = $request->input('status', '');
            $selectedBalanceFilter = (string) ($request->input('balance_filter') ?? '');
            $zone = $request->input('zone', '');
            $category = $request->input('category', '');
            try {
                $asOf = Carbon::parse($request->input('as_of', Carbon::now()->format('Y-m-d')));
            } catch (\Exception $e) {
                $asOf = Carbon::now();
            }
            try {
                $billingCutOff = Carbon::parse($request->input('billing_cutoff', Carbon::now()->format('Y-m-d')));
            } catch (\Exception $e) {
                $billingCutOff = Carbon::now();
            }
            try {
                $paymentCutOff = Carbon::parse($request->input('payment_cutoff', Carbon::now()->format('Y-m-d')));
            } catch (\Exception $e) {
                $paymentCutOff = Carbon::now();
            }

            // Call the same internal logic to get detailRecords
            // We'll need to duplicate the core logic or refactor, but for now let's duplicate the key parts
            // Get available zones
            $zones = DB::table(mr_col('consumer_zone'))
                ->select('zone_code')
                ->whereNotNull(mr_col('zone_code'))
                ->where(mr_col('zone_code'), '!=', '')
                ->distinct()
                ->orderBy(mr_col('zone_code'))
                ->pluck('zone_code')
                ->toArray();

            // Get available categories
            $categories = DB::table(mr_col('consumer_zone'))
                ->select('category_code')
                ->whereNotNull(mr_col('category_code'))
                ->where(mr_col('category_code'), '!=', '')
                ->distinct()
                ->orderBy(mr_col('category_code'))
                ->pluck('category_code')
                ->toArray();

            // OPTIMIZATION: Only get unpaid bills from last 3 years
            $threeYearsAgo = Carbon::now()->subYears(3)->startOfYear();
            
            // Get unpaid bills from consumer_ledgers table
            $query = DB::table(mr_col('consumer_ledgers as cl'))
                ->join(mr_col('consumer_zone as cz'), mr_col('cl.consumer_zone_id'), '=', mr_col('cz.id'))
                ->leftJoin(mr_col('meter_reading_schedules as mrs'), mr_col('cl.schedule_id'), '=', mr_col('mrs.id'))
                ->leftJoin(mr_col('downloaded_readings as dr'), mr_col('cl.downloaded_reading_id'), '=', mr_col('dr.id'))
                ->select(
                    'cz.zone_code as zone',
                    'cz.sequence',
                    'cz.account_no as account_number',
                    'cz.account_name',
                    'cz.status_code',
                    'cz.category_code as consumer_category',
                    'cz.zone_code as schedule_zone',
                    'mrs.id as schedule_id',
                    'mrs.due_date as mrs_due_date',
                    'cl.due_date as cl_due_date',
                    'cl.trans',
                    'cl.id',
                    'cl.debit',
                    'cl.others',
                    'cl.credit',
                    'cl.balance',
                    'cl.date as transaction_date',
                    'cl.reference',
                    'mrs.bill_month',
                    'cl.consumer_zone_id'
                )
                ->where(mr_col('cl.date'), '>=', $threeYearsAgo->format('Y-m-d'));

            // Apply status filter
            if ($status && $status !== '' && $status !== 'All Status') {
                $statusMap = [
                    'A - ACTIVE' => ['A', 'ACTIVE', 'Active', 'active'],
                    'P - PENDING' => ['P', 'PENDING', 'Pending', 'pending'],
                    'X - DISCONNECTED' => ['X', 'DISCONNECTED', 'Disconnected', 'disconnected', 'D'],
                ];
                if (isset($statusMap[$status])) {
                    $query->whereIn(mr_col('cz.status_code'), $statusMap[$status]);
                } else {
                    $query->where(mr_col('cz.status_code'), $status);
                }
            }

            // Apply zone filter
            if ($zone && $zone !== '' && $zone !== 'All Zones') {
                $query->where(mr_col('cz.zone_code'), $zone);
            }

            // Apply category filter
            if ($category && $category !== '' && $category !== 'All Categories') {
                $query->where(mr_col('cz.category_code'), $category);
            }

            $records = $query->get();

            if ($records->isEmpty()) {
                return redirect()
                    ->back()
                    ->with('error', 'No AR aging records found for the selected criteria to export.');
            }

            $fifoRows = $this->runArAgingFifoAccountQuery(
                $asOf,
                $billingCutOff,
                $paymentCutOff,
                $zone ?? '',
                $category ?? '',
                $status ?? '',
                $selectedBalanceFilter
            );
            $consumerMeta = collect();
            if ($fifoRows->isNotEmpty()) {
                $consumerMeta = DB::table(mr_col('consumer_zone'))
                    ->select('id', 'account_name')
                    ->whereIn(mr_col('id'), $fifoRows->pluck('consumer_zone_id')->filter()->values())
                    ->get()
                    ->keyBy(mr_col('id'));
            }

            $detailRecords = [];

            foreach ($fifoRows as $row) {
                $czId = (int) ($row->consumer_zone_id ?? 0);
                if ($czId === 0) {
                    continue;
                }
                $meta = $consumerMeta->get($czId);
                if ($meta === null) {
                    continue;
                }
                $current = (float) ($row->current ?? 0);
                $bucket30 = (float) ($row->_30 ?? 0);
                $bucket60 = (float) ($row->_60 ?? 0);
                $bucket90 = (float) ($row->_90 ?? 0);
                $bucketOver90 = (float) ($row->_over90 ?? 0);
                $prevYear = (float) ($row->prev_year ?? 0);
                $total_balance = (float) ($row->total_balance ?? 0);

                $detailRecords[] = [
                    'ACCOUNT NO' => $row->account_no ?? '',
                    'ACCOUNT NAME' => $meta->account_name ?? '',
                    'CURRENT' => round($current, 2),
                    '_30' => round($bucket30, 2),
                    '_60' => round($bucket60, 2),
                    '_90' => round($bucket90, 2),
                    '_OVER90' => round($bucketOver90, 2),
                    'PREV YEAR' => round($prevYear, 2),
                    'BALANCE' => round($total_balance, 2),
                ];
            }

            if ($selectedBalanceFilter === 'with_balance') {
                $detailRecords = array_values(array_filter($detailRecords, function ($r) {
                    return abs((float) ($r['BALANCE'] ?? 0)) > 0.009;
                }));
            }

            if (empty($detailRecords)) {
                return redirect()
                    ->back()
                    ->with('error', 'No AR aging records found for the selected criteria to export.');
            }

            // Generate filename
            $zoneText = $zone ? "Zone-{$zone}" : "All-Zones";
            $asOfText = $asOf->format('Ymd');
            $filename = "AR-Aging-Summary-{$zoneText}-AsOf-{$asOfText}-" . Carbon::now()->format('YmdHis') . ".xlsx";

            if (class_exists(\Maatwebsite\Excel\Facades\Excel::class)) {
                return \Maatwebsite\Excel\Facades\Excel::download(
                    new class($detailRecords) implements
                        \Maatwebsite\Excel\Concerns\FromCollection,
                        \Maatwebsite\Excel\Concerns\WithHeadings,
                        \Maatwebsite\Excel\Concerns\WithTitle {
                        protected $data;

                        public function __construct($data)
                        {
                            $this->data = collect($data);
                        }

                        public function collection()
                        {
                            return $this->data;
                        }

                        public function headings(): array
                        {
                            $first = $this->data->first();
                            return $first ? array_keys($first) : [];
                        }

                        public function title(): string
                        {
                            return 'AR Aging Summary';
                        }
                    },
                    $filename
                );
            }

            return redirect()
                ->back()
                ->with('error', 'Excel export is not available. Laravel Excel package is missing.');
        } catch (\Exception $e) {
            Log::error('AR Aging Summary Export Error: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'request' => $request->all()
            ]);
            
            return redirect()
                ->back()
                ->with('error', 'Error exporting AR aging summary: ' . $e->getMessage());
        }
    }

    /**
     * Correlated subquery: latest stored balance from consumer_ledgers for a consumer_zone row.
     */
    protected function latestLedgerBalanceExpr(string $consumerZoneIdRef = 'id'): string
    {
        return "(SELECT cl.balance FROM consumer_ledgers cl
            WHERE cl.consumer_zone_id = {$consumerZoneIdRef}
            ORDER BY COALESCE(cl.txtime, cl.created_at) DESC, cl.id DESC
            LIMIT 1)";
    }

    /**
     * Latest ledger balance clamped to zero or positive (for unpaid totals).
     */
    protected function positiveLatestLedgerBalanceExpr(string $consumerZoneIdRef = 'id'): string
    {
        return 'GREATEST(COALESCE(' . $this->latestLedgerBalanceExpr($consumerZoneIdRef) . ', 0), 0)';
    }
    
    /**
     * Parse Y-m month input; fall back when invalid.
     */
    protected function visualSummaryParseMonth(string $input, Carbon $fallback): Carbon
    {
        try {
            return Carbon::createFromFormat('Y-m', $input)->startOfMonth();
        } catch (\Throwable $e) {
            return $fallback->copy()->startOfMonth();
        }
    }

    /**
     * @return \Closure(): \Illuminate\Database\Query\Builder
     */
    protected function visualSummaryConsumerSnapshotQuery(string $zoneRoute, Carbon $snapshotEnd): \Closure
    {
        return function () use ($zoneRoute, $snapshotEnd) {
            $q = DB::table(mr_col('consumer_zone'));
            if ($zoneRoute !== '') {
                $q->where(mr_col('zone_code'), $zoneRoute);
            }
            if (Schema::hasColumn('consumer_zone', 'created_at')) {
                $q->where(function ($w) use ($snapshotEnd) {
                    $w->whereNull(mr_col('created_at'))
                        ->orWhere(mr_col('created_at'), '<=', $snapshotEnd);
                });
            }

            return $q;
        };
    }

    /**
     * @return array{0: array<int, string>, 1: array<int, float>, 2: array<int, int>}
     */
    protected function visualSummaryConsumptionSeries(Carbon $chartAnchor, Carbon $todayEnd, string $zoneRoute): array
    {
        $labels = [];
        $consumptionData = [];
        $accountsData = [];

        for ($i = 11; $i >= 0; $i--) {
            $m = $chartAnchor->copy()->subMonths($i)->startOfMonth();
            $mStart = $m->copy()->startOfDay();
            $mEnd = $m->copy()->endOfMonth();
            if ($mEnd->gt($todayEnd)) {
                $mEnd = $todayEnd->copy();
            }

            $labels[] = $m->format('M');

            if ($mStart->gt($todayEnd)) {
                $consumptionData[] = 0.0;
                $accountsData[] = 0;
                continue;
            }

            $query = DB::table(mr_col('downloaded_readings as dr'))
                ->join(mr_col('consumer_zone as cz'), mr_col('dr.consumer_zone_id'), '=', mr_col('cz.id'))
                ->whereBetween(mr_col('dr.reading_date'), [$mStart->toDateString(), $mEnd->toDateString()])
                ->whereNotNull(mr_col('dr.consumer_zone_id'));

            if ($zoneRoute !== '') {
                ConsumerZone::applyZoneCodeConstraint($query, $zoneRoute, 'cz.zone_code');
            }

            $consumptionData[] = (float) (clone $query)->sum(DB::raw('COALESCE(dr.consumption, 0)'));
            $accountsData[] = (int) (clone $query)->distinct()->count(mr_col('dr.consumer_zone_id'));
        }

        return [$labels, $consumptionData, $accountsData];
    }

    /**
     * @return array{0: array<int, string>, 1: array<int, int>, 2: int}
     */
    protected function visualSummaryDisconnectionByZone(string $zoneRoute): array
    {
        if (!Schema::hasTable('disconnection_orders')) {
            return [['—'], [0], 0];
        }

        $czIdCol = DisconnectionOrder::consumerZoneIdColumn();
        // Use the query builder (not Eloquent models): DisconnectionOrder::getZoneCodeAttribute()
        // would ignore the grouped SQL alias and return null → blank chart labels / dead clicks.
        $query = DB::table(mr_col('disconnection_orders as d'))
            ->join(mr_col('consumer_zone as cz'), 'cz.id', '=', 'd.' . $czIdCol)
            ->where(mr_col('d.status'), 'assigned')
            ->whereNotNull(mr_col('cz.zone_code'))
            ->where(mr_col('cz.zone_code'), '!=', '');

        if ($zoneRoute !== '') {
            ConsumerZone::applyZoneCodeConstraint($query, $zoneRoute, 'cz.zone_code');
        }

        $rows = $query
            ->select(mr_col('cz.zone_code as zone_code'), DB::raw('COUNT(*) as total'))
            ->groupBy(mr_col('cz.zone_code'))
            ->orderBy(mr_col('cz.zone_code'))
            ->get();

        if ($rows->isEmpty()) {
            return [['—'], [0], 0];
        }

        // X-axis uses zone_code only (e.g. 1A, Z4) so labels stay readable and click maps 1:1.
        $labels = $rows->map(fn ($r) => trim((string) ($r->zone_code ?? '')))->values()->all();
        $data = $rows->map(fn ($r) => (int) $r->total)->values()->all();
        $total = array_sum($data);

        return [$labels, $data, $total];
    }

    /**
     * @return array{0: int, 1: int, 2: int, 3: int}
     */
    protected function visualSummaryConsumerStatusCounts(
        string $zoneRoute,
        Carbon $statusMonthStart,
        Carbon $statusMonthEnd,
        Carbon $statusSnapshotEnd
    ): array {
        $baseQuery = $this->visualSummaryConsumerSnapshotQuery($zoneRoute, $statusSnapshotEnd);

        $activeConsumers = (int) $baseQuery()
            ->whereRaw("UPPER(TRIM(COALESCE(status_code, ''))) IN ('A', 'ACTIVE')")
            ->count();

        $newConnectionQuery = ConsumerZone::query();
        if ($zoneRoute !== '') {
            ConsumerZone::applyZoneCodeConstraint($newConnectionQuery, $zoneRoute);
        }
        if (Schema::hasColumn('consumer_zone', 'install_date')) {
            $newConnectionQuery->whereNotNull(mr_col('install_date'))
                ->whereBetween(mr_col('install_date'), [$statusMonthStart->toDateString(), $statusMonthEnd->toDateString()]);
        } elseif (Schema::hasColumn('consumer_zone', 'created_at')) {
            $newConnectionQuery->whereBetween(mr_col('created_at'), [$statusMonthStart, $statusMonthEnd]);
        } else {
            $newConnectionQuery->whereRaw('0 = 1');
        }
        $newConnections = (int) $newConnectionQuery->count();

        $disconnectedCount = 0;
        $reconnectedCount = 0;
        if (Schema::hasTable('disconnection_orders')) {
            $czIdCol = DisconnectionOrder::consumerZoneIdColumn();
            $disconnectedQuery = DisconnectionOrder::query()
                ->join(mr_col('consumer_zone as cz'), 'cz.id', '=', 'disconnection_orders.' . $czIdCol)
                ->where(mr_col('disconnection_orders.status'), 'disconnected')
                ->whereNotNull(mr_col('disconnection_orders.disconnected_at'))
                ->whereBetween(mr_col('disconnection_orders.disconnected_at'), [$statusMonthStart->toDateString(), $statusMonthEnd->toDateString()]);
            if ($zoneRoute !== '') {
                ConsumerZone::applyZoneCodeConstraint($disconnectedQuery, $zoneRoute, 'cz.zone_code');
            }
            $disconnectedCount = (int) $disconnectedQuery->count();

            $reconnectedQuery = DisconnectionOrder::query()
                ->join(mr_col('consumer_zone as cz'), 'cz.id', '=', 'disconnection_orders.' . $czIdCol)
                ->where(mr_col('disconnection_orders.status'), 'reconnected')
                ->whereBetween(mr_col('disconnection_orders.updated_at'), [$statusMonthStart, $statusMonthEnd]);
            if ($zoneRoute !== '') {
                ConsumerZone::applyZoneCodeConstraint($reconnectedQuery, $zoneRoute, 'cz.zone_code');
            }
            $reconnectedCount = (int) $reconnectedQuery->count();
        }

        return [$activeConsumers, $newConnections, $disconnectedCount, $reconnectedCount];
    }

    protected function visualSummaryFormatCurrency(float $amount): string
    {
        return number_format($amount, 2, '.', ',');
    }

    /**
     * Visual Summary: KPIs, charts, and tables backed by the database.
     *
     * Query: zone_route (empty = all), bill_month (Y-m).
     * Consumer counts / status / arrears use a snapshot end of min(selected bill month end, today), with NULL created_at treated as included.
     * Monthly revenue KPI uses the selected bill month (clipped to today); the revenue line chart uses rolling 12 months to today.
     * Top consumption: bill-month readings that are individually paid, active consumers with zero AR balance (FIFO or latest consumer_ledgers.balance), ranked by consumption; top outstanding uses FIFO total_balance when AR aging SQL runs (same as AR Aging), else latest consumer_ledgers.balance.
     * Pending arrears / unpaid-by-zone FIFO: billing & aging as-of = bill-month snapshot end (min(month end, today));
     * payment cut-off = today so ledger payments through the run date apply (aligns with AR Aging when payment cut-off is later than billing).
     */
    public function visualSummary(Request $request)
    {
        $now = Carbon::now();
        $todayEnd = $now->copy()->endOfDay();

        $billMonthInput = $request->input('bill_month', $now->format('Y-m'));
        try {
            $billMonth = Carbon::createFromFormat('Y-m', $billMonthInput);
        } catch (\Exception $e) {
            $billMonth = $now->copy()->startOfMonth();
            $billMonthInput = $billMonth->format('Y-m');
        }
        $billMonthStart = $billMonth->copy()->startOfMonth();
        $billMonthEnd = $billMonth->copy()->endOfMonth();

        $periodEnd = $billMonthEnd->copy()->endOfDay();
        if ($periodEnd->gt($todayEnd)) {
            $periodEnd = $todayEnd->copy();
        }
        $periodStart = $billMonthStart->copy()->startOfDay();
        $ytdStart = $billMonthStart->copy()->startOfYear()->startOfDay();
        if ($periodEnd->lt($periodStart)) {
            $periodEnd = $billMonthEnd->copy()->endOfDay();
        }

        $snapshotEnd = $billMonthEnd->copy()->endOfDay();
        if ($snapshotEnd->gt($todayEnd)) {
            $snapshotEnd = $todayEnd->copy();
        }

        $zoneRoute = trim((string) $request->input('zone_route', ''));
        $chartAnchor = $now->copy()->startOfMonth();

        $statusMonthInput = trim((string) $request->input('status_month', $billMonthInput));
        $statusMonth = $this->visualSummaryParseMonth($statusMonthInput, $billMonth);
        $statusMonthStart = $statusMonth->copy()->startOfMonth()->startOfDay();
        $statusMonthEnd = $statusMonth->copy()->endOfMonth()->endOfDay();
        $statusSnapshotEnd = $statusMonth->copy()->endOfMonth()->endOfDay();
        if ($statusSnapshotEnd->gt($todayEnd)) {
            $statusSnapshotEnd = $todayEnd->copy();
        }
        if ($statusMonthEnd->gt($todayEnd)) {
            $statusMonthEnd = $todayEnd->copy();
        }

        $baseConsumerQuery = $this->visualSummaryConsumerSnapshotQuery($zoneRoute, $snapshotEnd);

        $zonesFromConsumers = DB::table(mr_col('consumer_zone'))
            ->whereNotNull(mr_col('zone_code'))
            ->where(mr_col('zone_code'), '!=', '')
            ->distinct()
            ->orderBy(mr_col('zone_code'))
            ->pluck('zone_code');
        $zonesFromSchedules = MeterReadingSchedule::query()
            ->joinConsumerZone()
            ->whereNotNull(mr_col('cz.zone_code'))
            ->where(mr_col('cz.zone_code'), '!=', '')
            ->distinct()
            ->orderBy(mr_col('cz.zone_code'))
            ->pluck('cz.zone_code');
        $zoneOptions = $zonesFromConsumers->merge($zonesFromSchedules)->filter()->unique()->sort()->values();

        $totalConsumers = (int) $baseConsumerQuery()->count();

        // Same payment scope as Collection Report (consumer_payments + dr/mrs/cz, zone COALESCE, date on paid_at/created_at).
        $applyCollectionReportDateRange = static function ($q, Carbon $from, Carbon $to): void {
            $df = $from->copy()->startOfDay()->format('Y-m-d');
            $dt = $to->copy()->endOfDay()->format('Y-m-d');
            $q->where(function ($q2) use ($df) {
                $q2->whereDate(mr_col('cp.paid_at'), '>=', $df)
                    ->orWhere(function ($q3) use ($df) {
                        $q3->whereNull(mr_col('cp.paid_at'))
                            ->whereDate(mr_col('cp.created_at'), '>=', $df);
                    });
            });
            $q->where(function ($q2) use ($dt) {
                $q2->whereDate(mr_col('cp.paid_at'), '<=', $dt)
                    ->orWhere(function ($q3) use ($dt) {
                        $q3->whereNull(mr_col('cp.paid_at'))
                            ->whereDate(mr_col('cp.created_at'), '<=', $dt);
                    });
            });
        };

        $collectionPaymentsBase = function () use ($zoneRoute) {
            $q = DB::table(mr_col('consumer_payments as cp'))
                ->leftJoin(mr_col('downloaded_readings as dr'), mr_col('cp.reading_id'), '=', mr_col('dr.id'))
                ->leftJoin(mr_col('meter_reading_schedules as mrs'), mr_col('dr.schedule_id'), '=', mr_col('mrs.id'))
                ->leftJoin(mr_col('consumer_zone as cz'), mr_col('cp.consumer_zone_id'), '=', mr_col('cz.id'))
                ->where(function ($w) {
                    $w->where(mr_col('cp.payment_amount'), '>', 0)
                        ->orWhere(mr_col('cp.remarks'), 'like', 'Cancelled OR#%');
                });
            if ($zoneRoute !== '') {
                ConsumerZone::applyZoneCodeConstraint($q, $zoneRoute, 'cz.zone_code');
            }

            return $q;
        };

        $paymentSumBetween = function (Carbon $start, Carbon $end) use ($collectionPaymentsBase, $applyCollectionReportDateRange): float {
            $q = $collectionPaymentsBase();
            $applyCollectionReportDateRange($q, $start, $end);

            return (float) $q->sum('cp.payment_amount');
        };

        $monthlyAmountCollected = $paymentSumBetween($periodStart, $periodEnd);

        // Monthly Service Rev. (648): sum lro_ledger amounts tied to ORs in the same
        // payment scope/date window as Amount Collected (zone/date filters included).
        $monthlyPaymentsForServiceRev = $collectionPaymentsBase();
        $applyCollectionReportDateRange($monthlyPaymentsForServiceRev, $periodStart, $periodEnd);
        $monthlyOrNumbers = $monthlyPaymentsForServiceRev
            ->whereNotNull(mr_col('cp.or_number'))
            ->where(mr_col('cp.or_number'), '!=', '')
            ->distinct()
            ->pluck('cp.or_number')
            ->map(fn ($or) => trim((string) $or))
            ->filter(fn ($or) => $or !== '' && strtoupper($or) !== 'N/A')
            ->values();

        $monthlyServiceRev648 = SundryLedgerRemarks::serviceRevTotalForOrNumbers($monthlyOrNumbers);

        // Monthly Revenue rule (requested):
        // Amount Collected - Service Rev. (648)
        $monthlyRevenue = max(0.0, round($monthlyAmountCollected - $monthlyServiceRev648, 2));

        // Collection Efficiency numerator (monthly, requested):
        // Current + Arrears (CY) + Arrears (PY)
        $collectionEfficiencyBase = $collectionPaymentsBase();
        $applyCollectionReportDateRange($collectionEfficiencyBase, $periodStart, $periodEnd);
        $monthlyCurrentAndArrears = (float) $collectionEfficiencyBase->sum(
            DB::raw('COALESCE(cp.current_billing, 0) + COALESCE(cp.current_arrears, 0) + COALESCE(cp.prio_years, 0)')
        );

        $collectionRate = 0.0;

        // Pending arrears + per-zone unpaid: same FIFO as AR Aging, with billing/as-of at bill-month snapshot
        // and payment cut-off at today (AR screen often uses a later payment date than billing; using one date for all inflated unpaid).
        $fifoAsOf = $snapshotEnd->copy()->startOfDay();
        $fifoBillingCutoff = $snapshotEnd->copy()->startOfDay();
        $fifoPaymentCutoff = $snapshotEnd->copy()->startOfDay();
        $fifoArRows = collect();
        try {
            $fifoArRows = $this->runArAgingFifoAccountQuery(
                $fifoAsOf,
                $fifoBillingCutoff,
                $fifoPaymentCutoff,
                $zoneRoute !== '' ? $zoneRoute : '',
                '',
                '',
                ''
            );
            $pendingArrears = round($fifoArRows->sum(fn ($r) => (float) ($r->total_balance ?? 0)), 2);
        } catch (\Throwable $e) {
            try {
                Log::warning('Visual summary AR aging total failed, using consumer_ledgers balances: ' . $e->getMessage());
            } catch (\Throwable $e2) {
            }
            $pendingArrears = (float) $baseConsumerQuery()
                ->sum(DB::raw($this->positiveLatestLedgerBalanceExpr('consumer_zone.id')));
        }

        // Collection Efficiency denominator (requested):
        // Total Balance — 100% when nothing is outstanding
        if ($pendingArrears > 0.01) {
            $collectionRate = round(($monthlyCurrentAndArrears / $pendingArrears) * 100, 1);
            $collectionRate = max(0.0, min(100.0, $collectionRate));
        } else {
            $collectionRate = 100.0;
        }

        $revenueChartLabels = [];
        $revenueChartData = [];
        for ($i = 11; $i >= 0; $i--) {
            $m = $chartAnchor->copy()->subMonths($i)->startOfMonth();
            $mStart = $m->copy()->startOfDay();
            $mEnd = $m->copy()->endOfMonth();
            if ($mEnd->gt($todayEnd)) {
                $mEnd = $todayEnd->copy();
            }
            $revenueChartLabels[] = $m->format('M');
            if ($mStart->gt($todayEnd)) {
                $revenueChartData[] = 0.0;
            } else {
                $revenueChartData[] = $paymentSumBetween($mStart, $mEnd);
            }
        }

        [$consumptionChartLabels, $consumptionChartData, $accountsChartData] = $this->visualSummaryConsumptionSeries(
            $chartAnchor,
            $todayEnd,
            $zoneRoute
        );

        [$zoneDisconnectionChartLabels, $zoneDisconnectionChartData, $totalDisconnectionAccounts] = $this->visualSummaryDisconnectionByZone($zoneRoute);

        [$activeConsumers, $newConnections, $disconnectedConsumers, $reconnectedConsumers] = $this->visualSummaryConsumerStatusCounts(
            $zoneRoute,
            $statusMonthStart,
            $statusMonthEnd,
            $statusSnapshotEnd
        );
        $statusChartData = [
            $activeConsumers,
            $newConnections,
            $disconnectedConsumers,
            $reconnectedConsumers,
        ];

        $zoneKeySql = 'cz.zone_code';
        // Collection Report "Summary by Zone" totals for the Visual Summary bill month (same joins, filters, date rules).
        $zoneCollectionsQuery = $collectionPaymentsBase();
        $applyCollectionReportDateRange($zoneCollectionsQuery, $periodStart, $periodEnd);
        $zoneCollectionsQuery
            ->select(DB::raw($zoneKeySql . ' as zone'), DB::raw('SUM(cp.payment_amount) as total'))
            ->groupBy(DB::raw($zoneKeySql))
            ->orderBy(DB::raw($zoneKeySql));

        if ($zoneRoute !== '') {
            $zoneSingleTotalQuery = $collectionPaymentsBase();
            $applyCollectionReportDateRange($zoneSingleTotalQuery, $periodStart, $periodEnd);
            $zoneCollectionsRows = collect([(object) [
                'zone' => $zoneRoute,
                'total' => (float) $zoneSingleTotalQuery->sum('cp.payment_amount'),
            ]]);
        } else {
            $zoneCollectionsRows = $zoneCollectionsQuery->get();
        }

        $zoneCollectionsRows = $zoneCollectionsRows
            ->filter(function ($r) {
                $z = trim((string) ($r->zone ?? ''));

                return $z !== '';
            })
            ->values();

        $zoneChartLabels = $zoneCollectionsRows->map(function ($r) {
            return 'Zone ' . trim((string) ($r->zone ?? ''));
        })->values()->all();
        $zoneChartData = $zoneCollectionsRows->map(fn ($r) => (float) $r->total)->values()->all();
        if ($zoneChartLabels === []) {
            $zoneChartLabels = ['—'];
            $zoneChartData = [0.0];
        }

        if ($fifoArRows->isNotEmpty()) {
            $ids = $fifoArRows->pluck('consumer_zone_id')->filter()->unique()->values();
            $idToZone = $ids->isNotEmpty()
                ? DB::table(mr_col('consumer_zone'))->whereIn(mr_col('id'), $ids)->pluck('zone_code', 'id')
                : collect();
            // Same per-zone total as AR Aging Summary → "AR Summary per Zone" → Total Balance (FIFO sum by zone_code).
            $zoneUnpaidRows = $fifoArRows
                ->groupBy(function ($r) use ($idToZone) {
                    return trim((string) ($idToZone[$r->consumer_zone_id] ?? ''));
                })
                ->reject(fn ($items, $zoneKey) => $zoneKey === '')
                ->map(function ($items, $zoneKey) {
                    return (object) [
                        'zone_code' => $zoneKey,
                        'total_unpaid' => round($items->sum(fn ($row) => (float) ($row->total_balance ?? 0)), 2),
                    ];
                })
                ->sortBy(fn ($row) => $row->zone_code)
                ->values();
        } else {
            $ledgerBalanceExpr = $this->positiveLatestLedgerBalanceExpr('consumer_zone.id');
            $zoneUnpaidQuery = $baseConsumerQuery()
                ->whereNotNull(mr_col('zone_code'))
                ->where(mr_col('zone_code'), '!=', '')
                ->select('zone_code', DB::raw("SUM({$ledgerBalanceExpr}) as total_unpaid"))
                ->groupBy(mr_col('zone_code'))
                ->orderBy(mr_col('zone_code'));

            $zoneUnpaidRows = $zoneRoute !== ''
                ? collect([(object) [
                    'zone_code' => $zoneRoute,
                    'total_unpaid' => round((float) $baseConsumerQuery()
                        ->sum(DB::raw($ledgerBalanceExpr)), 2),
                ]])
                : $zoneUnpaidQuery->get();
        }

        $zoneUnpaidChartLabels = $zoneUnpaidRows->map(fn ($r) => 'Zone ' . $r->zone_code)->values()->all();
        $zoneUnpaidChartData = $zoneUnpaidRows->map(fn ($r) => (float) $r->total_unpaid)->values()->all();
        if ($zoneUnpaidChartLabels === []) {
            $zoneUnpaidChartLabels = ['—'];
            $zoneUnpaidChartData = [0.0];
        }

        $activeStatusSql = "UPPER(TRIM(COALESCE(cz.status_code, ''))) IN ('A', 'ACTIVE')";

        $outstandingConsumerIds = collect();
        if ($fifoArRows->isNotEmpty()) {
            $outstandingConsumerIds = $fifoArRows
                ->filter(fn ($r) => (float) ($r->total_balance ?? 0) > 0.01)
                ->pluck('consumer_zone_id')
                ->filter()
                ->unique();
        }
        $storedOutstandingIds = $baseConsumerQuery()
            ->whereRaw($this->positiveLatestLedgerBalanceExpr('consumer_zone.id') . ' > 0.01')
            ->pluck('id');
        $excludeConsumerIds = $outstandingConsumerIds
            ->merge($storedOutstandingIds)
            ->unique()
            ->values();

        $readingBillSql = 'ROUND(COALESCE(dr.current_billing, 0) + CASE WHEN COALESCE(dr.current_billing, 0) > 0 THEN 20 ELSE 0 END, 2)';
        $readingPaidSql = '(SELECT COALESCE(SUM(CASE WHEN cp.payment_amount > 0 THEN cp.payment_amount + COALESCE(cp.senior_citizen_discount, 0) ELSE 0 END), 0) FROM consumer_payments cp WHERE cp.reading_id = dr.id)';
        $paidReadingSql = "(LOWER(TRIM(COALESCE(dr.status, ''))) = 'paid' OR ({$readingPaidSql}) + 0.01 >= ({$readingBillSql}))";

        $topConsumptionQuery = DB::table(mr_col('downloaded_readings as dr'))
            ->join(mr_col('consumer_zone as cz'), mr_col('dr.consumer_zone_id'), '=', mr_col('cz.id'))
            ->select(
                'cz.id as consumer_zone_id',
                'cz.account_no as account_number',
                'cz.account_name',
                'cz.zone_code as zone',
                DB::raw('SUM(COALESCE(dr.consumption, 0)) as total_consumption'),
                DB::raw('SUM(COALESCE(dr.current_billing, 0)) as total_amount'),
                DB::raw("SUM({$readingBillSql}) as total_amount_billed"),
                DB::raw("SUM({$readingPaidSql}) as total_amount_paid")
            )
            ->whereBetween(mr_col('dr.reading_date'), [$periodStart->toDateString(), $periodEnd->toDateString()])
            ->whereNotNull(mr_col('dr.consumer_zone_id'))
            ->whereNotNull(mr_col('cz.account_name'))
            ->whereRaw("TRIM(cz.account_name) <> ''")
            ->whereRaw($activeStatusSql)
            ->whereRaw('COALESCE(' . $this->latestLedgerBalanceExpr('cz.id') . ', 0) <= 0.01')
            ->whereRaw($paidReadingSql)
            ->when($excludeConsumerIds->isNotEmpty(), function ($q) use ($excludeConsumerIds) {
                $q->whereNotIn(mr_col('cz.id'), $excludeConsumerIds->all());
            })
            ->when(Schema::hasColumn('consumer_zone', 'created_at'), function ($q) use ($snapshotEnd) {
                $q->where(function ($w) use ($snapshotEnd) {
                    $w->whereNull(mr_col('cz.created_at'))
                        ->orWhere(mr_col('cz.created_at'), '<=', $snapshotEnd);
                });
            })
            ->when($zoneRoute !== '', function ($q) use ($zoneRoute) {
                ConsumerZone::applyZoneCodeConstraint($q, $zoneRoute, 'cz.zone_code');
            })
            ->groupBy(mr_col('cz.id'), mr_col('cz.account_no'), mr_col('cz.account_name'), mr_col('cz.zone_code'))
            ->havingRaw('SUM(COALESCE(dr.consumption, 0)) > 0')
            ->havingRaw('total_amount_paid + 0.01 >= total_amount_billed')
            ->orderByDesc(mr_col('total_consumption'))
            ->limit(10);

        $topConsumption = $topConsumptionQuery->get();

        // Top outstanding: use FIFO total_balance (same as AR Aging detail "balance") when available;
        // otherwise latest consumer_ledgers.balance per consumer.
        if ($fifoArRows->isNotEmpty()) {
            $fifoConsumerIds = $fifoArRows->pluck('consumer_zone_id')->filter()->unique()->values();
            $metaQuery = DB::table(mr_col('consumer_zone'))->whereIn(mr_col('id'), $fifoConsumerIds)
                ->whereRaw("UPPER(TRIM(COALESCE(status_code, ''))) IN ('A', 'ACTIVE')");
            if ($zoneRoute !== '') {
                $metaQuery->where(mr_col('zone_code'), $zoneRoute);
            }
            if (Schema::hasColumn('consumer_zone', 'created_at')) {
                $metaQuery->where(function ($w) use ($snapshotEnd) {
                    $w->whereNull(mr_col('created_at'))
                        ->orWhere(mr_col('created_at'), '<=', $snapshotEnd);
                });
            }
            $fifoMeta = $metaQuery->get()->keyBy('id');

            $topOutstanding = $fifoArRows
                ->filter(fn ($r) => isset($fifoMeta[$r->consumer_zone_id]))
                ->groupBy(mr_col('consumer_zone_id'))
                ->map(function ($rows, $czId) use ($fifoMeta) {
                    $m = $fifoMeta[$czId];

                    return (object) [
                        'account_name' => $m->account_name,
                        'zone_code' => $m->zone_code,
                        'balance' => round($rows->sum(fn ($row) => (float) ($row->total_balance ?? 0)), 2),
                    ];
                })
                ->filter(fn ($o) => $o->balance > 0)
                ->sortByDesc('balance')
                ->take(10)
                ->values();
        } else {
            $ledgerBalanceExpr = $this->positiveLatestLedgerBalanceExpr('consumer_zone.id');
            $topOutstanding = $baseConsumerQuery()
                ->whereRaw("UPPER(TRIM(COALESCE(status_code, ''))) IN ('A', 'ACTIVE')")
                ->select(
                    'account_name',
                    'zone_code',
                    DB::raw("{$ledgerBalanceExpr} as balance")
                )
                ->whereRaw("{$ledgerBalanceExpr} > 0.01")
                ->orderByDesc(mr_col('balance'))
                ->orderByDesc(mr_col('id'))
                ->limit(10)
                ->get();
        }

        return view('reports.system-report.visual-summary', [
            'totalConsumers' => $totalConsumers,
            'monthlyRevenue' => $monthlyRevenue,
            'collectionRate' => $collectionRate,
            'pendingArrears' => $pendingArrears,
            'revenueChartLabels' => $revenueChartLabels,
            'revenueChartData' => $revenueChartData,
            'consumptionChartLabels' => $consumptionChartLabels,
            'consumptionChartData' => $consumptionChartData,
            'accountsChartLabels' => $consumptionChartLabels,
            'accountsChartData' => $accountsChartData,
            'statusChartData' => $statusChartData,
            'zoneChartLabels' => $zoneChartLabels,
            'zoneChartData' => $zoneChartData,
            'zoneUnpaidChartLabels' => $zoneUnpaidChartLabels,
            'zoneUnpaidChartData' => $zoneUnpaidChartData,
            'zoneDisconnectionChartLabels' => $zoneDisconnectionChartLabels,
            'zoneDisconnectionChartData' => $zoneDisconnectionChartData,
            'totalDisconnectionAccounts' => $totalDisconnectionAccounts,
            'topConsumption' => $topConsumption,
            'topOutstanding' => $topOutstanding,
            'topTablesMonthLabel' => $billMonth->format('F Y'),
            'zoneOptions' => $zoneOptions,
            'filters' => [
                'zone_route' => $zoneRoute,
                'bill_month' => $billMonthInput,
                'status_month' => $statusMonth->format('Y-m'),
            ],
        ]);
    }

    /**
     * JSON list for Visual Summary consumer status drill-down modal.
     */
    public function visualSummaryConsumerStatusList(Request $request)
    {
        $request->validate([
            'type' => ['required', 'string', 'in:active,new_connection,disconnected,reconnected'],
            'zone_route' => ['nullable', 'string'],
            'bill_month' => ['nullable', 'string'],
            'status_month' => ['nullable', 'string'],
        ]);

        $type = (string) $request->input('type');
        $zoneRoute = trim((string) $request->input('zone_route', ''));
        $now = Carbon::now();
        $todayEnd = $now->copy()->endOfDay();
        $billMonth = $this->visualSummaryParseMonth(
            trim((string) $request->input('bill_month', $now->format('Y-m'))),
            $now
        );
        $statusMonthInput = trim((string) $request->input('status_month', $billMonth->format('Y-m')));
        $statusMonth = $this->visualSummaryParseMonth($statusMonthInput, $billMonth);
        $statusMonthStart = $statusMonth->copy()->startOfMonth()->startOfDay();
        $statusMonthEnd = $statusMonth->copy()->endOfMonth()->endOfDay();
        $statusSnapshotEnd = $statusMonth->copy()->endOfMonth()->endOfDay();
        if ($statusSnapshotEnd->gt($todayEnd)) {
            $statusSnapshotEnd = $todayEnd->copy();
        }
        if ($statusMonthEnd->gt($todayEnd)) {
            $statusMonthEnd = $todayEnd->copy();
        }

        $records = collect();

        if ($type === 'active' || $type === 'new_connection') {
            $query = ConsumerZone::query();
            if ($zoneRoute !== '') {
                ConsumerZone::applyZoneCodeConstraint($query, $zoneRoute);
            }

            if ($type === 'active') {
                if (Schema::hasColumn('consumer_zone', 'created_at')) {
                    $query->where(function ($w) use ($statusSnapshotEnd) {
                        $w->whereNull(mr_col('created_at'))
                            ->orWhere(mr_col('created_at'), '<=', $statusSnapshotEnd);
                    });
                }
                $query->whereRaw("UPPER(TRIM(COALESCE(status_code, ''))) IN ('A', 'ACTIVE')");
            } else {
                if (Schema::hasColumn('consumer_zone', 'install_date')) {
                    $query->whereNotNull(mr_col('install_date'))
                        ->whereBetween(mr_col('install_date'), [$statusMonthStart->toDateString(), $statusMonthEnd->toDateString()]);
                } elseif (Schema::hasColumn('consumer_zone', 'created_at')) {
                    $query->whereBetween(mr_col('created_at'), [$statusMonthStart, $statusMonthEnd]);
                } else {
                    $query->whereRaw('0 = 1');
                }
            }

            $records = $query
                ->orderBy(mr_col('zone_code'))
                ->orderBy(mr_col('account_name'))
                ->limit(500)
                ->get()
                ->map(function (ConsumerZone $consumer) {
                    return [
                        'account_no' => $consumer->account_no,
                        'account_name' => $consumer->account_name,
                        'address' => $consumer->address,
                        'zone_code' => $consumer->zone_code,
                        'status' => $consumer->status_label,
                        'category' => $consumer->category_code,
                        'meter_number' => $consumer->meter_number,
                        'created_at' => $consumer->created_at
                            ? Carbon::parse($consumer->created_at)->format('m/d/Y')
                            : ($consumer->install_date
                                ? Carbon::parse($consumer->install_date)->format('m/d/Y')
                                : '—'),
                    ];
                });
        } elseif (Schema::hasTable('disconnection_orders')) {
            $czIdCol = DisconnectionOrder::consumerZoneIdColumn();
            $query = DisconnectionOrder::query()
                ->with(['consumerZone', 'disconnector'])
                ->join(mr_col('consumer_zone as cz'), 'cz.id', '=', 'disconnection_orders.' . $czIdCol);

            if ($zoneRoute !== '') {
                ConsumerZone::applyZoneCodeConstraint($query, $zoneRoute, 'cz.zone_code');
            }

            if ($type === 'disconnected') {
                $query->where(mr_col('disconnection_orders.status'), 'disconnected')
                    ->whereNotNull(mr_col('disconnection_orders.disconnected_at'))
                    ->whereBetween(mr_col('disconnection_orders.disconnected_at'), [$statusMonthStart->toDateString(), $statusMonthEnd->toDateString()])
                    ->orderByDesc(mr_col('disconnection_orders.disconnected_at'));
            } else {
                $query->where(mr_col('disconnection_orders.status'), 'reconnected')
                    ->whereBetween(mr_col('disconnection_orders.updated_at'), [$statusMonthStart, $statusMonthEnd])
                    ->orderByDesc(mr_col('disconnection_orders.updated_at'));
            }

            $records = $query
                ->select('disconnection_orders.*')
                ->limit(500)
                ->get()
                ->map(function (DisconnectionOrder $order) use ($type) {
                    $disconnectedAt = $order->disconnected_at
                        ? Carbon::parse($order->disconnected_at)->format('m/d/Y')
                        : '—';
                    $reconnectedAt = $order->updated_at
                        ? Carbon::parse($order->updated_at)->format('m/d/Y h:i A')
                        : '—';
                    $outstanding = round((float) ($order->total_outstanding ?? 0), 2);

                    return [
                        'disconnected_at' => $disconnectedAt,
                        'reconnected_at' => $reconnectedAt,
                        'account_no' => $order->account_no,
                        'account_name' => $order->account_name,
                        'zone_code' => $order->zone_code,
                        'status' => ucfirst((string) $order->status),
                        'disconnected_by' => optional($order->disconnector)->name ?? '—',
                        'reconnected_by' => $type === 'reconnected' ? (optional($order->disconnector)->name ?? '—') : '—',
                        'outstanding' => '₱ ' . $this->visualSummaryFormatCurrency($outstanding),
                    ];
                });
        }

        return response()->json([
            'success' => true,
            'type' => $type,
            'month_label' => $statusMonth->format('F Y'),
            'count' => $records->count(),
            'records' => $records->values(),
        ]);
    }

    /**
     * JSON list for Visual Summary disconnection-by-zone drill-down modal.
     * Matches Disconnection Management → Saved / Assigned Orders (status = assigned).
     */
    public function visualSummaryDisconnectionOrdersByZone(Request $request)
    {
        $request->validate([
            'zone_code' => ['required', 'string'],
        ]);

        if (!Schema::hasTable('disconnection_orders')) {
            return response()->json([
                'success' => true,
                'zone_code' => trim((string) $request->input('zone_code')),
                'count' => 0,
                'orders' => [],
            ]);
        }

        $zoneCode = trim((string) $request->input('zone_code'));
        $czIdCol = DisconnectionOrder::consumerZoneIdColumn();

        $orderModels = DisconnectionOrder::query()
            ->with(['consumerZone', 'disconnector'])
            ->join(mr_col('consumer_zone as cz'), 'cz.id', '=', 'disconnection_orders.' . $czIdCol)
            ->where(mr_col('disconnection_orders.status'), 'assigned')
            ->where(function ($q) use ($zoneCode) {
                ConsumerZone::applyZoneCodeConstraint($q, $zoneCode, 'cz.zone_code');
            })
            ->select('disconnection_orders.*')
            ->orderByDesc(mr_col('disconnection_orders.created_at'))
            ->limit(500)
            ->get();

        $currentBillByConsumer = $this->visualSummaryLatestCurrentBillsByConsumerZoneIds(
            $orderModels->pluck('consumer_zone_id')->filter()->unique()->values()->all()
        );

        $orders = $orderModels->map(function (DisconnectionOrder $order) use ($currentBillByConsumer) {
            $outstanding = round((float) ($order->total_outstanding ?? 0), 2);
            $rawCurrentBill = (float) $currentBillByConsumer->get((int) $order->consumer_zone_id, 0);
            $currentBillWithWm = round($rawCurrentBill + 20, 2);

            return [
                'date_saved' => $order->created_at
                    ? Carbon::parse($order->created_at)->format('M d, Y h:i A')
                    : '—',
                'account_no' => $order->account_no ?? '—',
                'account_name' => $order->account_name ?? '—',
                'assigned_to' => optional($order->disconnector)->name ?? 'Unassigned',
                'current_billing' => number_format($currentBillWithWm, 2, '.', ','),
                'outstanding' => number_format($outstanding, 2, '.', ','),
                'status' => ucfirst((string) ($order->status ?? 'Assigned')),
            ];
        });

        return response()->json([
            'success' => true,
            'zone_code' => $zoneCode,
            'count' => $orders->count(),
            'orders' => $orders->values(),
        ]);
    }

    /**
     * Latest downloaded_readings.current_billing per consumer_zone_id (same source as Disconnection Management).
     *
     * @param  list<int|string>  $consumerZoneIds
     */
    protected function visualSummaryLatestCurrentBillsByConsumerZoneIds(array $consumerZoneIds): Collection
    {
        $ids = collect($consumerZoneIds)->map(fn ($id) => (int) $id)->filter()->unique()->values()->all();
        if ($ids === [] || !Schema::hasTable('downloaded_readings') || !Schema::hasColumn('downloaded_readings', 'current_billing')) {
            return collect();
        }

        $czCol = Schema::hasColumn('downloaded_readings', 'consumer_zone_id')
            ? 'consumer_zone_id'
            : null;
        if ($czCol === null) {
            return collect();
        }

        return DB::table(mr_col('downloaded_readings as dr'))
            ->whereIn(mr_col('dr.' . $czCol), $ids)
            ->whereNotNull(mr_col('dr.current_billing'))
            ->orderBy(mr_col('dr.' . $czCol))
            ->orderByDesc(mr_col('dr.reading_date'))
            ->orderByDesc(mr_col('dr.created_at'))
            ->orderByDesc(mr_col('dr.id'))
            ->get([mr_col('dr.' . $czCol . ' as consumer_zone_id'), mr_col('dr.current_billing')])
            ->groupBy(fn ($row) => (int) $row->consumer_zone_id)
            ->map(function ($items) {
                $first = $items->first();

                return $first ? (float) ($first->current_billing ?? 0) : 0.0;
            });
    }

    /**
     * Consumer Ledger Report (traditional ledger card layout).
     */
    public function consumerLedgerReport(Request $request)
    {
        $filters = $this->consumerLedgerFiltersFromRequest($request);
        $zones = $this->consumerLedgerZoneOptions();

        $consumersQuery = $this->consumerLedgerConsumersQuery($filters);
        $selectedConsumer = null;
        $ledgerRows = collect();
        $beginning = null;

        if ($filters['account_no'] !== '') {
            $selectedConsumer = (clone $consumersQuery)->first();
            if ($selectedConsumer) {
                $card = app(ConsumerLedgerCardBuilder::class)->build($selectedConsumer, $filters);
                $ledgerRows = $card['rows'];
                $beginning = $card['beginning'];
            }
        }

        $consumerList = $filters['account_no'] === ''
            ? $this->sortConsumerLedgerConsumersAsc(
                (clone $consumersQuery)->get(['id', 'account_no', 'account_name', 'meter_number'])
            )
            : collect();

        $consumerCount = (clone $consumersQuery)->count();

        return view('reports.system-report.service-request-report', [
            'zones' => $zones,
            'filters' => $filters,
            'selectedConsumer' => $selectedConsumer,
            'ledgerRows' => $ledgerRows,
            'beginning' => $beginning,
            'consumerList' => $consumerList,
            'consumerCount' => $consumerCount,
        ]);
    }

    /**
     * Multi-sheet Excel export: one sheet per consumer (Consumer_Ledger_Report.xlsx).
     */
    public function exportConsumerLedgerReport(Request $request)
    {
        @ini_set('memory_limit', '1024M');
        @ini_set('max_execution_time', '300');

        $filters = $this->consumerLedgerFiltersFromRequest($request);

        if ($this->consumerLedgerFiltersAreEmpty($filters)) {
            return redirect()
                ->route('service-request-report', $request->query())
                ->with('error', 'Select a Zone before exporting.');
        }

        $consumers = $this->sortConsumerLedgerConsumersAsc(
            $this->consumerLedgerConsumersQuery($filters)->get()
        );

        if ($consumers->isEmpty()) {
            return redirect()
                ->route('service-request-report', $request->query())
                ->with('error', 'No consumers matched the selected filters.');
        }

        if ($consumers->count() > 500) {
            return redirect()
                ->route('service-request-report', $request->query())
                ->with('error', 'Too many consumers ('.$consumers->count().'). Narrow Status or Zone. Maximum 500 per export.');
        }

        if (! class_exists(\Maatwebsite\Excel\Facades\Excel::class)) {
            return redirect()
                ->route('service-request-report', $request->query())
                ->with('error', 'Excel export is not available. Install maatwebsite/excel.');
        }

        return \Maatwebsite\Excel\Facades\Excel::download(
            new ConsumerLedgerMultiSheetExport($consumers, $filters),
            'Consumer_Ledger_Report.xlsx'
        );
    }

    /**
     * @return array{status: string, zone: string, as_of: string, account_no: string}
     */
    protected function consumerLedgerFiltersFromRequest(Request $request): array
    {
        $asOfInput = trim((string) $request->input('as_of', ''));
        try {
            $asOf = $asOfInput !== ''
                ? Carbon::parse($asOfInput)->format('Y-m-d')
                : Carbon::now()->format('Y-m-d');
        } catch (\Exception $e) {
            $asOf = Carbon::now()->format('Y-m-d');
        }

        return [
            'status' => trim((string) $request->input('status', '')),
            'zone' => trim((string) $request->input('zone', '')),
            'as_of' => $asOf,
            'account_no' => trim((string) $request->input('account_no', '')),
        ];
    }

    /**
     * @param  array{status: string, zone: string, as_of: string, account_no: string}  $filters
     */
    protected function consumerLedgerFiltersAreEmpty(array $filters): bool
    {
        return $filters['zone'] === '';
    }

    protected function consumerLedgerZoneOptions(): array
    {
        return ConsumerZone::query()
            ->select('zone_code')
            ->whereNotNull(mr_col('zone_code'))
            ->where(mr_col('zone_code'), '!=', '')
            ->distinct()
            ->orderBy(mr_col('zone_code'))
            ->pluck('zone_code')
            ->toArray();
    }

    /**
     * @param  array{status: string, zone: string, as_of: string, account_no: string}  $filters
     */
    protected function consumerLedgerConsumersQuery(array $filters)
    {
        $query = ConsumerZone::query()
            ->whereNotNull(mr_col('account_no'));

        $this->applyConsumerLedgerAccountNoAscOrder($query);

        if ($filters['zone'] !== '') {
            $query->where(mr_col('zone_code'), $filters['zone']);
        }

        $this->applyConsumerLedgerStatusFilter($query, $filters['status'] ?? '');

        if ($filters['account_no'] !== '') {
            $query->where(mr_col('account_no'), $filters['account_no']);
        }

        // As-of date limits ledger rows in ConsumerLedgerCardBuilder, not which consumers appear in the list/export.

        return $query;
    }

    /**
     * Ascending account order (e.g. 081-12-4428 by last segment 4428, then full account_no).
     */
    protected function applyConsumerLedgerAccountNoAscOrder($query): void
    {
        $dbDriver = DB::connection()->getDriverName();
        if (in_array($dbDriver, ['mysql', 'mariadb'], true)) {
            $query->orderByRaw(
                'CAST(SUBSTRING_INDEX(TRIM(COALESCE(account_no, "")), "-", -1) AS UNSIGNED) ASC'
            );
        }

        $query->orderBy(mr_col('account_no'), 'asc');
    }

    /**
     * @param  Collection<int, ConsumerZone>  $consumers
     * @return Collection<int, ConsumerZone>
     */
    protected function sortConsumerLedgerConsumersAsc(Collection $consumers): Collection
    {
        $dbDriver = DB::connection()->getDriverName();
        if (in_array($dbDriver, ['mysql', 'mariadb'], true)) {
            return $consumers->values();
        }

        $accountTailKey = static function (?string $accountNo): int {
            $acc = trim((string) $accountNo);
            if ($acc === '') {
                return 0;
            }
            $pos = strrpos($acc, '-');
            $tail = $pos === false ? $acc : substr($acc, $pos + 1);

            return (int) preg_replace('/\D/', '', $tail);
        };

        return $consumers
            ->sortBy([
                fn ($consumer) => $accountTailKey($consumer->account_no ?? null),
                fn ($consumer) => strtolower(trim((string) ($consumer->account_no ?? ''))),
            ])
            ->values();
    }

    protected function applyConsumerLedgerStatusFilter($query, string $status): void
    {
        if ($status === '' || $status === 'All Status') {
            return;
        }

        $statusMap = [
            'A - ACTIVE' => ['A', 'ACTIVE', 'Active', 'active'],
            'P - PENDING' => ['P', 'PENDING', 'Pending', 'pending'],
            'X - DISCONNECTED' => ['X', 'DISCONNECTED', 'Disconnected', 'disconnected', 'D'],
        ];

        if (isset($statusMap[$status])) {
            $query->whereIn(mr_col('status_code'), $statusMap[$status]);
        }
    }

    /**
     * Statement of Account: successful readings × charge per consumer (From–To invoice).
     */
    public function statementOfAccount(Request $request, StatementOfAccountReportService $service): View
    {
        return view('reports.system-report.statement-of-account', $service->buildReportData($request));
    }

    /**
     * Export Statement of Account (invoice lines + optional detail) to Excel.
     */
    public function exportStatementOfAccount(Request $request, StatementOfAccountReportService $service)
    {
        $data = $service->buildReportData($request);
        $invoiceRows = $data['invoiceRows'] ?? $data['monthlyRows'];
        $detailRows = $data['detailRows'];
        $charge = (float) $data['chargePerConsumer'];
        $totals = $data['totals'];
        $description = (string) ($data['description'] ?? StatementOfAccountReportService::DEFAULT_DESCRIPTION);

        $exportRows = collect();
        $exportRows->push([
            'Section' => 'INVOICE',
            'Date' => '',
            'Description' => '',
            'Zone' => '',
            'Account #' => '',
            'Account Name' => '',
            'Qty' => '',
            'Rate (₱)' => '',
            'Amount (₱)' => '',
            'Reading Date' => '',
            'Status' => '',
        ]);

        foreach ($invoiceRows as $row) {
            $exportRows->push([
                'Section' => 'Line',
                'Date' => $row->date_label ?? $row->reading_month_label,
                'Description' => $row->description ?? $description,
                'Zone' => $data['selectedZone'] ? 'Zone ' . $data['selectedZone'] : 'All Zones',
                'Account #' => '',
                'Account Name' => '',
                'Qty' => number_format((float) ($row->quantity ?? $row->successful_consumers), 2, '.', ''),
                'Rate (₱)' => number_format($row->rate, 2, '.', ''),
                'Amount (₱)' => number_format($row->amount, 2, '.', ''),
                'Reading Date' => '',
                'Status' => '',
            ]);
        }

        $exportRows->push([
            'Section' => 'SUBTOTAL',
            'Date' => '',
            'Description' => '',
            'Zone' => '',
            'Account #' => '',
            'Account Name' => '',
            'Qty' => $totals['consumers'],
            'Rate (₱)' => number_format($charge, 2, '.', ''),
            'Amount (₱)' => number_format($totals['subtotal'] ?? $totals['amount'] ?? 0, 2, '.', ''),
            'Reading Date' => '',
            'Status' => '',
        ]);

        $exportRows->push([
            'Section' => 'INTEREST',
            'Date' => '',
            'Description' => '',
            'Zone' => '',
            'Account #' => '',
            'Account Name' => '',
            'Qty' => '',
            'Rate (₱)' => '',
            'Amount (₱)' => number_format($totals['interest'] ?? 0, 2, '.', ''),
            'Reading Date' => '',
            'Status' => '',
        ]);

        $exportRows->push([
            'Section' => 'TOTAL DUE',
            'Date' => '',
            'Description' => '',
            'Zone' => '',
            'Account #' => '',
            'Account Name' => '',
            'Qty' => '',
            'Rate (₱)' => '',
            'Amount (₱)' => number_format($totals['total_due'] ?? ($totals['subtotal'] ?? 0), 2, '.', ''),
            'Reading Date' => '',
            'Status' => '',
        ]);

        if ($detailRows->isNotEmpty()) {
            $exportRows->push([
                'Section' => 'CONSUMER DETAIL',
                'Date' => '',
                'Description' => '',
                'Zone' => '',
                'Account #' => '',
                'Account Name' => '',
                'Qty' => '',
                'Rate (₱)' => '',
                'Amount (₱)' => '',
                'Reading Date' => '',
                'Status' => '',
            ]);

            foreach ($detailRows as $row) {
                $exportRows->push([
                    'Section' => 'Detail',
                    'Date' => optional($row->bill_month)->format('F Y') ?? '',
                    'Description' => $description,
                    'Zone' => $row->zone ?? '',
                    'Account #' => $row->account_number ?? '',
                    'Account Name' => $row->account_name ?? '',
                    'Qty' => '1.00',
                    'Rate (₱)' => number_format($row->charge, 2, '.', ''),
                    'Amount (₱)' => number_format($row->charge, 2, '.', ''),
                    'Reading Date' => optional($row->reading_date)->format('Y-m-d') ?? '',
                    'Status' => $row->status ?? '',
                ]);
            }
        }

        if (! class_exists(\Maatwebsite\Excel\Facades\Excel::class)) {
            return redirect()
                ->route('statement-of-account', $request->query())
                ->with('error', 'Excel export is not available. Laravel Excel package is missing.');
        }

        $filename = 'statement-of-account-' . ($data['fromMonthInput'] ?? '') . '-to-' . ($data['toMonthInput'] ?? '') . '.xlsx';

        return \Maatwebsite\Excel\Facades\Excel::download(
            new class($exportRows) implements \Maatwebsite\Excel\Concerns\FromCollection, \Maatwebsite\Excel\Concerns\WithHeadings, \Maatwebsite\Excel\Concerns\WithTitle {
                protected $data;

                public function __construct($data)
                {
                    $this->data = collect($data);
                }

                public function collection()
                {
                    return $this->data;
                }

                public function headings(): array
                {
                    return [
                        'Section',
                        'Date',
                        'Description',
                        'Zone',
                        'Account #',
                        'Account Name',
                        'Qty',
                        'Rate (₱)',
                        'Amount (₱)',
                        'Reading Date',
                        'Status',
                    ];
                }

                public function title(): string
                {
                    return 'Statement of Account';
                }
            },
            $filename
        );
    }
}
