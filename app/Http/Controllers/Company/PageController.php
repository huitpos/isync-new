<?php

namespace App\Http\Controllers\Company;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\Company;
use App\Models\Department;
use Illuminate\Http\Request;

use App\Repositories\Interfaces\CompanyRepositoryInterface;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Shared\Trend\Trend;

class PageController extends Controller
{
    protected $companyRepository;

    public function __construct(CompanyRepositoryInterface $companyRepository) {
        $this->companyRepository = $companyRepository;
    }

    public function dashboard(Request $request)
    {
        $company = $request->attributes->get('company');
        $filters = $this->dashboardFilters($request);

        return view('company.dashboard', [
            'company' => $company,
            'activebranches' => $company->activeBranches,
            'branchId' => $filters['branchId'],
            'selectedRangeParam' => $filters['selectedRangeParam'],
            'startDateParam' => $filters['startDateParam'],
            'endDateParam' => $filters['endDateParam'],
        ]);
    }

    public function dashboardData(Request $request)
    {
        $company = $request->attributes->get('company');
        $filters = $this->dashboardFilters($request);
        $branchId = $filters['branchId'];
        $startDate = $filters['startDate'];
        $endDate = $filters['endDate'];

        $netAmount = $this->companyRepository->getTransactionNetSales($company->id, $startDate, $endDate, $branchId);
        $grossAmount = $this->companyRepository->getTransactionGrossSales($company->id, $startDate, $endDate, $branchId);
        $transactionCount = $this->companyRepository->getTransactionCount($company->id, $startDate, $endDate, $branchId);
        $costAmount = $this->companyRepository->getTransactionCostAmount($company->id, $startDate, $endDate, $branchId);

        $todayStart = Carbon::now()->startOfDay()->format('Y-m-d 00:00:00');
        $todayEnd = Carbon::now()->endOfDay()->format('Y-m-d 23:59:59');
        $todayNetAmount = $this->companyRepository->getTransactionNetSales($company->id, $todayStart, $todayEnd, $branchId);
        $todayGrossAmount = $this->companyRepository->getTransactionGrossSales($company->id, $todayStart, $todayEnd, $branchId);
        $todayTransactionCount = $this->companyRepository->getTransactionCount($company->id, $todayStart, $todayEnd, $branchId);
        $todayCostAmount = $this->companyRepository->getTransactionCostAmount($company->id, $todayStart, $todayEnd, $branchId);

        $transactions = DB::table('transactional_db.transactions')
            ->select(
                DB::raw('DATE_FORMAT(transactions.completed_at, "%Y-%m") as `year_month`'),
                DB::raw('branches.name as branch'),
                DB::raw('SUM(gross_sales) as total_sales')
            )
            ->join('branches', function ($join) use ($company, $branchId) {
                $join->on('transactions.branch_id', '=', 'branches.id')
                     ->where('branches.company_id', '=', $company->id);

                if ($branchId) {
                    $join->where('branches.id', '=', $branchId);
                }
            })
            ->where('transactions.is_complete', true)
            ->whereRaw('NOT (transactions.is_account_receivable = 1 AND transactions.is_account_receivable_redeem = 0)') // CL-062: unpaid charge is not a sale until paid
            ->where('transactions.is_void', false)
            ->whereBetween('transactions.completed_at', [$startDate, $endDate])
            ->groupBy('year_month', 'branch')
            ->orderBy('year_month')
            ->get();

        // Initialize arrays to track totals by department and item
        $departmentSales = [];
        $itemSales = [];
        $finalData = [];
        $branches = [];
        $salesData = [];

        foreach ($transactions as $transaction) {
            $yearMonth = $transaction->year_month;
            $branch = $transaction->branch;

            if (!isset($salesData[$yearMonth])) {
                $salesData[$yearMonth] = ['year_month' => $yearMonth];
            }

            if (!isset($salesData[$yearMonth])) {
                $salesData[$yearMonth] = [];
            }

            if (!isset($salesData[$yearMonth][$branch])) {
                $salesData[$yearMonth][$branch] = 0;
            }

            $salesData[$yearMonth][$branch] += $transaction->total_sales;

            if (!in_array($transaction->branch, $branches)) {
                $branches[] = $transaction->branch;
            }
        }

        $finalData = [];
        foreach ($salesData as $yearMonth => $sales) {
            $row = [$sales['year_month']];

            foreach ($branches as $branch) {
                $row[] = $sales[$branch] ?? 0;
            }

            $finalData[] = $row;
        }

        $orders = DB::table('transactional_db.orders')
            ->select(
                DB::raw('departments.id as department_id'),
                DB::raw('orders.product_id as product_id'),
                DB::raw('departments.name as department_name'),
                DB::raw('products.name as product_name'),
                DB::raw('SUM(orders.qty) as qty')
            )
            ->join('products', 'orders.product_id', '=', 'products.id')
            ->join('departments', 'products.department_id', '=', 'departments.id')
            ->join('branches', function ($join) use ($company, $branchId) {
                $join->on('orders.branch_id', '=', 'branches.id')
                     ->where('branches.company_id', '=', $company->id);

                if ($branchId) {
                    $join->where('branches.id', '=', $branchId);
                }
            })
            ->where('orders.is_completed', true)
            ->where('orders.is_void', false)
            ->whereNotExists(function ($q) { // CL-062: items of an unpaid charge are not sold yet
                $q->from('transactional_db.transactions as ct')->whereColumn('ct.transaction_id', 'orders.transaction_id')
                  ->whereColumn('ct.branch_id', 'orders.branch_id')->whereColumn('ct.pos_machine_id', 'orders.pos_machine_id')
                  ->where('ct.is_account_receivable', 1)->where('ct.is_account_receivable_redeem', 0);
            })
            ->whereBetween('orders.completed_at', [$startDate, $endDate])
            ->groupBy('departments.id', 'products.id')
            ->get();

        $payments = DB::table('transactional_db.transactions')
            ->select(
                DB::raw('payments.payment_type_name as payment_type'),
                DB::raw('count(*) as qty')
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
            ->whereBetween('transactions.completed_at', [$startDate, $endDate])
            ->groupBy('payments.payment_type_name')
            ->get();

        $paymentTypeSales = [];
        foreach ($payments as $payment) {
            $paymentTypeSales[] = [$payment->payment_type, $payment->qty];
        }

        foreach ($orders as $order) {
            if (!isset($departmentSales[$order->department_name])) {
                $departmentSales[$order->department_name] = 0;
            }

            $departmentSales[$order->department_name] += $order->qty;

            if (!isset($itemSales[$order->product_name])) {
                $itemSales[$order->product_name] = 0;
            }
            $itemSales[$order->product_name] += $order->qty;
        }

        arsort($departmentSales);

        // $top20 = array_slice($departmentSales, 0, 20, true);
        $top20 = $departmentSales;

        $total = array_sum($departmentSales);
        $top20Total = array_sum($top20);
        $othersTotal = $total - $top20Total;

        if ($othersTotal > 0) {
            $top20['Others'] = $othersTotal;
        }

        // Prepare data for the view
        $departmentSales = [];
        foreach ($top20 as $item => $value) {
            $departmentSales[] = [$item, $value];
        }

        arsort($itemSales);

        $top20 = array_slice($itemSales, 0, 20, true);

        $total = array_sum($itemSales);
        $top20Total = array_sum($top20);
        $othersTotal = $total - $top20Total;

        // Prepare data for the view
        $itemSales = [];
        foreach ($top20 as $item => $value) {
            $itemSales[] = [$item, $value];
        }

        return response()->json([
            'selectedRange' => $filters['selectedRangeParam'],
            // CL-129: cards are Transactions, Net Sales, Cost, Profit; profit = net sales (what was paid) - cost.
            // It was gross - cost, which counted discounts as profit.
            'rangeTitle' => $filters['selectedRangeParam'] === 'This Month' ? now()->format('F') : $filters['selectedRangeParam'],
            'today' => [
                'transactionCount' => $todayTransactionCount,
                'grossAmount' => number_format($todayGrossAmount, 2),
                'netAmount' => number_format($todayNetAmount, 2),
                'costAmount' => number_format($todayCostAmount, 2),
                'profit' => number_format($todayNetAmount - $todayCostAmount, 2),
            ],
            'range' => [
                'transactionCount' => $transactionCount,
                'grossAmount' => number_format($grossAmount, 2),
                'netAmount' => number_format($netAmount, 2),
                'costAmount' => number_format($costAmount, 2),
                'profit' => number_format($netAmount - $costAmount, 2),
            ],
            'branches' => $branches,
            'salesData' => $this->numericChartRows($finalData),
            'departmentSales' => $this->numericChartRows($departmentSales),
            'itemSales' => $this->numericChartRows($itemSales),
            'paymentTypeSales' => $this->numericChartRows($paymentTypeSales),
        ]);
    }

    private function dashboardFilters(Request $request): array
    {
        $branchId = $request->input('branch_id') ?: null;
        $selectedRangeParam = $request->input('selectedRange', 'This Month'); // CL-129: monthly by default (Hernando)
        $startDateParam = $request->input('startDate');
        $endDateParam = $request->input('endDate');
        $dateParam = $request->input('date_range');

        $startDate = Carbon::now()->startOfMonth()->format('Y-m-d 00:00:00'); // CL-129
        $endDate = Carbon::now()->format('Y-m-d 23:59:59');

        if ($dateParam && str_contains($dateParam, ' - ')) {
            [$rawStart, $rawEnd] = explode(' - ', $dateParam, 2);
            $startDate = Carbon::parse(trim($rawStart))->format('Y-m-d 00:00:00');
            $endDate = Carbon::parse(trim($rawEnd))->format('Y-m-d 23:59:59');
        } elseif ($startDateParam && $endDateParam) {
            $startDate = Carbon::parse($startDateParam)->format('Y-m-d 00:00:00');
            $endDate = Carbon::parse($endDateParam)->format('Y-m-d 23:59:59');
        }

        return [
            'branchId' => $branchId,
            'selectedRangeParam' => $selectedRangeParam,
            'startDateParam' => $startDateParam,
            'endDateParam' => $endDateParam,
            'startDate' => $startDate,
            'endDate' => $endDate,
        ];
    }

    private function numericChartRows(array $rows): array
    {
        return array_map(function ($row) {
            foreach ($row as $index => $value) {
                if ($index === 0) {
                    continue;
                }

                $row[$index] = (float) $value;
            }

            return $row;
        }, $rows);
    }

    public function getDepartmentProducts(Request $request, $companyId)
    {
        $departmentName = $request->input('department');
        $branchId = $request->input('branch_id');
        $startDate = $request->input('startDate'); 
        $endDate = $request->input('endDate');

        $company = Company::findOrFail($companyId);
        $department = Department::where('company_id', $company->id)
            ->where('name', $departmentName)
            ->firstOrFail();

        $orders = DB::table('transactional_db.orders')
            ->select(
                DB::raw('products.name as product_name'),
                DB::raw('SUM(orders.qty) as qty'),
                DB::raw('SUM(vatable_sales) as sales')
            )
            ->join('products', 'orders.product_id', '=', 'products.id')
            ->join('departments', 'products.department_id', '=', 'departments.id')
            ->join('branches', function ($join) use ($company, $branchId) {
                $join->on('orders.branch_id', '=', 'branches.id')
                     ->where('branches.company_id', '=', $company->id);

                if ($branchId) {
                    $join->where('branches.id', '=', $branchId);
                }
            })
            ->where('departments.id', $department->id)
            ->where('orders.is_completed', true)
            ->where('orders.is_void', false)
            ->whereNotExists(function ($q) { // CL-062: items of an unpaid charge are not sold yet
                $q->from('transactional_db.transactions as ct')->whereColumn('ct.transaction_id', 'orders.transaction_id')
                  ->whereColumn('ct.branch_id', 'orders.branch_id')->whereColumn('ct.pos_machine_id', 'orders.pos_machine_id')
                  ->where('ct.is_account_receivable', 1)->where('ct.is_account_receivable_redeem', 0);
            })
            ->whereBetween('orders.completed_at', [$startDate, $endDate])
            ->groupBy('departments.id', 'products.id')
            ->orderBy(DB::raw('SUM(vatable_sales)'), 'desc')
            ->get();
        
        // Calculate total sales for percentage calculation
        $totalSales = $orders->sum('sales');
        
        // Format data for DataTables with percentage calculation
        $totalPercentage = 0;
        $data = $orders->map(function ($product) use ($totalSales, &$totalPercentage) {
            $percentage = $totalSales > 0 ? ($product->sales / $totalSales) * 100 : 0;

            $totalPercentage += $percentage;
            
            return [
                $product->product_name,
                $product->qty,
                number_format($product->sales, 2),
                number_format($percentage, 2) . '%'
            ];
        });

        return response()->json(['data' => $data->toArray()]);
    }
}