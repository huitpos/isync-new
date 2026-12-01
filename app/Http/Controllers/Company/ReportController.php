<?php

namespace App\Http\Controllers\Company;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;

use App\Models\Transaction;
use App\Models\CutOff;
use App\Models\PaymentType;
use App\Models\DiscountType;
use App\Models\EndOfDay;
use App\Models\Discount;
use App\Models\Branch;
use App\Models\Product;

use App\DataTables\Company\Reports\TransactionsDataTable;
use App\Exports\SalesTransactionReportExport;
use App\Exports\VoidTransactionsReportExport;
use App\Exports\VatSalesReportExport;
use App\Exports\XReadingReportExport;
use App\Exports\ZReadingReportExport;
use App\Exports\SalesInvoicesReportExport;
use App\Exports\PaymentSummaryReportExport;
use App\Exports\DiscountsReportExport;
use App\Exports\ItemSalesReportExport;
use App\Exports\AuditTrailReportExport;
use App\Exports\BirSalesSummaryReportExport;
use App\Exports\BirSeniorSalesReportExport;
use App\Exports\BirPwdSalesReportExport;
use App\Exports\BirNaacSalesReportExport;
use App\Exports\BirSoloParentSalesReportExport;
use App\Exports\CategorySalesReportExport;
use App\Exports\DepartmentSalesReportExport;
use App\Exports\SalesReturnReportExport;
use App\Exports\SubCategorySalesReportExport;
use App\Exports\HourlySalesReportExport;
use App\Exports\HourlySalesSummaryExport;
use App\Exports\MonthlySalesSummaryExport;
use App\Exports\TopPerformingProductsExport;
use App\Exports\SafekeepingReportExport;
use App\Exports\HourlyTransactionReportExport;
use App\Models\AuditTrail;
use App\Models\PosMachine;
use Illuminate\Support\Facades\DB;

use Carbon\Carbon;

use App\Http\Controllers\Concerns\AccountReceivableQueries;

class ReportController extends Controller
{
    use AccountReceivableQueries;

    public function transactions(Request $request, TransactionsDataTable $dataTable)
    {
        $company = $request->attributes->get('company');
        return $dataTable->with('company_id', $company->id)
            ->render('company.reports.transactions', compact('company'));
    }

    public function viewTransaction(Request $request, $companySlug, $id)
    {
        $company = $request->attributes->get('company');
        $branches = $company->branches;

        $branchIds = $branches->pluck('id')->unique();

        $transaction = Transaction::where(['id' => $id])
            ->whereIn('branch_id', $branchIds)
            ->first();
        if (!$transaction) {
            abort(404);
        }

        return view('company.reports.viewTransaction', compact('company', 'transaction'));
    }

    public function salesInvoicesReport(Request $request)
    {
        $company = $request->attributes->get('company');

        $branches = $company->activeBranches;
        
        $branchId = (int) $request->query('branch_id', $branches->first()->id); // CL-080

        $dateParam = $request->input('date_range', null);

        $startDate = Carbon::now()->format('Y-m-d 00:00:00');
        $endDate = Carbon::now()->format('Y-m-d 23:59:59');
        if ($dateParam) {
            list($startDate, $endDate) = explode(" - ", $dateParam);

            $startDate = Carbon::parse($startDate)->format('Y-m-d 00:00:00');
            $endDate = Carbon::parse($endDate)->format('Y-m-d 23:59:59');
        }

        if ($request->isMethod('post')) {
            $branch = Branch::find($branchId);
            
            ini_set('max_execution_time', 0);

            return Excel::download(new SalesInvoicesReportExport($branchId, $startDate, $endDate), "$branch->name - Sales Invoices Report.xlsx");
        }

        $transactions = Transaction::where('branch_id', $branchId)
            ->where('is_complete', true)
            ->whereRaw('NOT (is_account_receivable = 1 AND is_account_receivable_redeem = 0)') // CL-062: unpaid charge is not a sale until paid
            ->whereBetween('completed_at', [$startDate, $endDate])
            ->get();

        $selectedRangeParam = $request->input('selectedRange', 'Today');
        $startDateParam = $request->input('startDate', null);
        $endDateParam = $request->input('endDate', null);

        return view('company.reports.salesInvoicesReport', compact('company', 'branches', 'transactions', 'branchId', 'dateParam', 'selectedRangeParam', 'startDateParam', 'endDateParam'));
    }

    public function paymentSummaryReport(Request $request)
    {
        $company = $request->attributes->get('company');

        $branches = $company->activeBranches;

        $branchId = (int) $request->query('branch_id', $branches->first()->id); // CL-080

        $dateParam = $request->input('date_range', null);

        $startDate = Carbon::now()->format('Y-m-d 00:00:00');
        $endDate = Carbon::now()->format('Y-m-d 23:59:59');
        if ($dateParam) {
            list($startDate, $endDate) = explode(" - ", $dateParam);

            $startDate = Carbon::parse($startDate)->format('Y-m-d 00:00:00');
            $endDate = Carbon::parse($endDate)->format('Y-m-d 23:59:59');
        }

        $payments = $this->paymentSummaryQuery($company, $branchId, $startDate, $endDate);

        if ($request->isMethod('post')) {
            $branch = Branch::find($branchId);

            return Excel::download(
                new PaymentSummaryReportExport($payments, $branch, $startDate, $endDate),
                "$branch->name - Payment Summary Report.xlsx"
            );
        }

        $selectedRangeParam = $request->input('selectedRange', 'Today');
        $startDateParam = $request->input('startDate', null);
        $endDateParam = $request->input('endDate', null);

        return view('company.reports.paymentSummaryReport', compact('company', 'branches', 'payments', 'branchId', 'dateParam', 'selectedRangeParam', 'startDateParam', 'endDateParam'));
    }

    private function paymentSummaryQuery($company, $branchId, $startDate, $endDate)
    {
        return DB::table('transactional_db.transactions')
            ->select(
                DB::raw('payments.payment_type_name as payment_type'),
                DB::raw('COUNT(DISTINCT transactions.id) as qty'),
                DB::raw('SUM(payments.amount) as amount')
            )
            ->join('branches', function ($join) use ($company, $branchId) {
                $join->on('transactions.branch_id', '=', 'branches.id')
                    ->where('branches.company_id', '=', $company->id);

                if ($branchId) {
                    $join->where('branches.id', '=', $branchId);
                }
            })
            ->join('transactional_db.payments', function ($join) use ($company, $branchId) {
                $join->on('transactions.transaction_id', '=', 'payments.transaction_id')
                    ->on('transactions.branch_id', '=', 'payments.branch_id')
                    ->on('transactions.pos_machine_id', '=', 'payments.pos_machine_id')
                    ->where('branches.company_id', '=', $company->id);

                if ($branchId) {
                    $join->where('branches.id', '=', $branchId);
                }
            })
            ->where('transactions.is_complete', true)
            ->whereRaw('NOT (transactions.is_account_receivable = 1 AND transactions.is_account_receivable_redeem = 0)') // CL-062: unpaid charge is not a sale until paid
            ->where('transactions.is_void', false)
            ->where('payments.is_void', false)                 // CL-082: a payment line removed before completing is not money received
            ->where('payments.is_account_receivable', false)   // CL-082: the "Charge" line of a paid charge is not money; its real payment (cash, GCash...) is counted
            ->whereBetween('transactions.completed_at', [$startDate, $endDate])
            ->groupBy('payments.payment_type_name')
            ->orderByDesc('amount')
            ->get()
            ->map(function ($p) use ($company, $branchId, $startDate, $endDate) {
                // CL-082: cash is recorded as handed over; the change given back is not money kept
                if ($p->payment_type === 'Cash') {
                    $change = DB::table('transactional_db.transactions')->join('branches', 'branches.id', '=', 'transactions.branch_id')
                        ->where('branches.company_id', $company->id)->when($branchId, fn ($q) => $q->where('transactions.branch_id', $branchId))
                        ->where('transactions.is_complete', true)->where('transactions.is_void', false)
                        ->whereRaw('NOT (transactions.is_account_receivable = 1 AND transactions.is_account_receivable_redeem = 0)')
                        ->whereBetween('transactions.completed_at', [$startDate, $endDate])->sum('transactions.change');
                    $p->amount = (float) $p->amount - (float) $change;
                }
                return $p;
            })->sortByDesc('amount')->values();
    }

    public function paymentSummaryDetails(Request $request)
    {
        $company = $request->attributes->get('company');
        $branches = $company->activeBranches;

        if (!$request->has('payment_type')) {
            abort(404);
        }

        $paymentType = $request->query('payment_type');
        $branchId = (int) $request->query('branch_id', $branches->first()->id); // CL-080
        $branch = $branches->firstWhere('id', (int) $branchId);

        if (!$branch) {
            abort(404);
        }

        $dateParam = $request->input('date_range', null);

        $startDate = Carbon::now()->format('Y-m-d 00:00:00');
        $endDate = Carbon::now()->format('Y-m-d 23:59:59');
        if ($dateParam) {
            list($startDate, $endDate) = explode(" - ", $dateParam);

            $startDate = Carbon::parse($startDate)->format('Y-m-d 00:00:00');
            $endDate = Carbon::parse($endDate)->format('Y-m-d 23:59:59');
        }

        if ($request->ajax()) {
            return $this->paymentSummaryDetailsData($company, $branchId, $startDate, $endDate, $paymentType, $request);
        }

        return view('company.reports.paymentSummaryDetails', compact('company', 'branch', 'paymentType', 'startDate', 'endDate'));
    }

    private function paymentSummaryDetailsData($company, $branchId, $startDate, $endDate, $paymentType, Request $request)
    {
        $base = $this->paymentSummaryDetailsBaseQuery($company, $branchId, $startDate, $endDate, $paymentType);
        $filtered = clone $base;

        $search = trim((string) $request->input('search.value', ''));
        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $filtered->where(function ($query) use ($like, $branchId) {
                $query->where('transactions.receipt_number', 'like', $like)
                    ->orWhere('transactions.cashier_name', 'like', $like)
                    ->orWhere('transactions.shift_number', 'like', $like)
                    ->orWhere('pos_machines.machine_number', 'like', $like)
                    ->orWhere('transactions.completed_at', 'like', $like)
                    ->orWhereExists(function ($details) use ($like, $branchId) {
                        $details->select(DB::raw(1))
                            ->from('transactional_db.payment_other_informations as payment_details')
                            ->whereColumn('payment_details.payment_id', 'payments.payment_id')
                            ->whereColumn('payment_details.pos_machine_id', 'payments.pos_machine_id')
                            ->whereColumn('payment_details.transaction_id', 'payments.transaction_id')
                            ->where('payment_details.branch_id', $branchId)
                            ->where('payment_details.is_void', false)
                            ->where(function ($fields) use ($like) {
                                $fields->where('payment_details.name', 'like', $like)
                                    ->orWhere('payment_details.value', 'like', $like);
                            });
                    });
            });
        }

        $totals = (clone $base)
            ->cloneWithout(['columns', 'orders'])
            ->selectRaw("COUNT(*) as row_count, COALESCE(SUM((payments.amount - CASE WHEN payments.payment_type_name = 'Cash' THEN COALESCE(transactions.`change`, 0) ELSE 0 END)), 0) as amount_total") // CL-083: total = money kept
            ->first();

        if ($search === '') {
            $recordsFiltered = (int) $totals->row_count;
            $totalAmount = (float) $totals->amount_total;
        } else {
            $filteredTotals = (clone $filtered)
                ->cloneWithout(['columns', 'orders'])
                ->selectRaw("COUNT(*) as row_count, COALESCE(SUM((payments.amount - CASE WHEN payments.payment_type_name = 'Cash' THEN COALESCE(transactions.`change`, 0) ELSE 0 END)), 0) as amount_total") // CL-083: total = money kept
                ->first();
            $recordsFiltered = (int) $filteredTotals->row_count;
            $totalAmount = (float) $filteredTotals->amount_total;
        }

        $orderColumns = [
            0 => 'transactions.completed_at',
            1 => 'pos_machines.machine_number',
            2 => 'transactions.receipt_number',
            3 => 'transactions.cashier_name',
            4 => 'transactions.shift_number',
            5 => 'cut_offs.reading_number',
            7 => 'payments.amount',
            8 => 'transactions.change',
            9 => DB::raw("(payments.amount - CASE WHEN payments.payment_type_name = 'Cash' THEN COALESCE(transactions.`change`, 0) ELSE 0 END)"),
        ];
        $orderIndex = (int) $request->input('order.0.column', 0);
        $orderColumn = $orderColumns[$orderIndex] ?? 'transactions.completed_at';
        $orderDirection = $request->input('order.0.dir') === 'desc' ? 'desc' : 'asc';

        $start = max(0, (int) $request->input('start', 0));
        $length = (int) $request->input('length', 25);
        if ($length < 1 || $length > 100) {
            $length = 25;
        }

        $rows = (clone $filtered)
            ->orderBy($orderColumn, $orderDirection)
            ->offset($start)
            ->limit($length)
            ->get();

        $details = $this->paymentSummaryDetailFields($rows, $branchId);

        $data = $rows->map(function ($payment) use ($details) {
            $key = $payment->payment_id . '-' . $payment->pos_machine_id . '-' . $payment->transaction_id;
            $lines = $details->get($key, collect())->map(function ($detail) {
                return '<div>' . e($detail->name) . ': ' . e($detail->value) . '</div>';
            })->implode('');

            $change = $payment->payment_type_name === 'Cash' ? (float) $payment->change : 0.0; // CL-083
            return [
                'x_number' => $payment->x_number ?? '-',  // CL-083: the X (cashier reading) this sale falls under; '-' = no X yet
                'handed_over' => number_format($payment->amount, 2),
                'change' => number_format($change, 2),
                'kept' => number_format((float) $payment->amount - $change, 2),
                'date' => Carbon::parse($payment->completed_at)->format('Y-m-d h:i A'),
                'machine_number' => $payment->machine_number,
                'receipt_number' => $payment->receipt_number,
                'cashier_name' => $payment->cashier_name,
                'shift_number' => $payment->shift_number,
                'details' => $lines,
                'amount' => number_format($payment->amount, 2),
            ];
        });

        return response()->json([
            'draw' => (int) $request->input('draw'),
            'recordsTotal' => (int) $totals->row_count,
            'recordsFiltered' => $recordsFiltered,
            'data' => $data,
            'totalAmount' => number_format($totalAmount, 2),
        ]);
    }

    private function paymentSummaryDetailsBaseQuery($company, $branchId, $startDate, $endDate, $paymentType)
    {
        return DB::table('transactional_db.transactions')
            ->select(
                'transactions.completed_at',
                'transactions.receipt_number',
                'transactions.cashier_name',
                'transactions.shift_number',
                'pos_machines.machine_number',
                'payments.amount',
                'payments.payment_id',
                'payments.transaction_id',
                'payments.branch_id',
                'payments.pos_machine_id',
                'payments.payment_type_name',
                'transactions.change',          // CL-083
                'cut_offs.reading_number as x_number'
            )
            ->leftJoin('transactional_db.cut_offs', function ($j) { // CL-083: the X this sale belongs to
                $j->on('cut_offs.branch_id', '=', 'transactions.branch_id')->on('cut_offs.pos_machine_id', '=', 'transactions.pos_machine_id')
                    ->on('cut_offs.cut_off_id', '=', 'transactions.cut_off_id');
            })
            ->join('branches', function ($join) use ($company, $branchId) {
                $join->on('transactions.branch_id', '=', 'branches.id')
                    ->where('branches.company_id', '=', $company->id)
                    ->where('branches.id', '=', $branchId);
            })
            ->join('transactional_db.payments', function ($join) use ($company, $branchId) {
                $join->on('transactions.transaction_id', '=', 'payments.transaction_id')
                    ->on('transactions.branch_id', '=', 'payments.branch_id')
                    ->on('transactions.pos_machine_id', '=', 'payments.pos_machine_id')
                    ->where('branches.company_id', '=', $company->id)
                    ->where('branches.id', '=', $branchId);
            })
            ->leftJoin('pos_machines', 'transactions.pos_machine_id', '=', 'pos_machines.id')
            ->where('transactions.is_complete', true)
            ->whereRaw('NOT (transactions.is_account_receivable = 1 AND transactions.is_account_receivable_redeem = 0)') // CL-062: unpaid charge is not a sale until paid
            ->where('transactions.is_void', false)
            ->where('payments.is_void', false)                // CL-083: same rules as the summary (CL-082)
            ->where('payments.is_account_receivable', false)
            ->whereBetween('transactions.completed_at', [$startDate, $endDate])
            ->when(
                $paymentType === null || $paymentType === '',
                function ($query) {
                    $query->whereNull('payments.payment_type_name');
                },
                function ($query) use ($paymentType) {
                    $query->where('payments.payment_type_name', $paymentType);
                }
            );
    }

    private function paymentSummaryDetailFields($payments, $branchId)
    {
        $paymentIds = $payments->pluck('payment_id')->filter()->unique()->values();

        if ($paymentIds->isEmpty()) {
            return collect();
        }

        return DB::table('transactional_db.payment_other_informations')
            ->where('branch_id', $branchId)
            ->where('is_void', false)
            ->whereIn('payment_id', $paymentIds)
            ->whereIn('transaction_id', $payments->pluck('transaction_id')->unique()->values())
            ->orderBy('payment_other_information_id')
            ->get()
            ->groupBy(function ($detail) {
                return $detail->payment_id . '-' . $detail->pos_machine_id . '-' . $detail->transaction_id;
            });
    }

    public function salesTransactionReport(Request $request)
    {
        $company = $request->attributes->get('company');

        $branches = $company->activeBranches;

        $branchId = (int) $request->query('branch_id', $branches->first()->id); // CL-080

        $dateParam = $request->input('date_range', null);

        $startDate = Carbon::now()->format('Y-m-d 00:00:00');
        $endDate = Carbon::now()->format('Y-m-d 23:59:59');
        if ($dateParam) {
            list($startDate, $endDate) = explode(" - ", $dateParam);

            $startDate = Carbon::parse($startDate)->format('Y-m-d 00:00:00');
            $endDate = Carbon::parse($endDate)->format('Y-m-d 23:59:59');
        }

        if ($request->isMethod('post')) {
            $branch = Branch::find($branchId);
            return Excel::download(new SalesTransactionReportExport($branchId, $startDate, $endDate), "$branch->name - Sales Transaction Report.xlsx");
        }

        $transactions = Transaction::where('branch_id', $branchId)
            ->where('is_complete', true)
            ->where('is_void', false)
            ->whereRaw('NOT (is_account_receivable = 1 AND is_account_receivable_redeem = 0)') // CL-061: an unpaid charge is not a sale until paid
            ->whereRaw('COALESCE(completed_at, treg) BETWEEN ? AND ?', [$startDate, $endDate]) // CL-058
            ->get();

        $selectedRangeParam = $request->input('selectedRange', 'Today');
        $startDateParam = $request->input('startDate', null);
        $endDateParam = $request->input('endDate', null);

        return view('company.reports.salesTransactionReport', compact('company', 'branches', 'transactions', 'branchId', 'dateParam', 'selectedRangeParam', 'startDateParam', 'endDateParam', 'selectedRangeParam', 'startDateParam', 'endDateParam'));
    }

    public function voidTransactionsReport(Request $request)
    {
        $company = $request->attributes->get('company');

        $branches = $company->activeBranches;

        $branchId = (int) $request->query('branch_id', $branches->first()->id); // CL-080
        $paymentTypeId = $request->query('payment_type_id', null);

        $dateParam = $request->input('date_range', null);

        $startDate = Carbon::now()->format('Y-m-d 00:00:00');
        $endDate = Carbon::now()->format('Y-m-d 23:59:59');
        if ($dateParam) {
            list($startDate, $endDate) = explode(" - ", $dateParam);

            $startDate = Carbon::parse($startDate)->format('Y-m-d 00:00:00');
            $endDate = Carbon::parse($endDate)->format('Y-m-d 23:59:59');
        }

        if ($request->isMethod('post')) {
            $branch = Branch::find($branchId);
            return Excel::download(new VoidTransactionsReportExport($branchId, $startDate, $endDate), "$branch->name - Void Transactions Report.xlsx");
        }

        $paymentTypes = PaymentType::where('company_id', $company->id)
            ->orWhereNull('company_id')
            ->where('status', 'active')
            ->with('fields')
            ->orderBy('name')
            ->get();

        $query = Transaction::where([
            'transactions.branch_id' => $branchId,
            'transactions.is_void' => true,
        ])
        ->whereBetween('transactions.treg', [$startDate, $endDate]);

        if ($paymentTypeId) {
            // Join payments if paymentTypeId is provided
            $query->join('payments', function($join) {
                $join->on('transactions.transaction_id', '=', 'payments.transaction_id');
                $join->on('transactions.branch_id', '=', 'payments.branch_id');
                $join->on('transactions.pos_machine_id', '=', 'payments.pos_machine_id');
            });

            $query->where('payments.payment_type_id', $paymentTypeId);

            $query->groupBy('transactions.id');
        }

        // Fetch the results
        $transactions = $query->select('transactions.*')->get(); // Ensure you're selecting valid columns

        $selectedRangeParam = $request->input('selectedRange', 'Today');
        $startDateParam = $request->input('startDate', null);
        $endDateParam = $request->input('endDate', null);

        return view('company.reports.voidTransactionsReport', compact('company', 'branches', 'transactions', 'branchId', 'dateParam', 'selectedRangeParam', 'startDateParam', 'endDateParam', 'paymentTypes', 'paymentTypeId'));
    }

    public function vatSalesReport(Request $request)
    {
        $company = $request->attributes->get('company');

        $branches = $company->activeBranches;

        $branchId = (int) $request->query('branch_id', $branches->first()->id); // CL-080

        $dateParam = $request->input('date_range', null);

        $startDate = Carbon::now()->format('Y-m-d 00:00:00');
        $endDate = Carbon::now()->format('Y-m-d 23:59:59');
        if ($dateParam) {
            list($startDate, $endDate) = explode(" - ", $dateParam);

            $startDate = Carbon::parse($startDate)->format('Y-m-d 00:00:00');
            $endDate = Carbon::parse($endDate)->format('Y-m-d 23:59:59');
        }

        if ($request->isMethod('post')) {
            $branch = Branch::find($branchId);
            return Excel::download(new VatSalesReportExport($branchId, $startDate, $endDate), "$branch->name - Vat Sales Report.xlsx");
        }

        $transactions = Transaction::where('branch_id', $branchId)
            ->where('is_complete', true)
            ->whereRaw('NOT (is_account_receivable = 1 AND is_account_receivable_redeem = 0)') // CL-062: unpaid charge is not a sale until paid
            ->where('is_void', false)
            ->whereRaw('COALESCE(completed_at, treg) BETWEEN ? AND ?', [$startDate, $endDate]) // CL-065: day the sale was paid
            ->get();

        $selectedRangeParam = $request->input('selectedRange', 'Today');
        $startDateParam = $request->input('startDate', null);
        $endDateParam = $request->input('endDate', null);

        return view('company.reports.vatSalesReport', compact('company', 'branches', 'transactions', 'branchId', 'dateParam', 'selectedRangeParam', 'startDateParam', 'endDateParam'));
    }

    public function xReadingReport(Request $request)
    {
        $company = $request->attributes->get('company');

        $branches = $company->activeBranches;

        $branchId = (int) $request->query('branch_id', $branches->first()->id); // CL-080

        $dateParam = $request->input('date_range', null);

        $startDate = Carbon::now()->format('Y-m-d 00:00:00');
        $endDate = Carbon::now()->format('Y-m-d 23:59:59');
        if ($dateParam) {
            list($startDate, $endDate) = explode(" - ", $dateParam);

            $startDate = Carbon::parse($startDate)->format('Y-m-d 00:00:00');
            $endDate = Carbon::parse($endDate)->format('Y-m-d 23:59:59');
        }

        if ($request->isMethod('post')) {
            $branch = Branch::find($branchId);
            return Excel::download(new XReadingReportExport($branchId, $startDate, $endDate), "$branch->name - X Reading Report.xlsx");
        }

        $cutoffs = CutOff::where('branch_id', $branchId)
            ->whereBetween('treg', [$startDate, $endDate])
            ->get();

        $paymentTypes = PaymentType::where('company_id', $company->id)
            ->orWhere('company_id', null)
            ->orderBy('id')
            ->get();

        $discountTypes = DiscountType::where('company_id', $company->id)
            ->orWhere('company_id', null)
            ->orderBy('id')
            ->get();

        $selectedRangeParam = $request->input('selectedRange', 'Today');
        $startDateParam = $request->input('startDate', null);
        $endDateParam = $request->input('endDate', null);

        return view('company.reports.xReadingReport', compact('company', 'branches', 'cutoffs', 'branchId', 'dateParam', 'paymentTypes', 'discountTypes', 'selectedRangeParam', 'startDateParam', 'endDateParam'));
    }

    // [CL-065] Z stock check results (real-time stock): each Z after the switch vs what its sales moved
    public function zStockCheckReport(Request $request)
    {
        abort_if(!\App\Support\ChargeBalance::isAdmin(auth()->user()), 403, 'Only company admins can see the Z stock check.');
        $company = $request->attributes->get('company');
        $branches = $company->activeBranches;
        $branchId = (int) $request->query('branch_id', $branches->first()->id);
        abort_if(!$branches->pluck('id')->contains($branchId), 404);
        $dateText = $request->query('date_range', Carbon::now()->subDays(6)->format('m/d/Y') . ' - ' . Carbon::now()->format('m/d/Y'));
        try {
            [$s, $e] = array_map('trim', explode(' - ', $dateText));
            $startDate = Carbon::parse($s)->format('Y-m-d 00:00:00'); $endDate = Carbon::parse($e)->format('Y-m-d 23:59:59');
        } catch (\Throwable $t) {
            $startDate = Carbon::now()->subDays(6)->format('Y-m-d 00:00:00'); $endDate = Carbon::now()->format('Y-m-d 23:59:59');
        }
        $switch = \App\Services\SaleStock::switchFor($branchId);
        $rows = collect();
        if ($switch) {
            $zs = DB::connection('transactional_db')->table('end_of_days')->where('branch_id', $branchId)
                ->where('generated_date', '>=', $switch)->whereBetween('generated_date', [$startDate, $endDate])
                ->orderByDesc('generated_date')->get(['id', 'pos_machine_id', 'end_of_day_id', 'reading_number', 'generated_date']);
            $checks = DB::table('z_stock_checks')->whereIn('end_of_day_row_id', $zs->pluck('id'))->get()->keyBy('end_of_day_row_id');
            $machines = DB::table('pos_machines')->whereIn('id', $zs->pluck('pos_machine_id'))->pluck('name', 'id');
            $rows = $zs->map(function ($z) use ($checks, $machines) {
                $c = $checks[$z->id] ?? null;
                return (object) [
                    'z_date' => $z->generated_date, 'machine' => $machines[$z->pos_machine_id] ?? ('#' . $z->pos_machine_id),
                    'reading_number' => $z->reading_number, 'matched' => $c ? (bool) $c->matched : null,
                    'items_checked' => $c->items_checked ?? '', 'diffs' => $c && $c->differences ? json_decode($c->differences, true) : [],
                    'checked_at' => $c->updated_at ?? '',
                ];
            });
        }
        return view('company.reports.zStockCheck', compact('company', 'branches', 'branchId', 'dateText', 'switch', 'rows'));
    }

    // CL-076: every charge slip of a branch by Charge No. - unpaid, converted to SI, or voided (when, approved by, reason).
    // Same lines the ERP gets from /api/erp/v1/charges; ?csv=1 downloads it.
    public function chargeLogReport(Request $request)
    {
        $company = $request->attributes->get('company');
        $branches = $company->activeBranches;
        $branchId = (int) $request->query('branch_id', $branches->first()->id);
        abort_if(!$branches->pluck('id')->contains($branchId), 404);
        $dateText = $request->query('date_range', Carbon::now()->subDays(29)->format('m/d/Y') . ' - ' . Carbon::now()->format('m/d/Y'));
        try {
            [$s, $e] = array_map('trim', explode(' - ', $dateText));
            $startDate = Carbon::parse($s)->format('Y-m-d 00:00:00'); $endDate = Carbon::parse($e)->format('Y-m-d 23:59:59');
        } catch (\Throwable $t) {
            $startDate = Carbon::now()->subDays(29)->format('Y-m-d 00:00:00'); $endDate = Carbon::now()->format('Y-m-d 23:59:59');
        }
        $status = $request->query('status', '');
        $rows = DB::connection('transactional_db')->table('transactions')->where('branch_id', $branchId)
            ->where('is_account_receivable', 1)->whereBetween('treg', [$startDate, $endDate])
            ->orderByRaw('charge_number IS NULL')->orderByDesc('charge_number')->orderByDesc('treg')->get();
        $lines = collect(\App\Support\ChargeLog::lines($rows));
        if ($status !== '') $lines = $lines->where('status', $status)->values();
        $missing = \App\Support\ChargeLog::missingNumbers($branchId);

        if ($request->boolean('csv')) {
            $out = fopen('php://temp', 'w+');
            fputcsv($out, ['Charge No.', 'Control No.', 'Charged', 'Customer', 'Amount', 'Cashier', 'Status', 'SI No.', 'Converted', 'Paid by', 'Voided', 'Void requested by', 'Void approved by', 'Void reason', 'Machine']);
            foreach ($lines as $l) {
                fputcsv($out, [$l['charge_no_text'] ?? '-', $l['control_number'], $l['charged_at'], $l['charge_account']['name'], $l['amount'], $l['cashier_name'], $l['status'],
                    $l['sales_invoice']['receipt_number'] ?? '', $l['sales_invoice']['converted_at'] ?? '',
                    collect($l['sales_invoice']['payments'] ?? [])->map(fn ($p) => $p['name'] . ' ' . $p['amount'])->implode('; '),
                    $l['void']['voided_at'] ?? '', $l['void']['requested_by'] ?? '', $l['void']['approved_by'] ?? '', $l['void']['reason'] ?? '', $l['machine']['name']]);
            }
            rewind($out); $csv = stream_get_contents($out); fclose($out);
            return response($csv, 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="charge-log-branch' . $branchId . '.csv"']);
        }
        return view('company.reports.chargeLog', compact('company', 'branches', 'branchId', 'dateText', 'status', 'lines', 'missing'));
    }

    // CL-078: every sales invoice of a branch - valid or voided (when, requested by, approved by, reason), from a charge or not,
    // and any SI numbers missing in each machine's series. Same lines the ERP gets from /api/erp/v1/sales-invoices; ?csv=1 downloads.
    public function siLogReport(Request $request)
    {
        $company = $request->attributes->get('company');
        $branches = $company->activeBranches;
        $branchId = (int) $request->query('branch_id', $branches->first()->id);
        abort_if(!$branches->pluck('id')->contains($branchId), 404);
        $dateText = $request->query('date_range', Carbon::now()->subDays(6)->format('m/d/Y') . ' - ' . Carbon::now()->format('m/d/Y'));
        try {
            [$s, $e] = array_map('trim', explode(' - ', $dateText));
            $startDate = Carbon::parse($s)->format('Y-m-d 00:00:00'); $endDate = Carbon::parse($e)->format('Y-m-d 23:59:59');
        } catch (\Throwable $t) {
            $startDate = Carbon::now()->subDays(6)->format('Y-m-d 00:00:00'); $endDate = Carbon::now()->format('Y-m-d 23:59:59');
        }
        $status = $request->query('status', '');
        $q = DB::connection('transactional_db')->table('transactions')->where('branch_id', $branchId)
            ->whereNotNull('receipt_number')->where('receipt_number', '!=', '')->whereBetween('completed_at', [$startDate, $endDate]);
        if ($status === 'voided') $q->where('is_void', 1);
        if ($status === 'valid') $q->where('is_void', 0);
        if ($status === 'from_charge') $q->where('is_account_receivable', 1);
        $rows = $q->orderByDesc('completed_at')->orderByDesc('id')->limit(5000)->get();
        $lines = collect(\App\Support\SalesInvoiceLog::lines($rows));
        $missing = \App\Support\SalesInvoiceLog::missingNumbers($branchId);
        $machineNames = DB::table('pos_machines')->where('branch_id', $branchId)->pluck('name', 'id');

        if ($request->boolean('csv')) {
            $out = fopen('php://temp', 'w+');
            fputcsv($out, ['SI No.', 'Date', 'Machine', 'Cashier', 'Customer', 'Charge No.', 'Charge customer', 'Gross', 'Discount', 'Amount (VAT incl.)', 'VAT', 'Returned', 'Paid by', 'Change', 'Status', 'Voided', 'Void requested by', 'Void approved by', 'Void reason']);
            foreach ($lines as $l) {
                fputcsv($out, [$l['si_number'], $l['invoiced_at'], $l['machine']['name'], $l['cashier_name'], $l['customer_name'],
                    $l['from_charge']['charge_no_text'] ?? '', $l['from_charge']['charge_account']['name'] ?? '',
                    $l['gross_sales'], $l['discount'], $l['net_sales'], $l['vat_amount'], $l['returned_amount'],
                    collect($l['payments'])->map(fn ($p) => $p['name'] . ' ' . $p['amount'])->implode('; '), $l['change'], $l['status'],
                    $l['void']['voided_at'] ?? '', $l['void']['requested_by'] ?? '', $l['void']['approved_by'] ?? '', $l['void']['reason'] ?? '']);
            }
            rewind($out); $csv = stream_get_contents($out); fclose($out);
            return response($csv, 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="si-log-branch' . $branchId . '.csv"']);
        }
        return view('company.reports.siLog', compact('company', 'branches', 'branchId', 'dateText', 'status', 'lines', 'missing', 'machineNames'));
    }

    // CL-085: Revenue report (management, not BIR) - per day / month / year, per branch and all branches:
    // sales (VAT incl.), VAT, sales without VAT, cost, gross profit (sales without VAT - cost), GP % on cost, and money kept per payment type.
    // A sale counts when paid (unpaid charges left out, a paid charge counts on its payment date); voided sales left out;
    // cost = each sold line's cost x qty at the time of sale (returned lines take their cost back; bundle parts not counted twice).
    // Company admins only (profit figures).
    public function revenueReport(Request $request)
    {
        abort_if(!\App\Support\ChargeBalance::isAdmin(auth()->user()), 403, 'Only company admins can see the revenue report.');
        $company = $request->attributes->get('company');
        $branches = $company->activeBranches;
        $branchId = $request->filled('branch_id') ? (int) $request->query('branch_id') : 0; // 0 = all branches
        abort_if($branchId && !$branches->pluck('id')->contains($branchId), 404);
        $group = in_array($request->query('group'), ['day', 'month', 'year'], true) ? $request->query('group') : 'day';
        $dateText = $request->query('date_range', Carbon::now()->startOfMonth()->format('m/d/Y') . ' - ' . Carbon::now()->format('m/d/Y'));
        try {
            [$s, $e] = array_map('trim', explode(' - ', $dateText));
            $startDate = Carbon::parse($s)->format('Y-m-d 00:00:00'); $endDate = Carbon::parse($e)->format('Y-m-d 23:59:59');
        } catch (\Throwable $t) {
            $startDate = Carbon::now()->startOfMonth()->format('Y-m-d 00:00:00'); $endDate = Carbon::now()->format('Y-m-d 23:59:59');
        }
        $fmt = ['day' => '%Y-%m-%d', 'month' => '%Y-%m', 'year' => '%Y'][$group];
        $ids = $branchId ? [$branchId] : $branches->pluck('id')->all();
        $db = DB::connection('transactional_db');
        $sales = fn () => $db->table('transactions as t')->whereIn('t.branch_id', $ids)->where('t.is_complete', 1)->where('t.is_void', 0)
            ->whereRaw('NOT (t.is_account_receivable = 1 AND t.is_account_receivable_redeem = 0)')
            ->whereBetween('t.completed_at', [$startDate, $endDate]);
        $per = DB::raw("DATE_FORMAT(t.completed_at, '$fmt') as period");
        $rows = $sales()->groupBy('period', 't.branch_id')->select($per, 't.branch_id', DB::raw('COUNT(*) n'), DB::raw('SUM(t.net_sales) sales'),
            DB::raw('SUM(t.vat_amount) vat'), DB::raw('SUM(t.change) chg'))->get()->keyBy(fn ($r) => $r->period . '|' . $r->branch_id);
        $cost = $sales()->join('orders as o', function ($j) {
                $j->on('o.branch_id', '=', 't.branch_id')->on('o.pos_machine_id', '=', 't.pos_machine_id')->on('o.transaction_id', '=', 't.transaction_id');
            })->where('o.is_void', 0)->where('o.is_back_out', 0)->where('o.bundle_order_id', 0)
            ->groupBy('period', 't.branch_id')->select($per, 't.branch_id', DB::raw('SUM(o.cost * o.qty) cost'))->get()
            ->keyBy(fn ($r) => $r->period . '|' . $r->branch_id);
        $payLines = $db->table('payments')->where('is_void', 0)->where('is_account_receivable', 0)->whereIn('branch_id', $ids)
            ->groupBy('branch_id', 'pos_machine_id', 'transaction_id', 'payment_id', 'payment_type_name')   // a line saved twice counts once
            ->select('branch_id', 'pos_machine_id', 'transaction_id', 'payment_type_name', DB::raw('MAX(amount) amount'));
        $pays = $sales()->joinSub($payLines, 'p', function ($j) {
                $j->on('p.branch_id', '=', 't.branch_id')->on('p.pos_machine_id', '=', 't.pos_machine_id')->on('p.transaction_id', '=', 't.transaction_id');
            })->groupBy('period', 't.branch_id', 'p.payment_type_name')->select($per, 't.branch_id', 'p.payment_type_name', DB::raw('SUM(p.amount) amount'))->get();
        $types = $pays->pluck('payment_type_name')->unique()->sortBy(fn ($n) => $n === 'Cash' ? '0' : $n)->values()->all();
        $names = $branches->pluck('name', 'id');
        $line = function ($label, $branch, $n, $sales, $vat, $cost, $pay) use ($types) {
            // CL-085b (Hernando): item costs are recorded INCLUDING the supplier's VAT, which is credited -> compare like with like
            $ex = $sales - $vat; $costEx = $cost / 1.12; $gp = $ex - $costEx;
            return ['period' => $label, 'branch' => $branch, 'count' => $n, 'sales' => $sales, 'vat' => $vat, 'sales_ex_vat' => $ex, 'cost' => $cost,
                'cost_ex_vat' => $costEx, 'gross_profit' => $gp, 'gp_pct_cost' => $costEx > 0 ? round($gp / $costEx * 100, 2) : null,
                'payments' => array_map(fn ($t) => $pay[$t] ?? 0.0, array_combine($types, $types))];
        };
        $out = []; $grand = ['n' => 0, 'sales' => 0, 'vat' => 0, 'cost' => 0, 'pay' => []];
        foreach ($rows->groupBy('period')->sortKeys() as $period => $list) {
            $tot = ['n' => 0, 'sales' => 0, 'vat' => 0, 'cost' => 0, 'pay' => []];
            foreach ($list->sortBy(fn ($r) => $names[$r->branch_id] ?? '') as $r) {
                $k = $period . '|' . $r->branch_id;
                $pay = [];
                foreach ($pays->where('period', $period)->where('branch_id', $r->branch_id) as $p) $pay[$p->payment_type_name] = (float) $p->amount;
                if (isset($pay['Cash'])) $pay['Cash'] -= (float) $r->chg;   // cash kept = handed over - change
                $c = (float) ($cost[$k]->cost ?? 0);
                if (!$branchId) $out[] = $line($period, $names[$r->branch_id] ?? ('#' . $r->branch_id), (int) $r->n, (float) $r->sales, (float) $r->vat, $c, $pay) + ['kind' => 'branch'];
                $tot['n'] += $r->n; $tot['sales'] += $r->sales; $tot['vat'] += $r->vat; $tot['cost'] += $c;
                foreach ($pay as $t => $v) $tot['pay'][$t] = ($tot['pay'][$t] ?? 0) + $v;
            }
            $out[] = $line($period, $branchId ? ($names[$branchId] ?? '') : 'All branches', $tot['n'], $tot['sales'], $tot['vat'], $tot['cost'], $tot['pay']) + ['kind' => 'period'];
            foreach (['n', 'sales', 'vat', 'cost'] as $f) $grand[$f] += $tot[$f];
            foreach ($tot['pay'] as $t => $v) $grand['pay'][$t] = ($grand['pay'][$t] ?? 0) + $v;
        }
        $total = $line('Total', $branchId ? ($names[$branchId] ?? '') : 'All branches', $grand['n'], $grand['sales'], $grand['vat'], $grand['cost'], $grand['pay']);

        if ($request->boolean('csv')) {
            $f = fopen('php://temp', 'w+');
            fputcsv($f, array_merge(['Period', 'Branch', 'No. of sales', 'Sales (VAT incl.)', 'VAT', 'Sales without VAT', 'Cost (VAT incl.)', 'Cost without VAT', 'Gross profit', 'GP % on cost'], array_map(fn ($t) => $t . ' (kept)', $types)));
            foreach (array_merge($out, [$total]) as $l) {
                fputcsv($f, array_merge([$l['period'], $l['branch'], $l['count']], array_map(fn ($v) => round($v, 2), [$l['sales'], $l['vat'], $l['sales_ex_vat'], $l['cost'], $l['cost_ex_vat'], $l['gross_profit']]),
                    [$l['gp_pct_cost'] ?? ''], array_map(fn ($v) => round($v, 2), array_values($l['payments']))));
            }
            rewind($f); $csv = stream_get_contents($f); fclose($f);
            return response($csv, 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="revenue-' . $group . '-' . substr($startDate, 0, 10) . '-to-' . substr($endDate, 0, 10) . '.csv"']);
        }
        return view('company.reports.revenue', compact('company', 'branches', 'branchId', 'group', 'dateText', 'types', 'out', 'total'));
    }

    // CL-091: receivings approved in the ERP and booked into POS stock; same data the ERP reads back from /receivings
    public function erpReceivingsReport(Request $request)
    {
        $company = $request->attributes->get('company');
        $branches = $company->activeBranches;
        $branchId = (int) $request->query('branch_id', $branches->first()->id);
        abort_if(!$branches->pluck('id')->contains($branchId), 404);
        $dateText = $request->query('date_range', Carbon::now()->subDays(29)->format('m/d/Y') . ' - ' . Carbon::now()->format('m/d/Y'));
        try {
            [$s, $e] = array_map('trim', explode(' - ', $dateText));
            $startDate = Carbon::parse($s)->format('Y-m-d 00:00:00'); $endDate = Carbon::parse($e)->format('Y-m-d 23:59:59');
        } catch (\Throwable $t) {
            $startDate = Carbon::now()->subDays(29)->format('Y-m-d 00:00:00'); $endDate = Carbon::now()->format('Y-m-d 23:59:59');
        }
        $receivings = DB::table('erp_receivings')->where('company_id', $company->id)->where('branch_id', $branchId)
            ->whereBetween('created_at', [$startDate, $endDate])->orderByDesc('id')->get();
        $lines = DB::table('erp_receiving_items as i')->join('products as p', 'p.id', '=', 'i.product_id')
            ->leftJoin('unit_of_measurements as u', 'u.id', '=', 'i.uom_id')
            ->whereIn('i.erp_receiving_id', $receivings->pluck('id'))->orderBy('i.line')
            ->get(['i.*', 'p.code', 'p.name', 'u.name as uom'])->groupBy('erp_receiving_id');
        if ($request->boolean('csv')) {
            $f = fopen('php://temp', 'w+');
            fputcsv($f, ['RR No.', 'ERP reference', 'Booked', 'Supplier', 'Supplier invoice', 'Approved by', 'Line', 'Code', 'Item', 'Qty', 'Unit', 'Unit cost', 'Result', 'Old branch cost', 'New branch cost', 'Prices raised']);
            foreach ($receivings as $r) foreach ($lines[$r->id] ?? [] as $l) {
                fputcsv($f, [$r->rr_number, $r->erp_reference, $r->created_at, $r->supplier_name, $r->supplier_invoice, $r->approved_by, $l->line, $l->code, $l->name, $l->qty, $l->uom, $l->unit_cost, $l->result, $l->old_branch_cost, $l->new_branch_cost, $l->prices_raised ? 'yes' : 'no']);
            }
            rewind($f); $csv = stream_get_contents($f); fclose($f);
            return response($csv, 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="erp-receivings-branch' . $branchId . '.csv"']);
        }
        return view('company.reports.erpReceivings', compact('company', 'branches', 'branchId', 'dateText', 'receivings', 'lines'));
    }

    public function zReadingReport(Request $request)
    {
        $company = $request->attributes->get('company');

        $branches = $company->activeBranches;

        $branchId = (int) $request->query('branch_id', $branches->first()->id); // CL-080

        $dateParam = $request->input('date_range', null);

        $startDate = Carbon::now()->format('Y-m-d 00:00:00');
        $endDate = Carbon::now()->format('Y-m-d 23:59:59');
        if ($dateParam) {
            list($startDate, $endDate) = explode(" - ", $dateParam);

            $startDate = Carbon::parse($startDate)->format('Y-m-d 00:00:00');
            $endDate = Carbon::parse($endDate)->format('Y-m-d 23:59:59');
        }

        if ($request->isMethod('post')) {
            $branch = Branch::find($branchId);
            return Excel::download(new ZReadingReportExport($branchId, $startDate, $endDate), "$branch->name - Z Reading Report.xlsx");
        }

        $paymentTypes = PaymentType::where('company_id', $company->id)
            ->orWhere('company_id', null)
            ->orderBy('id')
            ->get();

        $discountTypes = DiscountType::where('company_id', $company->id)
            ->orWhere('company_id', null)
            ->orderBy('id')
            ->get();

        $endOfDays = EndOfDay::where('branch_id', $branchId)
            ->whereRaw('COALESCE(generated_date, treg) BETWEEN ? AND ?', [$startDate, $endDate]) // CL-038: business date
            ->orderBy('reading_number')
            ->get();

        $selectedRangeParam = $request->input('selectedRange', 'Today');
        $startDateParam = $request->input('startDate', null);
        $endDateParam = $request->input('endDate', null);

        return view('company/reports/zReadingReport', compact('company', 'branches', 'branchId', 'dateParam', 'paymentTypes', 'discountTypes', 'endOfDays', 'selectedRangeParam', 'startDateParam', 'endDateParam'));
    }

    public function discountsReport(Request $request)
    {
        $company = $request->attributes->get('company');
        $branches = $company->activeBranches;

        $branchId = (int) $request->input('branch_id', $branches->first()->id); // CL-080

        $dateParam = $request->input('date_range', null);

        $startDate = Carbon::now()->format('Y-m-d 00:00:00');
        $endDate = Carbon::now()->format('Y-m-d 23:59:59');
        if ($dateParam) {
            list($startDate, $endDate) = explode(" - ", $dateParam);

            $startDate = Carbon::parse($startDate)->format('Y-m-d 00:00:00');
            $endDate = Carbon::parse($endDate)->format('Y-m-d 23:59:59');
        }

        $discountTypes = DiscountType::where('company_id', $company->id)
            ->orWhere('company_id', null)
            ->orderBy('id')
            ->get();

        $filterDiscountTypes = $request->input('discount_types', $discountTypes->isNotEmpty() ? [$discountTypes->first()->id] : []); // CL-034: no crash when no discount types exist yet

        if ($request->isMethod('post') && !$request->input('search')) {
            $branch = Branch::find($branchId);
            return Excel::download(new DiscountsReportExport($branchId, $startDate, $endDate, $filterDiscountTypes), "$branch->name - Discounts Report.xlsx");
        }

        $discounts = Discount::select([
                'transactions.completed_at as date',
                'transactions.receipt_number',
                'transactions.gross_sales',
                'transactions.net_sales',
                'discounts.discount_name',
                'discounts.discount_amount',
                'discounts.discount_id',
                'discounts.pos_machine_id',
                'discounts.branch_id',
                'transactions.cashier_name',
                'pos_machines.machine_number',
                'transactions.id as transaction_id'
            ])
            ->join('transactions', function($join) {
                $join->on('transactions.transaction_id', '=', 'discounts.transaction_id');
                $join->on('transactions.branch_id', '=', 'discounts.branch_id');
                $join->on('transactions.pos_machine_id', '=', 'discounts.pos_machine_id');
            })
            ->join('isync.pos_machines', 'transactions.pos_machine_id', '=', 'pos_machines.id')
            ->whereRaw('COALESCE(transactions.completed_at, transactions.treg) BETWEEN ? AND ?', [$startDate, $endDate]) // CL-065: day the sale was paid
            ->where('discounts.is_void', false)
            ->where('transactions.is_void', false)
            ->where('transactions.is_complete', true)
            ->whereRaw('NOT (transactions.is_account_receivable = 1 AND transactions.is_account_receivable_redeem = 0)') // CL-062: unpaid charge is not a sale until paid
            ->whereIn('discounts.discount_type_id', $filterDiscountTypes)
            ->where('discounts.branch_id', $branchId)
            ->get();

        $startDateParam = $startDate;
        $endDateParam = $endDate;

        $selectedRangeParam = $this->determineSelectedRange($startDateParam, $endDateParam);

        return view('company.reports.discountsReport', compact('company', 'branches', 'branchId', 'dateParam', 'discountTypes', 'discounts', 'filterDiscountTypes', 'selectedRangeParam', 'startDateParam', 'endDateParam'));
    }

    public function itemSales(Request $request)
    {
        $transactionalDbName = config('database.connections.transactional_db.database');

        $company = $request->attributes->get('company');
        $branches = $company->activeBranches;

        $branchId = (int) $request->input('branch_id', $branches->first()->id); // CL-080

        $dateParam = $request->input('date_range', null);

        $startDate = Carbon::now()->format('Y-m-d 00:00:00');
        $endDate = Carbon::now()->format('Y-m-d 23:59:59');
        if ($dateParam) {
            list($startDate, $endDate) = explode(" - ", $dateParam);

            $startDate = Carbon::parse($startDate)->format('Y-m-d 00:00:00');
            $endDate = Carbon::parse($endDate)->format('Y-m-d 23:59:59');
        }

        if ($request->isMethod('post') && !$request->input('search')) {
            $branch = Branch::find($branchId);
            return Excel::download(new ItemSalesReportExport($branchId, $startDate, $endDate), "$branch->name - Item Sales Report - $startDate - $endDate.xlsx");
        }

        $itemSales = \App\Support\ItemSales::rows((int) $branchId, $startDate, $endDate); // CL-056: shared, corrected query

        // Convert the array of objects into a collection
        $itemSales = collect($itemSales);

        $selectedRangeParam = $request->input('selectedRange', 'Today');
        $startDateParam = $request->input('startDate', null);
        $endDateParam = $request->input('endDate', null);

        return view('company.reports.itemSales', compact('company', 'branches', 'branchId', 'dateParam', 'itemSales', 'selectedRangeParam', 'startDateParam', 'endDateParam'));
    }

    public function stockCard(Request $request)
    {
        $transactionalDbName = config('database.connections.transactional_db.database');

        $company = $request->attributes->get('company');
        $branches = $company->activeBranches;

        $branchId = (int) $request->input('branch_id', $branches->first()->id); // CL-080
        $productId = $request->filled('product_id') ? (int) $request->query('product_id') : null; // CL-080

        $dateParam = $request->input('date_range', null);

        //startDate = 29 days ago
        $startDate = Carbon::now()->format('Y-m-d 00:00:00');
        $endDate = Carbon::now()->format('Y-m-d 23:59:59');
        if ($dateParam) {
            list($startDate, $endDate) = explode(" - ", $dateParam);

            $startDate = Carbon::parse($startDate)->format('Y-m-d 00:00:00');
            $endDate = Carbon::parse($endDate)->format('Y-m-d 23:59:59');
        }

        $product = [];
        $pivotData = [];
        $transactions = [];
        $physicalCounts = [];
        $incomingStocks = [];
        $stockTransferIn = [];
        $stockTransferOut = [];
        $disposals = [];
        if ($branchId && $productId) {
            $product = Product::findOrFail($productId);

            $pivotData = $product->branches->where('id', $branchId)->first()?->pivot;

            $transactionQuery = "
                SELECT
                    transactions.treg as `transaction_date`,
                    transactions.receipt_number,
                    orders.qty,
                    unit_of_measurements.name as `unit`,
                    orders.gross,
                    orders.cost,
                    orders.gross - (orders.cost * orders.qty) as `profit`
                FROM $transactionalDbName.transactions
                INNER JOIN $transactionalDbName.orders ON transactions.transaction_id = orders.transaction_id
                    AND transactions.branch_id = orders.branch_id
                    AND transactions.pos_machine_id = orders.pos_machine_id
                    AND orders.is_void = FALSE
                    AND orders.is_completed = TRUE
                    AND orders.is_back_out = FALSE
                INNER JOIN isync.products ON orders.product_id = products.id
                INNER JOIN isync.unit_of_measurements on orders.unit_id = unit_of_measurements.id
                WHERE transactions.is_complete = TRUE
                    AND transactions.branch_id = $branchId
                    AND transactions.is_void = FALSE
                    AND transactions.is_back_out = FALSE
                    AND orders.product_id = $productId
                    AND transactions.treg BETWEEN '$startDate' AND '$endDate'
                ";

            $transactions = DB::select($transactionQuery);

            $physicalCountQuery = "
                    SELECT
                        product_physical_counts.created_at AS `physical_count_date`,
                        product_physical_count_items.quantity,
                        product_count_logs.old_quantity,
                        product_count_logs.new_quantity,
                        CONCAT(createdBy.first_name, ' ', createdBy.last_name) AS `created_by`,
                        CONCAT(actionBy.first_name, ' ', actionBy.last_name) AS `action_by`,
                        unit_of_measurements.`name` AS `uom`,
                        pcount_number
                    FROM product_physical_counts
                    INNER JOIN product_physical_count_items ON product_physical_counts.id = product_physical_count_items.product_physical_count_id
                    INNER JOIN users createdBy ON product_physical_counts.created_by = createdBy.id
                    INNER JOIN unit_of_measurements ON product_physical_count_items.uom_id = unit_of_measurements.id
                    LEFT JOIN users actionBy ON product_physical_counts.action_by = actionBy.id
                    LEFT JOIN product_count_logs ON product_physical_count_items.product_id = product_count_logs.product_id
                        AND product_count_logs.branch_id = product_physical_counts.branch_id
                        AND product_count_logs.object_id = product_physical_counts.id
                        AND product_count_logs.object_type = 'product_physical_counts'
                    WHERE product_physical_count_items.product_id = $productId
                        AND product_physical_counts.branch_id = $branchId
                        AND product_physical_counts.created_at BETWEEN '$startDate' AND '$endDate'
                        AND product_physical_counts.status = 'approved'
                ";

            $physicalCounts = DB::select($physicalCountQuery);

            $incomingStocksQuery = "
                SELECT purchase_deliveries.created_at AS `delivery_date`,
                    purchase_orders.po_number,
                    purchase_deliveries.pd_number,
                    suppliers.`name` AS `supplier`,
                    purchase_deliveries.sales_invoice_number,
                    purchase_delivery_items.qty,
                    purchase_delivery_items.unit_price,
                    CONCAT(createdBy.first_name, ' ', createdBy.last_name) AS `created_by`,
                    CONCAT(actionBy.first_name, ' ', actionBy.last_name) AS `action_by`
                FROM purchase_deliveries
                INNER JOIN purchase_delivery_items ON purchase_deliveries.id = purchase_delivery_items.purchase_delivery_id
                INNER JOIN purchase_orders ON purchase_deliveries.purchase_order_id = purchase_orders.id
                INNER JOIN suppliers ON purchase_orders.supplier_id = suppliers.id
                INNER JOIN users createdBy ON purchase_deliveries.created_by = createdBy.id
                LEFT JOIN users actionBy ON purchase_deliveries.action_by = actionBy.id
                WHERE purchase_deliveries.status = 'approved'
                    AND purchase_delivery_items.product_id = $productId
                    AND purchase_deliveries.branch_id = $branchId
                    AND purchase_deliveries.created_at BETWEEN '$startDate' AND '$endDate'
            ";

            $incomingStocks = DB::select($incomingStocksQuery);

            $stockTransferInQuery = "
                SELECT stock_transfer_deliveries.created_at AS `delivery_date`,
                    stock_transfer_orders.sto_number,
                    stock_transfer_deliveries.std_number,
                    source_branch.name AS `source_branch`,
                    destination_branch.name AS `destination_branch`,
                    stock_transfer_delivery_items.qty,
                    unit_of_measurements.`name` AS `uom`,
                    products.cost,
                    CONCAT(requestedBy.first_name, ' ', requestedBy.last_name) AS `requested_by`,
                    CONCAT(approvedBy.first_name, ' ', approvedBy.last_name) AS `approved_by`,
                    CONCAT(receivedBy.first_name, ' ', receivedBy.last_name) AS `received_by`
                FROM stock_transfer_deliveries
                INNER JOIN stock_transfer_delivery_items ON stock_transfer_delivery_items.stock_transfer_delivery_id = stock_transfer_deliveries.id
                INNER JOIN stock_transfer_orders ON stock_transfer_deliveries.stock_transfer_order_id = stock_transfer_orders.id
                INNER JOIN stock_transfer_requests ON stock_transfer_orders.stock_transfer_request_id = stock_transfer_requests.id
                INNER JOIN branches AS source_branch ON stock_transfer_requests.source_branch_id = source_branch.id
                INNER JOIN branches AS destination_branch ON stock_transfer_requests.destination_branch_id = destination_branch.id
                INNER JOIN unit_of_measurements ON stock_transfer_delivery_items.uom_id = unit_of_measurements.id
                INNER JOIN products ON stock_transfer_delivery_items.product_id = products.id
                INNER JOIN users AS requestedBy ON stock_transfer_requests.created_by = requestedBy.id
                INNER JOIN users AS approvedBy ON stock_transfer_requests.action_by = approvedBy.id
                INNER JOIN users AS receivedBy ON stock_transfer_deliveries.created_by = receivedBy.id 
                WHERE stock_transfer_deliveries.status = 'approved'
                    AND stock_transfer_delivery_items.product_id = $productId
                    AND stock_transfer_requests.destination_branch_id = $branchId
                    AND stock_transfer_requests.created_at BETWEEN '$startDate' AND '$endDate'
            ";

            $stockTransferIn = DB::select($stockTransferInQuery);

            $stockTransferOutQuery = "
                SELECT stock_transfer_deliveries.created_at AS `delivery_date`,
                    stock_transfer_orders.sto_number,
                    stock_transfer_deliveries.std_number,
                    source_branch.name AS `source_branch`,
                    destination_branch.name AS `destination_branch`,
                    stock_transfer_delivery_items.qty,
                    unit_of_measurements.`name` AS `uom`,
                    products.cost,
                    CONCAT(requestedBy.first_name, ' ', requestedBy.last_name) AS `requested_by`,
                    CONCAT(approvedBy.first_name, ' ', approvedBy.last_name) AS `approved_by`,
                    CONCAT(receivedBy.first_name, ' ', receivedBy.last_name) AS `received_by`
                FROM stock_transfer_deliveries
                INNER JOIN stock_transfer_delivery_items ON stock_transfer_delivery_items.stock_transfer_delivery_id = stock_transfer_deliveries.id
                INNER JOIN stock_transfer_orders ON stock_transfer_deliveries.stock_transfer_order_id = stock_transfer_orders.id
                INNER JOIN stock_transfer_requests ON stock_transfer_orders.stock_transfer_request_id = stock_transfer_requests.id
                INNER JOIN branches AS source_branch ON stock_transfer_requests.source_branch_id = source_branch.id
                INNER JOIN branches AS destination_branch ON stock_transfer_requests.destination_branch_id = destination_branch.id
                INNER JOIN unit_of_measurements ON stock_transfer_delivery_items.uom_id = unit_of_measurements.id
                INNER JOIN products ON stock_transfer_delivery_items.product_id = products.id
                INNER JOIN users AS requestedBy ON stock_transfer_requests.created_by = requestedBy.id
                INNER JOIN users AS approvedBy ON stock_transfer_requests.action_by = approvedBy.id
                INNER JOIN users AS receivedBy ON stock_transfer_deliveries.created_by = receivedBy.id 
                WHERE stock_transfer_deliveries.status = 'approved'
                    AND stock_transfer_delivery_items.product_id = $productId
                    AND stock_transfer_requests.source_branch_id = $branchId
                    AND stock_transfer_requests.created_at BETWEEN '$startDate' AND '$endDate'
            ";

            $stockTransferOut = DB::select($stockTransferOutQuery);

            $disposalQuery = "
                SELECT product_disposals.created_at AS `date`,
                    product_disposal_items.quantity,
                    unit_of_measurements.`name` AS `uom`,
                    products.cost,
                    product_disposal_reasons.`name` AS `reason`,
                    CONCAT(createdBy.first_name, ' ', createdBy.last_name) AS `created_by`,
                    CONCAT(actionBy.first_name, ' ', actionBy.last_name) AS `action_by`,
                    product_disposals.pdis_number
                FROM product_disposals
                INNER JOIN product_disposal_items ON product_disposal_items.product_disposal_id = product_disposals.id
                INNER JOIN unit_of_measurements ON product_disposal_items.uom_id = unit_of_measurements.id
                INNER JOIN products ON product_disposal_items.product_id = products.id
                INNER JOIN product_disposal_reasons ON product_disposals.product_disposal_reason_id = product_disposal_reasons.id
                INNER JOIN users createdBy ON product_disposals.created_by = createdBy.id
                LEFT JOIN users actionBy ON product_disposals.action_by = actionBy.id
                WHERE product_disposals.status = 'approved'
                    AND product_disposal_items.product_id = $productId
                    AND product_disposals.created_at BETWEEN '$startDate' AND '$endDate'
                    AND product_disposals.branch_id = $branchId
            ";

            $disposals = DB::select($disposalQuery);
        }

        $selectedRangeParam = $request->input('selectedRange', 'Today');
        $startDateParam = $request->input('startDate', null);
        $endDateParam = $request->input('endDate', null);

        return view('company.reports.stockCard', compact(
            'company',
            'branches',
            'branchId',
            'productId',
            'product',
            'pivotData',
            'physicalCounts',
            'transactions',
            'incomingStocks',
            'stockTransferIn',
            'stockTransferOut',
            'disposals',
            'selectedRangeParam',
            'startDateParam',
            'endDateParam',
        ));
    }

    public function auditTrail(Request $request)
    {
        $company = $request->attributes->get('company');
        $branches = $company->activeBranches;

        $machineIds = [];
        $machines = [];
        foreach ($branches as $branch) {
            foreach ($branch->machines as $machine) {
                if ($machine->type == 'cashier') {
                    $machineIds[] = $machine->id;
                    $machines[$machine->id] = $machine;
                }
            }
        }

        $dateParam = $request->input('date_range', null);
        $machineId = $request->input('machine_id', $machineIds[0]);

        $startDate = Carbon::now()->format('Y-m-d 00:00:00');
        $endDate = Carbon::now()->format('Y-m-d 23:59:59');
        if ($dateParam) {
            list($startDate, $endDate) = explode(" - ", $dateParam);

            $startDate = Carbon::parse($startDate)->format('Y-m-d 00:00:00');
            $endDate = Carbon::parse($endDate)->format('Y-m-d 23:59:59');
        }

        if ($request->isMethod('post') && !$request->input('search')) {
            $machine = PosMachine::find($machineId);
            return Excel::download(new AuditTrailReportExport($machineId, $startDate, $endDate), "$machine->name - Audit Trail.xlsx");
        }

        $trails = AuditTrail::where('pos_machine_id', $machineId)
            ->whereBetween('treg', [$startDate, $endDate])
            ->get();

        $selectedRangeParam = $request->input('selectedRange', 'Today');
        $startDateParam = $request->input('startDate', null);
        $endDateParam = $request->input('endDate', null);

        return view('company.reports.auditTrail', compact(
            'company',
            'trails',
            'machines',
            'selectedRangeParam',
            'startDateParam',
            'endDateParam',
            'machineId'
        ));
    }

    public function birSalesSummaryReport(Request $request)
    {
        $company = $request->attributes->get('company');

        $branches = $company->activeBranches;

        $branchId = (int) $request->query('branch_id', $branches->first()->id); // CL-080

        $dateParam = $request->input('date_range', null);

        $startDate = Carbon::now()->format('Y-m-d 00:00:00');
        $endDate = Carbon::now()->format('Y-m-d 23:59:59');
        if ($dateParam) {
            list($startDate, $endDate) = explode(" - ", $dateParam);

            $startDate = Carbon::parse($startDate)->format('Y-m-d 00:00:00');
            $endDate = Carbon::parse($endDate)->format('Y-m-d 23:59:59');
        }

        if ($request->isMethod('post') && !$request->input('search')) {
            $branch = Branch::find($branchId);
            return Excel::download(new BirSalesSummaryReportExport($branchId, $startDate, $endDate), "$branch->name - SALES SUMMARY  REPORT - $startDate - $endDate.xlsx");
        }

        $endOfDays = EndOfDay::where('branch_id', $branchId)
            ->whereBetween('treg', [$startDate, $endDate])
            ->get();

        $selectedRangeParam = $request->input('selectedRange', 'Today');
        $startDateParam = $request->input('startDate', null);
        $endDateParam = $request->input('endDate', null);

        return view('company.reports.birSalesSummaryReport', compact(
            'endOfDays',
            'branches',
            'branchId',
            'selectedRangeParam',
            'startDateParam',
            'endDateParam',
        ));
    }

    public function birSeniorCitizenSalesReport(Request $request)
    {
        $company = $request->attributes->get('company');
        $branches = $company->activeBranches;
        $branchId = (int) $request->query('branch_id', $branches->first()->id); // CL-080
        $dateParam = $request->input('date_range', null);

        $startDate = Carbon::now()->format('Y-m-d 00:00:00');
        $endDate = Carbon::now()->format('Y-m-d 23:59:59');
        if ($dateParam) {
            list($startDate, $endDate) = explode(" - ", $dateParam);

            $startDate = Carbon::parse($startDate)->format('Y-m-d 00:00:00');
            $endDate = Carbon::parse($endDate)->format('Y-m-d 23:59:59');
        }

        if ($request->isMethod('post') && !$request->input('search')) {
            $branch = Branch::find($branchId);
            return Excel::download(new BirSeniorSalesReportExport($branchId, $startDate, $endDate), "$branch->name - Senior Citizen Sales Book Report - $startDate - $endDate.xlsx");
        }

        $discounts = Discount::whereIn('discount_type_id', \App\Support\DiscountBook::typeIds('senior', $company->id)) // CL-087: was fixed type 4
            ->where('branch_id', $branchId)
            ->where('is_void', false)
            ->whereBetween('treg', [$startDate, $endDate])
            ->get();

        $selectedRangeParam = $request->input('selectedRange', 'Today');
        $startDateParam = $request->input('startDate', null);
        $endDateParam = $request->input('endDate', null);

        return view('company.reports.birSeniorCitizenSalesReport', compact(
            'company',
            'branches',
            'branchId',
            'selectedRangeParam',
            'startDateParam',
            'endDateParam',
            'discounts'
        ));
    }

    public function birPwdSalesReport(Request $request)
    {
        $company = $request->attributes->get('company');
        $branches = $company->activeBranches;
        $branchId = (int) $request->query('branch_id', $branches->first()->id); // CL-080
        $dateParam = $request->input('date_range', null);

        $startDate = Carbon::now()->format('Y-m-d 00:00:00');
        $endDate = Carbon::now()->format('Y-m-d 23:59:59');
        if ($dateParam) {
            list($startDate, $endDate) = explode(" - ", $dateParam);

            $startDate = Carbon::parse($startDate)->format('Y-m-d 00:00:00');
            $endDate = Carbon::parse($endDate)->format('Y-m-d 23:59:59');
        }

        if ($request->isMethod('post') && !$request->input('search')) {
            $branch = Branch::find($branchId);
            return Excel::download(new BirPwdSalesReportExport($branchId, $startDate, $endDate), "$branch->name - Persons with Disability Sales Book Report - $startDate - $endDate.xlsx");
        }

        $discounts = Discount::whereIn('discount_type_id', \App\Support\DiscountBook::typeIds('pwd', $company->id)) // CL-087: was fixed type 5
            ->where('branch_id', $branchId)
            ->where('is_void', false)
            ->whereBetween('treg', [$startDate, $endDate])
            ->get();

        $selectedRangeParam = $request->input('selectedRange', 'Today');
        $startDateParam = $request->input('startDate', null);
        $endDateParam = $request->input('endDate', null);

        return view('company.reports.birPwdSalesReport', compact(
            'company',
            'branches',
            'branchId',
            'selectedRangeParam',
            'startDateParam',
            'endDateParam',
            'discounts'
        ));
    }

    public function birNaacSalesReport(Request $request)
    {
        $company = $request->attributes->get('company');
        $branches = $company->activeBranches;
        $branchId = (int) $request->query('branch_id', $branches->first()->id); // CL-080
        $dateParam = $request->input('date_range', null);

        $startDate = Carbon::now()->format('Y-m-d 00:00:00');
        $endDate = Carbon::now()->format('Y-m-d 23:59:59');
        if ($dateParam) {
            list($startDate, $endDate) = explode(" - ", $dateParam);

            $startDate = Carbon::parse($startDate)->format('Y-m-d 00:00:00');
            $endDate = Carbon::parse($endDate)->format('Y-m-d 23:59:59');
        }

        if ($request->isMethod('post') && !$request->input('search')) {
            $branch = Branch::find($branchId);
            return Excel::download(new BirNaacSalesReportExport($branchId, $startDate, $endDate), "$branch->name - NAAC Sales Book Report - $startDate - $endDate.xlsx");
        }

        $discounts = Discount::whereIn('discount_type_id', \App\Support\DiscountBook::typeIds('naac', $company->id)) // CL-087: was fixed type 29
            ->where('branch_id', $branchId)
            ->where('is_void', false)
            ->whereBetween('treg', [$startDate, $endDate])
            ->get();

        $selectedRangeParam = $request->input('selectedRange', 'Today');
        $startDateParam = $request->input('startDate', null);
        $endDateParam = $request->input('endDate', null);

        return view('company.reports.birNaacSalesReport', compact(
            'company',
            'branches',
            'branchId',
            'selectedRangeParam',
            'startDateParam',
            'endDateParam',
            'discounts'
        ));
    }

    public function birSoloParentSalesReport(Request $request)
    {
        $discountTypeId = 11;

        $company = $request->attributes->get('company');
        $branches = $company->activeBranches;
        $branchId = (int) $request->query('branch_id', $branches->first()->id); // CL-080
        $dateParam = $request->input('date_range', null);

        $startDate = Carbon::now()->format('Y-m-d 00:00:00');
        $endDate = Carbon::now()->format('Y-m-d 23:59:59');
        if ($dateParam) {
            list($startDate, $endDate) = explode(" - ", $dateParam);

            $startDate = Carbon::parse($startDate)->format('Y-m-d 00:00:00');
            $endDate = Carbon::parse($endDate)->format('Y-m-d 23:59:59');
        }

        if ($request->isMethod('post') && !$request->input('search')) {
            $branch = Branch::find($branchId);
            return Excel::download(new BirSoloParentSalesReportExport($branchId, $startDate, $endDate), "$branch->name - Solo Parent Sales Book Report - $startDate - $endDate.xlsx");
        }

        $discounts = Discount::whereIn('discount_type_id', \App\Support\DiscountBook::typeIds('solo_parent', $company->id)) // CL-087: was fixed type 11
            ->where('branch_id', $branchId)
            ->where('is_void', false)
            ->whereBetween('treg', [$startDate, $endDate])
            ->get();

        $selectedRangeParam = $request->input('selectedRange', 'Today');
        $startDateParam = $request->input('startDate', null);
        $endDateParam = $request->input('endDate', null);

        return view('company.reports.birSoloParentSalesReport', compact(
            'company',
            'branches',
            'branchId',
            'selectedRangeParam',
            'startDateParam',
            'endDateParam',
            'discounts'
        ));
    } 
    
    public function categorySalesReport(Request $request)
    {
        $company = $request->attributes->get('company');
        $branches = $company->activeBranches;
        
        $branchId = (int) $request->query('branch_id', $branches->first()->id); // CL-080

        $dateParam = $request->input('date_range', null);

        $startDate = Carbon::now()->format('Y-m-d 00:00:00');
        $endDate = Carbon::now()->format('Y-m-d 23:59:59');
        if ($dateParam) {
            list($startDate, $endDate) = explode(" - ", $dateParam);

            $startDate = Carbon::parse($startDate)->format('Y-m-d 00:00:00');
            $endDate = Carbon::parse($endDate)->format('Y-m-d 23:59:59');
        }

        if ($request->isMethod('post')) {
            $branch = Branch::find($branchId);
            
            return Excel::download(
                new CategorySalesReportExport($branchId, $startDate, $endDate),
                'Category_Sales_Report_' . $branch->name . '_' . Carbon::parse($startDate)->format('Y-m-d') . '_' . Carbon::parse($endDate)->format('Y-m-d') . '.xlsx'
            );
        }

        // Get category sales data for the view using raw SQL
        $categorySalesQuery = "
            SELECT 
                isync.categories.name as category, 
                SUM(transactional_db.orders.qty) as quantity_sold,
                SUM(CASE WHEN transactional_db.orders.discount_amount > 0 THEN transactional_db.orders.discount_amount ELSE 0 END) as discount_sales,
                SUM(transactional_db.orders.gross) as regular_sales
            FROM transactional_db.transactions
            INNER JOIN transactional_db.orders ON transactions.transaction_id = orders.transaction_id
                AND transactions.branch_id = orders.branch_id
                AND transactions.pos_machine_id = orders.pos_machine_id
                AND orders.is_void = FALSE
                AND orders.is_completed = TRUE
                AND orders.is_back_out = FALSE
            INNER JOIN isync.products ON orders.product_id = products.id
            INNER JOIN isync.categories ON products.category_id = categories.id
            WHERE transactions.is_complete = TRUE AND NOT (transactions.is_account_receivable = 1 AND transactions.is_account_receivable_redeem = 0) /* CL-062: unpaid charge not a sale */
                AND transactions.branch_id = $branchId
                AND transactions.is_void = FALSE
                AND transactions.is_back_out = FALSE
                AND COALESCE(transactions.completed_at, transactions.treg) BETWEEN /* CL-065 */ '$startDate' AND '$endDate'
            GROUP BY isync.categories.name
            ORDER BY regular_sales DESC
        ";

        $categoryData = collect(DB::select($categorySalesQuery));

        // Calculate totals
        $totalRegularSales = $categoryData->sum('regular_sales');
        $totalDiscountSales = $categoryData->sum('discount_sales');
        
        // Add percentage to each category
        $categoryData->transform(function($item) use ($totalRegularSales) {
            $item->percentage = $totalRegularSales > 0 ? round(($item->regular_sales / $totalRegularSales) * 100) : 0;
            return $item;
        });

        $startDateParam = Carbon::parse($startDate)->format('m/d/Y');
        $endDateParam = Carbon::parse($endDate)->format('m/d/Y');
        $selectedRangeParam = $request->input('selectedRange', 'Today');

        return view('company.reports.categorySales', compact(
            'company', 
            'branches', 
            'branchId',
            'categoryData',
            'totalRegularSales',
            'totalDiscountSales',
            'startDateParam',
            'endDateParam',
            'selectedRangeParam'
        ));
    }

    public function departmentSalesReport(Request $request)
    {
        $company = $request->attributes->get('company');
        $branches = $company->activeBranches;
        
        $branchId = (int) $request->query('branch_id', $branches->first()->id); // CL-080

        $dateParam = $request->input('date_range', null);

        $startDate = Carbon::now()->format('Y-m-d 00:00:00');
        $endDate = Carbon::now()->format('Y-m-d 23:59:59');
        if ($dateParam) {
            list($startDate, $endDate) = explode(" - ", $dateParam);

            $startDate = Carbon::parse($startDate)->format('Y-m-d 00:00:00');
            $endDate = Carbon::parse($endDate)->format('Y-m-d 23:59:59');
        }

        if ($request->isMethod('post')) {
            $branch = Branch::find($branchId);
            
            return Excel::download(
                new DepartmentSalesReportExport($branchId, $startDate, $endDate),
                'Department_Sales_Report_' . $branch->name . '_' . Carbon::parse($startDate)->format('Y-m-d') . '_' . Carbon::parse($endDate)->format('Y-m-d') . '.xlsx'
            );
        }

        // Get department sales data for the view using raw SQL
        $departmentSalesQuery = "
            SELECT 
                isync.departments.name as department, 
                SUM(transactional_db.orders.qty) as quantity_sold,
                SUM(transactional_db.orders.gross) as gross_sales,
                SUM(CASE WHEN transactional_db.orders.discount_amount > 0 THEN transactional_db.orders.discount_amount ELSE 0 END) as discount_sales,
                SUM(transactional_db.orders.gross - CASE WHEN transactional_db.orders.discount_amount > 0 THEN transactional_db.orders.discount_amount ELSE 0 END) as net_sales
            FROM transactional_db.transactions
            INNER JOIN transactional_db.orders ON transactions.transaction_id = orders.transaction_id
                AND transactions.branch_id = orders.branch_id
                AND transactions.pos_machine_id = orders.pos_machine_id
                AND orders.is_void = FALSE
                AND orders.is_completed = TRUE
                AND orders.is_back_out = FALSE
            INNER JOIN isync.products ON orders.product_id = products.id
            INNER JOIN isync.departments ON products.department_id = departments.id
            WHERE transactions.is_complete = TRUE AND NOT (transactions.is_account_receivable = 1 AND transactions.is_account_receivable_redeem = 0) /* CL-062: unpaid charge not a sale */
                AND transactions.branch_id = $branchId
                AND transactions.is_void = FALSE
                AND transactions.is_back_out = FALSE
                AND COALESCE(transactions.completed_at, transactions.treg) BETWEEN /* CL-065 */ '$startDate' AND '$endDate'
            GROUP BY isync.departments.name
            ORDER BY gross_sales DESC
        ";

        $departmentData = collect(DB::select($departmentSalesQuery));

        // Calculate totals
        $totalGrossSales = $departmentData->sum('gross_sales');
        $totalDiscountSales = $departmentData->sum('discount_sales');
        $totalNetSales = $departmentData->sum('net_sales');
        
        // Add percentage to each department
        $departmentData->transform(function($item) use ($totalNetSales) {
            $item->percentage = $totalNetSales > 0 ? round(($item->net_sales / $totalNetSales) * 100) : 0;
            return $item;
        });

        $startDateParam = Carbon::parse($startDate)->format('m/d/Y');
        $endDateParam = Carbon::parse($endDate)->format('m/d/Y');
        $selectedRangeParam = $request->input('selectedRange', 'Today');

        return view('company.reports.departmentSales', compact(
            'company', 
            'branches', 
            'branchId',
            'departmentData',
            'totalGrossSales',
            'totalDiscountSales',
            'totalNetSales',
            'startDateParam',
            'endDateParam',
            'selectedRangeParam'
        ));
    }

    public function salesReturnReport(Request $request)
    {
        $company = $request->attributes->get('company');
        $branches = $company->activeBranches;
        
        $branchId = (int) $request->query('branch_id', $branches->first()->id); // CL-080

        $dateParam = $request->input('date_range', null);

        $startDate = Carbon::now()->format('Y-m-d 00:00:00');
        $endDate = Carbon::now()->format('Y-m-d 23:59:59');
        if ($dateParam) {
            list($startDate, $endDate) = explode(" - ", $dateParam);

            $startDate = Carbon::parse($startDate)->format('Y-m-d 00:00:00');
            $endDate = Carbon::parse($endDate)->format('Y-m-d 23:59:59');
        }

        if ($request->isMethod('post')) {
            $branch = Branch::find($branchId);
            
            return Excel::download(
                new SalesReturnReportExport($branchId, $startDate, $endDate),
                'Sales_Return_Report_' . $branch->name . '_' . Carbon::parse($startDate)->format('Y-m-d') . '_' . Carbon::parse($endDate)->format('Y-m-d') . '.xlsx'
            );
        }

        // Get sales return data for the view using raw SQL
        $salesReturnQuery = "
            SELECT 
                isync.products.name, 
                transactional_db.transactions.pos_machine_id as machine_number,
                SUM(ABS(transactional_db.orders.qty)) as quantity,
                SUM(ABS(transactional_db.orders.gross)) as total_amount
            FROM transactional_db.transactions
            INNER JOIN transactional_db.orders ON transactions.transaction_id = orders.transaction_id
                AND transactions.branch_id = orders.branch_id
                AND transactions.pos_machine_id = orders.pos_machine_id
                AND orders.is_void = FALSE
                AND orders.is_completed = TRUE
                AND orders.is_back_out = FALSE
                AND orders.qty < 0  -- This is the key filter for returns
            INNER JOIN isync.products ON orders.product_id = products.id
            WHERE transactions.is_complete = TRUE AND NOT (transactions.is_account_receivable = 1 AND transactions.is_account_receivable_redeem = 0) /* CL-062: unpaid charge not a sale */
                AND transactions.branch_id = $branchId
                AND transactions.is_void = FALSE
                AND transactions.is_back_out = FALSE
                AND COALESCE(transactions.completed_at, transactions.treg) BETWEEN /* CL-065 */ '$startDate' AND '$endDate'
            GROUP BY isync.products.name, transactional_db.transactions.pos_machine_id
            ORDER BY total_amount DESC
        ";

        $returnData = collect(DB::select($salesReturnQuery));

        // Calculate total
        $totalReturnAmount = $returnData->sum('total_amount');
        
        $startDateParam = Carbon::parse($startDate)->format('m/d/Y');
        $endDateParam = Carbon::parse($endDate)->format('m/d/Y');
        $selectedRangeParam = $request->input('selectedRange', 'Today');

        return view('company.reports.salesReturn', compact(
            'company', 
            'branches', 
            'branchId',
            'returnData',
            'totalReturnAmount',
            'startDateParam',
            'endDateParam',
            'selectedRangeParam'
        ));
    }

    public function subCategorySalesReport(Request $request)
    {
        $company = $request->attributes->get('company');
        $branches = $company->activeBranches;
        
        $branchId = (int) $request->query('branch_id', $branches->first()->id); // CL-080

        $dateParam = $request->input('date_range', null);

        $startDate = Carbon::now()->format('Y-m-d 00:00:00');
        $endDate = Carbon::now()->format('Y-m-d 23:59:59');
        if ($dateParam) {
            list($startDate, $endDate) = explode(" - ", $dateParam);

            $startDate = Carbon::parse($startDate)->format('Y-m-d 00:00:00');
            $endDate = Carbon::parse($endDate)->format('Y-m-d 23:59:59');
        }

        if ($request->isMethod('post')) {
            $branch = Branch::find($branchId);
            
            return Excel::download(
                new SubCategorySalesReportExport($branchId, $startDate, $endDate),
                'Sub_Category_Sales_Report_' . $branch->name . '_' . Carbon::parse($startDate)->format('Y-m-d') . '_' . Carbon::parse($endDate)->format('Y-m-d') . '.xlsx'
            );
        }

        // Get subcategory sales data for the view using raw SQL
        $subCategorySalesQuery = "
            SELECT 
                isync.subcategories.name as subcategory, 
                SUM(transactional_db.orders.qty) as quantity_sold,
                SUM(CASE WHEN transactional_db.orders.discount_amount > 0 THEN transactional_db.orders.discount_amount ELSE 0 END) as discount_sales,
                SUM(transactional_db.orders.gross) as regular_sales
            FROM transactional_db.transactions
            INNER JOIN transactional_db.orders ON transactions.transaction_id = orders.transaction_id
                AND transactions.branch_id = orders.branch_id
                AND transactions.pos_machine_id = orders.pos_machine_id
                AND orders.is_void = FALSE
                AND orders.is_completed = TRUE
                AND orders.is_back_out = FALSE
                /* CL-082: returns now deducted, same as the category and department reports (was: AND orders.qty > 0) */
            INNER JOIN isync.products ON orders.product_id = products.id
            INNER JOIN isync.subcategories ON products.subcategory_id = subcategories.id
            WHERE transactions.is_complete = TRUE AND NOT (transactions.is_account_receivable = 1 AND transactions.is_account_receivable_redeem = 0) /* CL-062: unpaid charge not a sale */
                AND transactions.branch_id = $branchId
                AND transactions.is_void = FALSE
                AND transactions.is_back_out = FALSE
                AND COALESCE(transactions.completed_at, transactions.treg) BETWEEN /* CL-065 */ '$startDate' AND '$endDate'
            GROUP BY isync.subcategories.name
            ORDER BY regular_sales DESC
        ";

        $subcategoryData = collect(DB::select($subCategorySalesQuery));

        // Calculate totals
        $totalRegularSales = $subcategoryData->sum('regular_sales');
        $totalDiscountSales = $subcategoryData->sum('discount_sales');
        
        // Add percentage to each subcategory
        $subcategoryData->transform(function($item) use ($totalRegularSales) {
            $item->percentage = $totalRegularSales > 0 ? round(($item->regular_sales / $totalRegularSales) * 100) : 0;
            return $item;
        });

        $startDateParam = Carbon::parse($startDate)->format('m/d/Y');
        $endDateParam = Carbon::parse($endDate)->format('m/d/Y');
        $selectedRangeParam = $request->input('selectedRange', 'Today');

        return view('company.reports.subCategorySales', compact(
            'company', 
            'branches', 
            'branchId',
            'subcategoryData',
            'totalRegularSales',
            'totalDiscountSales',
            'startDateParam',
            'endDateParam',
            'selectedRangeParam'
        ));
    }
    
    public function hourlySalesReport(Request $request)
    {
        $company = $request->attributes->get('company');
        $branches = $company->activeBranches;
        
        $branchId = (int) $request->query('branch_id', $branches->first()->id); // CL-080

        $dateParam = $request->input('date_range', null);

        $startDate = Carbon::now()->format('Y-m-d');
        $endDate = Carbon::now()->format('Y-m-d');
        if ($dateParam) {
            list($startDate, $endDate) = explode(" - ", $dateParam);

            $startDate = Carbon::parse($startDate)->format('Y-m-d');
            $endDate = Carbon::parse($endDate)->format('Y-m-d');
        }

        if ($request->isMethod('post')) {
            $branch = Branch::find($branchId);
            
            return Excel::download(
                new HourlySalesReportExport($branchId, $startDate, $endDate),
                'Hourly_Sales_Report_' . $branch->name . '_' . Carbon::parse($startDate)->format('Y-m-d') . '_' . Carbon::parse($endDate)->format('Y-m-d') . '.xlsx'
            );
        }

        // Get hourly sales data for the view using raw SQL
        $hourlySalesQuery = "
            SELECT 
                DATE(COALESCE(transactions.completed_at, transactions.treg)) as sale_date,
                HOUR(COALESCE(transactions.completed_at, transactions.treg)) as sale_hour,
                SUM(transactions.gross_sales) as total_sales
            FROM transactional_db.transactions
            WHERE transactions.is_complete = TRUE AND NOT (transactions.is_account_receivable = 1 AND transactions.is_account_receivable_redeem = 0) /* CL-062: unpaid charge not a sale */
                AND transactions.branch_id = $branchId
                AND transactions.is_void = FALSE
                AND transactions.is_back_out = FALSE
                AND COALESCE(transactions.completed_at, transactions.treg) BETWEEN '$startDate 00:00:00' AND '$endDate 23:59:59'
            GROUP BY DATE(COALESCE(transactions.completed_at, transactions.treg)), HOUR(COALESCE(transactions.completed_at, transactions.treg))
            ORDER BY sale_date, sale_hour
        ";

        $salesData = collect(DB::select($hourlySalesQuery));
        
        // Organize data by date and hour
        $salesByHour = [];
        $timeSlots = [
            '00:00-01:00', '01:00-02:00', '02:00-3:00', '3:00-4:00', '4:00-5:00',
            '5:00-6:00', '6:00-7:00', '7:00-08:00', '8:00-9:00', '9:00-10:00',
            '10:00-11:00', '11:00-12:00', '12:00-13:00', '13:00-14:00', '14:00-15:00',
            '15:00-16:00', '16:00-17:00', '17:00-18:00', '18:00-19:00', '19:00-20:00',
            '20:00-21:00', '21:00-22:00', '22:00-23:00', '23:00-24:00'
        ];
        
        foreach ($salesData as $sale) {
            $salesByHour[$sale->sale_date][intval($sale->sale_hour)] = $sale->total_sales;
        }
        
        // Create date range for the view
        $period = \Carbon\CarbonPeriod::create($startDate, $endDate);
        $days = [];
        
        foreach ($period as $date) {
            $days[] = [
                'date' => $date->format('Y-m-d'),
                'formatted_date' => $date->format('M j, Y'),
                'day_name' => $date->format('l')
            ];
        }

        $startDateParam = Carbon::parse($startDate)->format('m/d/Y');
        $endDateParam = Carbon::parse($endDate)->format('m/d/Y');
        $selectedRangeParam = $request->input('selectedRange', 'Today');

        return view('company.reports.hourlySales', compact(
            'company', 
            'branches', 
            'branchId',
            'salesByHour',
            'timeSlots',
            'days',
            'startDateParam',
            'endDateParam',
            'selectedRangeParam'
        ));
    }
    
    public function hourlySalesSummaryReport(Request $request)
    {
        $company = $request->attributes->get('company');
        $branches = $company->activeBranches;
        
        $branchId = (int) $request->query('branch_id', $branches->first()->id); // CL-080
        $branch = Branch::find($branchId);
        $branchName = $branch->name;

        $dateParam = $request->input('date_range', null);

        $startDate = Carbon::now()->format('Y-m-d');
        $endDate = Carbon::now()->format('Y-m-d');
        if ($dateParam) {
            list($startDate, $endDate) = explode(" - ", $dateParam);

            $startDate = Carbon::parse($startDate)->format('Y-m-d');
            $endDate = Carbon::parse($endDate)->format('Y-m-d');
        }

        if ($request->isMethod('post')) {
            return Excel::download(
                new HourlySalesSummaryExport($branchId, $startDate, $endDate),
                'Hourly_Sales_Summary_' . $branch->name . '_' . Carbon::parse($startDate)->format('Y-m-d') . '_' . Carbon::parse($endDate)->format('Y-m-d') . '.xlsx'
            );
        }

        // Get hourly sales data
        $hourlySalesQuery = "
            SELECT 
                DATE(COALESCE(transactions.completed_at, transactions.treg)) as sale_date,
                HOUR(COALESCE(transactions.completed_at, transactions.treg)) as sale_hour,
                SUM(transactions.gross_sales) as total_sales
            FROM transactional_db.transactions
            WHERE transactions.is_complete = TRUE AND NOT (transactions.is_account_receivable = 1 AND transactions.is_account_receivable_redeem = 0) /* CL-062: unpaid charge not a sale */
                AND transactions.branch_id = $branchId
                AND transactions.is_void = FALSE
                AND transactions.is_back_out = FALSE
                AND COALESCE(transactions.completed_at, transactions.treg) BETWEEN '$startDate 00:00:00' AND '$endDate 23:59:59'
            GROUP BY DATE(COALESCE(transactions.completed_at, transactions.treg)), HOUR(COALESCE(transactions.completed_at, transactions.treg))
            ORDER BY sale_date, sale_hour
        ";

        $salesData = collect(DB::select($hourlySalesQuery));
        
        // Get daily summary data
        $daySummaryQuery = "
            SELECT 
                DATE(COALESCE(t.completed_at, t.treg)) as sale_date,
                COUNT(*) as transactions,
                SUM(t.gross_sales) as gross_sales,
                SUM(t.net_sales) as net_sales,
                SUM(t.discount_amount) as discounts,
                SUM(t.vatable_sales) as vat_sales,
                SUM(t.vat_exempt_sales) as vat_exempt_sales,
                SUM(t.vat_amount) as vat_amount,
                SUM(COALESCE(p.cash, 0) - LEAST(COALESCE(t.`change`, 0), COALESCE(p.cash, 0))) as cash_sales /* cash kept: handed over minus change */,
                SUM(COALESCE(p.card, 0)) as card_sales,
                SUM(COALESCE(p.mobile, 0)) as mobile_sales,
                0 as ar_sales /* charges show under the way they were paid (unpaid charges are not sales, CL-062) */,
                SUM(COALESCE(p.online, 0)) as online_sales /* bank transfer and other non-cash */,
                SUM(t.total_unit_cost) as unit_cost,
                SUM(t.service_charge) as service_charge,
                SUM(t.net_sales - t.total_unit_cost) as gross_profit,
                CASE 
                    WHEN SUM(t.net_sales) > 0 THEN (SUM(t.net_sales - t.total_unit_cost) / SUM(t.net_sales)) * 100
                    ELSE 0
                END as gross_profit_percentage
            FROM transactional_db.transactions t
            LEFT JOIN ( /* CL-064: payments per sale, each line once, no voided lines (was joined on the wrong key and repeated
                           the sale's totals once per payment line) */
                SELECT branch_id, pos_machine_id, transaction_id,
                    SUM(CASE WHEN is_account_receivable = 0 AND LOWER(TRIM(payment_type_name)) = 'cash' THEN amount ELSE 0 END) AS cash,
                    SUM(CASE WHEN is_account_receivable = 0 AND LOWER(payment_type_name) LIKE '%card%' THEN amount ELSE 0 END) AS card,
                    SUM(CASE WHEN is_account_receivable = 0 AND (LOWER(payment_type_name) LIKE '%gcash%' OR LOWER(payment_type_name) LIKE '%maya%') THEN amount ELSE 0 END) AS mobile,
                    SUM(CASE WHEN is_account_receivable = 0 AND LOWER(TRIM(payment_type_name)) <> 'cash' AND LOWER(payment_type_name) NOT LIKE '%card%'
                             AND LOWER(payment_type_name) NOT LIKE '%gcash%' AND LOWER(payment_type_name) NOT LIKE '%maya%' THEN amount ELSE 0 END) AS online
                FROM (SELECT branch_id, pos_machine_id, transaction_id, payment_id, MAX(payment_type_name) AS payment_type_name,
                             MAX(is_account_receivable) AS is_account_receivable, MAX(amount) AS amount
                      FROM transactional_db.payments WHERE is_void = 0 GROUP BY branch_id, pos_machine_id, transaction_id, payment_id) d
                GROUP BY branch_id, pos_machine_id, transaction_id
            ) p ON p.branch_id = t.branch_id AND p.pos_machine_id = t.pos_machine_id AND p.transaction_id = t.transaction_id
            WHERE t.is_complete = TRUE AND NOT (t.is_account_receivable = 1 AND t.is_account_receivable_redeem = 0) /* CL-062: unpaid charge not a sale */
                AND t.branch_id = $branchId
                AND t.is_void = FALSE
                AND t.is_back_out = FALSE
                AND COALESCE(t.completed_at, t.treg) BETWEEN '$startDate 00:00:00' AND '$endDate 23:59:59'
            GROUP BY DATE(COALESCE(t.completed_at, t.treg))
            ORDER BY sale_date
        ";
        
        $summaryData = collect(DB::select($daySummaryQuery));
        
        // Organize data by date and hour
        $salesByHour = [];
        $daySummary = [];
        $totals = [
            'transactions' => 0,
            'gross_sales' => 0,
            'net_sales' => 0,
            'discounts' => 0,
            'vat_sales' => 0,
            'vat_exempt_sales' => 0,
            'vat_amount' => 0,
            'cash_sales' => 0,
            'card_sales' => 0,
            'mobile_sales' => 0,
            'ar_sales' => 0,
            'online_sales' => 0,
            'unit_cost' => 0,
            'service_charge' => 0,
            'gross_profit' => 0
        ];
        
        $hourlyTotals = array_fill(0, 24, 0);
        
        foreach ($salesData as $sale) {
            $salesByHour[$sale->sale_date][intval($sale->sale_hour)] = $sale->total_sales;
            $hourlyTotals[intval($sale->sale_hour)] += $sale->total_sales;
        }
        
        foreach ($summaryData as $summary) {
            $daySummary[$summary->sale_date] = [
                'transactions' => $summary->transactions,
                'gross_sales' => $summary->gross_sales,
                'net_sales' => $summary->net_sales,
                'discounts' => $summary->discounts,
                'vat_sales' => $summary->vat_sales,
                'vat_exempt_sales' => $summary->vat_exempt_sales,
                'vat_amount' => $summary->vat_amount,
                'cash_sales' => $summary->cash_sales,
                'card_sales' => $summary->card_sales,
                'mobile_sales' => $summary->mobile_sales,
                'ar_sales' => $summary->ar_sales,
                'online_sales' => $summary->online_sales,
                'unit_cost' => $summary->unit_cost,
                'service_charge' => $summary->service_charge,
                'gross_profit' => $summary->gross_profit,
                'gross_profit_percentage' => $summary->gross_profit_percentage
            ];
            
            // Calculate totals
            $totals['transactions'] += $summary->transactions;
            $totals['gross_sales'] += $summary->gross_sales;
            $totals['net_sales'] += $summary->net_sales;
            $totals['discounts'] += $summary->discounts;
            $totals['vat_sales'] += $summary->vat_sales;
            $totals['vat_exempt_sales'] += $summary->vat_exempt_sales;
            $totals['vat_amount'] += $summary->vat_amount;
            $totals['cash_sales'] += $summary->cash_sales;
            $totals['card_sales'] += $summary->card_sales;
            $totals['mobile_sales'] += $summary->mobile_sales;
            $totals['ar_sales'] += $summary->ar_sales;
            $totals['online_sales'] += $summary->online_sales;
            $totals['unit_cost'] += $summary->unit_cost;
            $totals['service_charge'] += $summary->service_charge;
            $totals['gross_profit'] += $summary->gross_profit;
        }
        
        // Calculate overall gross profit percentage
        if ($totals['net_sales'] > 0) {
            $totals['gross_profit_percentage'] = ($totals['gross_profit'] / $totals['net_sales']) * 100;
        } else {
            $totals['gross_profit_percentage'] = 0;
        }
        
        $timeSlots = [
            '00:00-01:00', '01:00-02:00', '02:00-3:00', '3:00-4:00', '4:00-5:00',
            '5:00-6:00', '6:00-7:00', '7:00-08:00', '8:00-9:00', '9:00-10:00',
            '10:00-11:00', '11:00-12:00', '12:00-13:00', '13:00-14:00', '14:00-15:00',
            '15:00-16:00', '16:00-17:00', '17:00-18:00', '18:00-19:00', '19:00-20:00',
            '20:00-21:00', '21:00-22:00', '22:00-23:00', '23:00-24:00'
        ];
        
        // Create date range for the view
        $period = \Carbon\CarbonPeriod::create($startDate, $endDate);
        $days = [];
        
        foreach ($period as $date) {
            $days[] = [
                'date' => $date->format('Y-m-d'),
                'formatted_date' => $date->format('M j, Y'),
                'day_name' => $date->format('l')
            ];
        }

        $startDateParam = Carbon::parse($startDate)->format('m/d/Y');
        $endDateParam = Carbon::parse($endDate)->format('m/d/Y');
        $selectedRangeParam = $request->input('selectedRange', 'Today');

        return view('company.reports.hourlySalesSummary', compact(
            'company', 
            'branches', 
            'branchId',
            'branchName',
            'salesByHour',
            'daySummary',
            'timeSlots',
            'days',
            'startDateParam',
            'endDateParam',
            'selectedRangeParam',
            'totals',
            'hourlyTotals'
        ));
    }

    public function hourlyTransactionReport(Request $request)
    {
        $company = $request->attributes->get('company');
        $branches = $company->activeBranches;
        
        $branchId = (int) $request->query('branch_id', $branches->first()->id); // CL-080

        $dateParam = $request->input('date_range', null);

        $startDate = Carbon::now()->format('Y-m-d');
        $endDate = Carbon::now()->format('Y-m-d');
        if ($dateParam) {
            list($startDate, $endDate) = explode(" - ", $dateParam);

            $startDate = Carbon::parse($startDate)->format('Y-m-d');
            $endDate = Carbon::parse($endDate)->format('Y-m-d');
        }

        if ($request->isMethod('post')) {
            $branch = Branch::find($branchId);
            
            return Excel::download(
                new HourlyTransactionReportExport($branchId, $startDate, $endDate),
                'Hourly_Transaction_Report_' . $branch->name . '_' . Carbon::parse($startDate)->format('Y-m-d') . '_' . Carbon::parse($endDate)->format('Y-m-d') . '.xlsx'
            );
        }

        // Get hourly transaction data for the view using raw SQL
        $hourlyTransactionQuery = "
            SELECT 
                DATE(COALESCE(transactions.completed_at, transactions.treg)) as transaction_date,
                HOUR(COALESCE(transactions.completed_at, transactions.treg)) as transaction_hour,
                COUNT(transactions.id) as transaction_count
            FROM transactional_db.transactions
            WHERE transactions.is_complete = TRUE AND NOT (transactions.is_account_receivable = 1 AND transactions.is_account_receivable_redeem = 0) /* CL-062: unpaid charge not a sale */
                AND transactions.branch_id = $branchId
                AND transactions.is_void = FALSE
                AND transactions.is_back_out = FALSE
                AND COALESCE(transactions.completed_at, transactions.treg) BETWEEN '$startDate 00:00:00' AND '$endDate 23:59:59'
            GROUP BY DATE(COALESCE(transactions.completed_at, transactions.treg)), HOUR(COALESCE(transactions.completed_at, transactions.treg))
            ORDER BY transaction_date, transaction_hour
        ";

        $transactionsData = collect(DB::select($hourlyTransactionQuery));
        
        // Organize data by date and hour
        $transactionsByHour = [];
        $timeSlots = [
            '00:00-01:00', '01:00-02:00', '02:00-3:00', '3:00-4:00', '4:00-5:00',
            '5:00-6:00', '6:00-7:00', '7:00-08:00', '8:00-9:00', '9:00-10:00',
            '10:00-11:00', '11:00-12:00', '12:00-13:00', '13:00-14:00', '14:00-15:00',
            '15:00-16:00', '16:00-17:00', '17:00-18:00', '18:00-19:00', '19:00-20:00',
            '20:00-21:00', '21:00-22:00', '22:00-23:00', '23:00-24:00'
        ];
        
        foreach ($transactionsData as $transaction) {
            $transactionsByHour[$transaction->transaction_date][intval($transaction->transaction_hour)] = $transaction->transaction_count;
        }
        
        // Create date range for the view
        $period = \Carbon\CarbonPeriod::create($startDate, $endDate);
        $days = [];
        
        foreach ($period as $date) {
            $days[] = [
                'date' => $date->format('Y-m-d'),
                'formatted_date' => $date->format('M j, Y'),
                'day_name' => $date->format('l')
            ];
        }

        $startDateParam = Carbon::parse($startDate)->format('m/d/Y');
        $endDateParam = Carbon::parse($endDate)->format('m/d/Y');
        $selectedRangeParam = $request->input('selectedRange', 'Today');

        return view('company.reports.hourlyTransaction', compact(
            'company', 
            'branches', 
            'branchId',
            'transactionsByHour',
            'timeSlots',
            'days',
            'startDateParam',
            'endDateParam',
            'selectedRangeParam'
        ));
    }

    public function safekeepingReport(Request $request)
    {
        $company = $request->attributes->get('company');
        $branches = $company->activeBranches;
        
        $branchId = (int) $request->query('branch_id', $branches->first()->id); // CL-080

        $dateParam = $request->input('date_range', null);

        $startDate = Carbon::now()->format('Y-m-d');
        $endDate = Carbon::now()->format('Y-m-d');
        if ($dateParam) {
            list($startDate, $endDate) = explode(" - ", $dateParam);

            $startDate = Carbon::parse($startDate)->format('Y-m-d');
            $endDate = Carbon::parse($endDate)->format('Y-m-d');
        }

        if ($request->isMethod('post')) {
            $branch = Branch::find($branchId);
            
            return Excel::download(
                new SafekeepingReportExport($branchId, $startDate, $endDate),
                'Safekeeping_Report_' . $branch->name . '_' . Carbon::parse($startDate)->format('Y-m-d') . '_' . Carbon::parse($endDate)->format('Y-m-d') . '.xlsx'
            );
        }

        // Get safekeeping data for the view
        $safekeepingQuery = "
            SELECT 
                safekeepings.created_at as date,
                safekeepings.pos_machine_id as machine_number,
                safekeepings.amount as amount,
                safekeepings.cashier_name as cashier_name
            FROM transactional_db.safekeepings
            WHERE safekeepings.branch_id = $branchId
                AND safekeepings.created_at BETWEEN '$startDate 00:00:00' AND '$endDate 23:59:59'
            ORDER BY safekeepings.created_at ASC
        ";

        $safekeepingData = collect(DB::select($safekeepingQuery));
        
        // Calculate total
        $totalAmount = $safekeepingData->sum('amount');

        $startDateParam = Carbon::parse($startDate)->format('m/d/Y');
        $endDateParam = Carbon::parse($endDate)->format('m/d/Y');
        $selectedRangeParam = $request->input('selectedRange', 'Today');

        return view('company.reports.safekeeping', compact(
            'company', 
            'branches', 
            'branchId',
            'safekeepingData',
            'totalAmount',
            'startDateParam',
            'endDateParam',
            'endDateParam',
            'selectedRangeParam'
        ));
    }

    public function topPerformingProducts(Request $request)
    {
        $company = $request->attributes->get('company');
        $branches = $company->activeBranches;

        $branchId = (int) $request->input('branch_id', $branches->first()->id); // CL-080
        $branch = Branch::find($branchId);

        $dateParam = $request->input('date_range', null);

        $startDate = Carbon::now()->format('Y-m-d 00:00:00');
        $endDate = Carbon::now()->format('Y-m-d 23:59:59');
        if ($dateParam) {
            list($startDate, $endDate) = explode(" - ", $dateParam);

            $startDate = Carbon::parse($startDate)->format('Y-m-d 00:00:00');
            $endDate = Carbon::parse($endDate)->format('Y-m-d 23:59:59');
        }

        $limit = $request->input('limit') === 'all' ? 'all' : '100';

        if ($request->isMethod('post')) {
            return Excel::download(
                new TopPerformingProductsExport($branchId, $startDate, $endDate, $limit),
                "Top Performing Products Report - $startDate to $endDate.xlsx"
            );
        }

        if ($request->ajax()) {
            return $this->topPerformingProductsData($request, (int) $branchId, $startDate, $endDate, $limit);
        }

        $selectedRangeParam = $request->input('selectedRange', 'Today');
        $startDateParam = $request->input('startDate', null);
        $endDateParam = $request->input('endDate', null);

        return view('company.reports.topPerformingProducts', compact(
            'company',
            'branches',
            'branch',
            'branchId',
            'limit',
            'selectedRangeParam',
            'startDateParam',
            'endDateParam'
        ));
    }

    private function topPerformingProductsData(Request $request, int $branchId, string $startDate, string $endDate, string $limit)
    {
        [$query, $bindings] = $this->topPerformingProductsQuery($branchId, $startDate, $endDate, $limit);
        $rows = collect(DB::select($query, $bindings));
        $recordsTotal = $rows->count();

        $search = trim((string) $request->input('search.value', ''));
        if ($search !== '') {
            $needle = mb_strtolower($search);
            $rows = $rows->filter(function ($row) use ($needle) {
                $haystack = mb_strtolower(implode(' ', [
                    (string) $row->description,
                    (string) $row->sku,
                    (string) $row->department,
                    (string) $row->category,
                    (string) $row->sub_category,
                ]));

                return str_contains($haystack, $needle);
            })->values();
        }

        $recordsFiltered = $rows->count();

        $orderColumns = [
            0 => 'description',
            1 => 'sku',
            2 => 'department',
            3 => 'category',
            4 => 'sub_category',
            5 => 'quantity_sold',
            6 => 'ar_unpaid_quantity',
            7 => 'total_unit_cost',
            8 => 'discount_sales',
            9 => 'regular_sales',
            10 => 'sales_percentage',
        ];
        $numericColumns = [
            'quantity_sold',
            'ar_unpaid_quantity',
            'total_unit_cost',
            'discount_sales',
            'regular_sales',
            'sales_percentage',
        ];
        $orderIndex = (int) $request->input('order.0.column', 9);
        $orderColumn = $orderColumns[$orderIndex] ?? 'regular_sales';
        $descending = $request->input('order.0.dir') !== 'asc';

        $rows = $rows->sortBy(function ($row) use ($orderColumn, $numericColumns) {
            $value = $row->{$orderColumn} ?? null;

            if (in_array($orderColumn, $numericColumns, true)) {
                return (float) $value;
            }

            return mb_strtolower((string) $value);
        }, SORT_REGULAR, $descending)->values();

        $start = max(0, (int) $request->input('start', 0));
        $length = (int) $request->input('length', 25);
        if ($length < 1 || $length > 100) {
            $length = 25;
        }

        $data = $rows->slice($start, $length)->values()->map(function ($product) {
            return [
                'description' => $product->description,
                'sku' => $product->sku,
                'department' => $product->department,
                'category' => $product->category,
                'sub_category' => $product->sub_category,
                'quantity_sold' => number_format($product->quantity_sold, 0),
                'ar_unpaid_quantity' => number_format($product->ar_unpaid_quantity, 0),
                'total_unit_cost' => number_format($product->total_unit_cost, 2),
                'discount_sales' => number_format($product->discount_sales, 2),
                'regular_sales' => number_format($product->regular_sales, 2),
                'sales_percentage' => number_format($product->sales_percentage, 0) . '%',
            ];
        });

        return response()->json([
            'draw' => (int) $request->input('draw'),
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'data' => $data,
        ]);
    }

    private function topPerformingProductsQuery(int $branchId, string $startDate, string $endDate, string $limit): array
    {
        $transactionalDb = config('database.connections.transactional_db.database');
        $mainDb = config('database.connections.mysql.database');
        $limitSql = $limit === 'all' ? '' : 'LIMIT 100';

        $query = "SELECT
                    COALESCE(products.name, orders_agg.product_name) AS `description`,
                    products.sku,
                    departments.name AS `department`,
                    categories.name AS `category`,
                    subcategories.name AS `sub_category`,
                    orders_agg.quantity_sold,
                    0 AS `ar_unpaid_quantity`,
                    orders_agg.total_unit_cost,
                    orders_agg.discount_sales,
                    orders_agg.regular_sales,
                    CASE
                        WHEN SUM(orders_agg.regular_sales) OVER () = 0 THEN 0
                        ELSE orders_agg.regular_sales / SUM(orders_agg.regular_sales) OVER () * 100
                    END AS `sales_percentage`
                FROM (
                    SELECT
                        orders.product_id,
                        MAX(orders.name) AS product_name,
                        SUM(orders.qty) AS quantity_sold,
                        SUM(orders.total_cost) AS total_unit_cost,
                        SUM(orders.discount_amount) AS discount_sales,
                        SUM(orders.total) AS regular_sales
                    FROM {$transactionalDb}.transactions
                    INNER JOIN {$transactionalDb}.orders
                        ON orders.branch_id = transactions.branch_id
                        AND orders.transaction_id = transactions.transaction_id
                        AND orders.pos_machine_id = transactions.pos_machine_id
                        AND orders.is_void = 0
                        AND orders.is_completed = 1
                        AND orders.is_back_out = 0
                        AND orders.is_return = 0
                    WHERE transactions.branch_id = ?
                        AND transactions.is_complete = 1 AND NOT (transactions.is_account_receivable = 1 AND transactions.is_account_receivable_redeem = 0) /* CL-062: unpaid charge not a sale */
                        AND transactions.is_void = 0
                        AND transactions.is_back_out = 0
                        AND COALESCE(transactions.completed_at, transactions.treg) BETWEEN ? AND ?
                    GROUP BY orders.product_id
                ) AS orders_agg
                LEFT JOIN {$mainDb}.products ON products.id = orders_agg.product_id
                LEFT JOIN {$mainDb}.departments ON departments.id = products.department_id
                LEFT JOIN {$mainDb}.categories ON categories.id = products.category_id
                LEFT JOIN {$mainDb}.subcategories ON subcategories.id = products.subcategory_id
                ORDER BY orders_agg.regular_sales DESC
                {$limitSql}";

        return [$query, [$branchId, $startDate, $endDate]];
    }

    public function monthlySalesSummaryReport(Request $request)
    {
        $company = $request->attributes->get('company');
        $branches = $company->activeBranches;
        
        $branchId = (int) $request->query('branch_id', $branches->first()->id); // CL-080
        $branch = Branch::find($branchId);
        $branchName = $branch->name;

        $dateParam = $request->input('date_range', null);

        // Default to the last 12 months if no date range provided
        $endDate = Carbon::now()->format('Y-m-d');
        $startDate = Carbon::now()->subMonths(11)->startOfMonth()->format('Y-m-d');
        
        if ($dateParam) {
            list($startDate, $endDate) = explode(" - ", $dateParam);

            $startDate = Carbon::parse($startDate)->format('Y-m-d');
            $endDate = Carbon::parse($endDate)->format('Y-m-d');
        }

        if ($request->isMethod('post')) {
            return Excel::download(
                new MonthlySalesSummaryExport($branchId, $startDate, $endDate),
                'Monthly_Sales_Summary_' . $branch->name . '_' . Carbon::parse($startDate)->format('Y-m-d') . '_' . Carbon::parse($endDate)->format('Y-m-d') . '.xlsx'
            );
        }

        // Get monthly sales data
        $monthlySalesQuery = "
            SELECT 
                YEAR(COALESCE(t.completed_at, t.treg)) as year,
                MONTH(COALESCE(t.completed_at, t.treg)) as month,
                MAX(MONTHNAME(COALESCE(t.completed_at, t.treg))) as month_name,
                COUNT(*) as transactions,
                SUM(t.gross_sales) as gross_sales,
                SUM(t.net_sales) as net_sales,
                SUM(t.discount_amount) as discounts,
                SUM(t.vatable_sales) as vat_sales,
                SUM(t.vat_exempt_sales) as vat_exempt_sales,
                SUM(t.vat_amount) as vat_amount,
                SUM(COALESCE(p.cash, 0) - LEAST(COALESCE(t.`change`, 0), COALESCE(p.cash, 0))) as cash_sales /* cash kept: handed over minus change */,
                SUM(COALESCE(p.card, 0)) as card_sales,
                SUM(COALESCE(p.mobile, 0)) as mobile_sales,
                0 as ar_sales /* charges show under the way they were paid (unpaid charges are not sales, CL-062) */,
                SUM(COALESCE(p.online, 0)) as online_sales /* bank transfer and other non-cash */,
                SUM(t.total_unit_cost) as unit_cost,
                SUM(t.service_charge) as service_charge,
                SUM(t.net_sales - t.total_unit_cost) as gross_profit,
                CASE 
                    WHEN SUM(t.net_sales) > 0 THEN (SUM(t.net_sales - t.total_unit_cost) / SUM(t.net_sales)) * 100
                    ELSE 0
                END as gross_profit_percentage
            FROM transactional_db.transactions t
            LEFT JOIN ( /* CL-064: payments per sale, each line once, no voided lines (was joined on the wrong key and repeated
                           the sale's totals once per payment line) */
                SELECT branch_id, pos_machine_id, transaction_id,
                    SUM(CASE WHEN is_account_receivable = 0 AND LOWER(TRIM(payment_type_name)) = 'cash' THEN amount ELSE 0 END) AS cash,
                    SUM(CASE WHEN is_account_receivable = 0 AND LOWER(payment_type_name) LIKE '%card%' THEN amount ELSE 0 END) AS card,
                    SUM(CASE WHEN is_account_receivable = 0 AND (LOWER(payment_type_name) LIKE '%gcash%' OR LOWER(payment_type_name) LIKE '%maya%') THEN amount ELSE 0 END) AS mobile,
                    SUM(CASE WHEN is_account_receivable = 0 AND LOWER(TRIM(payment_type_name)) <> 'cash' AND LOWER(payment_type_name) NOT LIKE '%card%'
                             AND LOWER(payment_type_name) NOT LIKE '%gcash%' AND LOWER(payment_type_name) NOT LIKE '%maya%' THEN amount ELSE 0 END) AS online
                FROM (SELECT branch_id, pos_machine_id, transaction_id, payment_id, MAX(payment_type_name) AS payment_type_name,
                             MAX(is_account_receivable) AS is_account_receivable, MAX(amount) AS amount
                      FROM transactional_db.payments WHERE is_void = 0 GROUP BY branch_id, pos_machine_id, transaction_id, payment_id) d
                GROUP BY branch_id, pos_machine_id, transaction_id
            ) p ON p.branch_id = t.branch_id AND p.pos_machine_id = t.pos_machine_id AND p.transaction_id = t.transaction_id
            WHERE t.is_complete = TRUE AND NOT (t.is_account_receivable = 1 AND t.is_account_receivable_redeem = 0) /* CL-062: unpaid charge not a sale */
                AND t.branch_id = {$branchId}
                AND t.is_void = FALSE
                AND t.is_back_out = FALSE
                AND COALESCE(t.completed_at, t.treg) BETWEEN '{$startDate} 00:00:00' AND '{$endDate} 23:59:59'
            GROUP BY YEAR(COALESCE(t.completed_at, t.treg)), MONTH(COALESCE(t.completed_at, t.treg))
            ORDER BY YEAR(COALESCE(t.completed_at, t.treg)), MONTH(COALESCE(t.completed_at, t.treg))
        ";
        
        $summaryData = collect(DB::select($monthlySalesQuery));
        
        // Process data and calculate totals
        $monthlySales = [];
        $totals = [
            'transactions' => 0,
            'gross_sales' => 0,
            'net_sales' => 0,
            'discounts' => 0,
            'vat_sales' => 0,
            'vat_exempt_sales' => 0,
            'vat_amount' => 0,
            'cash_sales' => 0,
            'card_sales' => 0,
            'mobile_sales' => 0,
            'ar_sales' => 0,
            'online_sales' => 0,
            'unit_cost' => 0,
            'service_charge' => 0,
            'gross_profit' => 0,
            'gross_profit_percentage' => 0
        ];
        
        foreach ($summaryData as $summary) {
            $monthlySales[] = [
                'year' => $summary->year,
                'month' => $summary->month,
                'month_name' => $summary->month_name,
                'transactions' => $summary->transactions,
                'gross_sales' => $summary->gross_sales,
                'net_sales' => $summary->net_sales,
                'discounts' => $summary->discounts,
                'vat_sales' => $summary->vat_sales,
                'vat_exempt_sales' => $summary->vat_exempt_sales,
                'vat_amount' => $summary->vat_amount,
                'cash_sales' => $summary->cash_sales,
                'card_sales' => $summary->card_sales,
                'mobile_sales' => $summary->mobile_sales,
                'ar_sales' => $summary->ar_sales,
                'online_sales' => $summary->online_sales,
                'unit_cost' => $summary->unit_cost,
                'service_charge' => $summary->service_charge,
                'gross_profit' => $summary->gross_profit,
                'gross_profit_percentage' => $summary->gross_profit_percentage
            ];
            
            // Calculate totals
            $totals['transactions'] += $summary->transactions;
            $totals['gross_sales'] += $summary->gross_sales;
            $totals['net_sales'] += $summary->net_sales;
            $totals['discounts'] += $summary->discounts;
            $totals['vat_sales'] += $summary->vat_sales;
            $totals['vat_exempt_sales'] += $summary->vat_exempt_sales;
            $totals['vat_amount'] += $summary->vat_amount;
            $totals['cash_sales'] += $summary->cash_sales;
            $totals['card_sales'] += $summary->card_sales;
            $totals['mobile_sales'] += $summary->mobile_sales;
            $totals['ar_sales'] += $summary->ar_sales;
            $totals['online_sales'] += $summary->online_sales;
            $totals['unit_cost'] += $summary->unit_cost;
            $totals['service_charge'] += $summary->service_charge;
            $totals['gross_profit'] += $summary->gross_profit;
        }
        
        // Calculate overall gross profit percentage
        if ($totals['net_sales'] > 0) {
            $totals['gross_profit_percentage'] = ($totals['gross_profit'] / $totals['net_sales']) * 100;
        } else {
            $totals['gross_profit_percentage'] = 0;
        }

        $startDateParam = Carbon::parse($startDate)->format('m/d/Y');
        $endDateParam = Carbon::parse($endDate)->format('m/d/Y');
        $selectedRangeParam = $request->input('selectedRange', 'Today');

        return view('company.reports.monthlySalesSummary', compact(
            'company', 
            'branches', 
            'branchId',
            'branchName',
            'monthlySales',
            'totals',
            'startDateParam',
            'endDateParam',
            'selectedRangeParam'
        ));
    }

    private function determineSelectedRange($startDateParam, $endDateParam)
    {
        if (!$startDateParam || !$endDateParam) {
            return 'Today';
        }

        $start = Carbon::parse($startDateParam)->startOfDay();
        $end = Carbon::parse($endDateParam)->endOfDay();
        $now = Carbon::now();

        // Check for Today
        if ($start->isSameDay($now) && $end->isSameDay($now)) {
            return 'Today';
        }

        // Check for Yesterday
        $yesterday = $now->copy()->subDay();
        if ($start->isSameDay($yesterday) && $end->isSameDay($yesterday)) {
            return 'Yesterday';
        }

        // Check for This Week (Sunday to Saturday)
        $weekStart = $now->copy()->startOfWeek();
        $weekEnd = $now->copy()->endOfWeek();
        if ($start->isSameDay($weekStart) && $end->isSameDay($weekEnd)) {
            return 'This Week';
        }

        // Check for Last 7 Days
        $sevenDaysAgo = $now->copy()->subDays(7)->startOfDay();
        if ($start->isSameDay($sevenDaysAgo) && $end->isSameDay($now)) {
            return 'Last 7 days';
        }

        // Check for This Month
        $monthStart = $now->copy()->startOfMonth();
        $monthEnd = $now->copy()->endOfMonth();
        if ($start->isSameDay($monthStart) && $end->isSameDay($monthEnd)) {
            return 'This Month';
        }

        // Check for Last Month
        $lastMonth = $now->copy()->subMonth();
        $lastMonthStart = $lastMonth->copy()->startOfMonth();
        $lastMonthEnd = $lastMonth->copy()->endOfMonth();
        if ($start->isSameDay($lastMonthStart) && $end->isSameDay($lastMonthEnd)) {
            return 'Last Month';
        }

        // Check for Last 30 Days
        $thirtyDaysAgo = $now->copy()->subDays(30)->startOfDay();
        if ($start->isSameDay($thirtyDaysAgo) && $end->isSameDay($now)) {
            return 'Last 30 days';
        }

        // Check for This Year
        $yearStart = $now->copy()->startOfYear();
        $yearEnd = $now->copy()->endOfYear();
        if ($start->isSameDay($yearStart) && $end->isSameDay($yearEnd)) {
            return 'This Year';
        }

        // Check for Last Year
        $lastYear = $now->copy()->subYear();
        $lastYearStart = $lastYear->copy()->startOfYear();
        $lastYearEnd = $lastYear->copy()->endOfYear();
        if ($start->isSameDay($lastYearStart) && $end->isSameDay($lastYearEnd)) {
            return 'Last Year';
        }

        // Default to Custom Range
        return 'Custom Range';
    }

    public function accountReceivables(Request $request)
    {
        $company = $request->attributes->get('company');
        $scope = $this->resolveAccountReceivableBranches($request, $company);

        $accountReceivables = $this->accountReceivableSummaryQuery($company->id, $scope['branchIds'])
            ->orderBy('charge_accounts.name')
            ->paginate(25)
            ->withQueryString();

        $totals = $this->accountReceivableTotals($company->id, $scope['branchIds']);

        return view('company.reports.ar', [
            'accountReceivables' => $accountReceivables,
            'totals' => $totals,
            'company' => $company,
            'branches' => $scope['branches'],
            'branchId' => $scope['branchId'],
        ]);
    }

    public function accountReceivableDetails(Request $request, $companySlug, $customerId)
    {
        $company = $request->attributes->get('company');
        $customerId = (int) $customerId;
        $scope = $this->resolveAccountReceivableBranches($request, $company);

        $this->assertChargeAccountBelongsToCompany($company->id, $customerId);

        $summary = $this->accountReceivableSummaryQuery($company->id, $scope['branchIds'], $customerId)->first();
        $accountReceivables = collect($summary ? [$summary] : []);

        $transactions = $this->accountReceivableTransactionsQuery($scope['branchIds'], $customerId, true)
            ->paginate(25)
            ->withQueryString();

        return view('company.reports.arDetails', [
            'accountReceivables' => $accountReceivables,
            'company' => $company,
            'branches' => $scope['branches'],
            'branchId' => $scope['branchId'],
            'transactions' => $transactions,
            'customerId' => $customerId,
        ]);
    }

    private function resolveAccountReceivableBranches(Request $request, $company): array
    {
        $branches = $company->activeBranches()->orderBy('name')->get();
        $branchId = $request->query('branch_id');

        if ($branchId === null || $branchId === '') {
            return [
                'branches' => $branches,
                'branchId' => null,
                'branchIds' => $branches->pluck('id')->all(),
            ];
        }

        $selected = $branches->first(function ($branch) use ($branchId) {
            return (int) $branch->id === (int) $branchId;
        });

        if (!$selected) {
            abort(404);
        }

        return [
            'branches' => $branches,
            'branchId' => (int) $selected->id,
            'branchIds' => [(int) $selected->id],
        ];
    }
}