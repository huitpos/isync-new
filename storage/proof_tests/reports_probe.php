<?php
// Read-only: calls every back-office report for one branch and date range, and sums its main numbers.
$company = App\Models\Company::find(1);
$branch = (int) (getenv('PB') ?: 3); $range = getenv('PR') ?: '11/10/2026 - 11/13/2026';
auth()->login(App\Models\User::find(2));
$c = app(App\Http\Controllers\Company\ReportController::class);
$methods = ['salesInvoicesReport','paymentSummaryReport','salesTransactionReport','voidTransactionsReport','vatSalesReport','xReadingReport','zReadingReport','discountsReport','itemSales','birSalesSummaryReport','birSeniorCitizenSalesReport','birPwdSalesReport','birNaacSalesReport','birSoloParentSalesReport','categorySalesReport','departmentSalesReport','salesReturnReport','subCategorySalesReport','topPerformingProducts','hourlySalesReport','hourlySalesSummaryReport','hourlyTransactionReport','safekeepingReport','monthlySalesSummaryReport','accountReceivables','auditTrail','stockCard'];
$sumf = function ($items) {
    $out = []; $n = 0;
    foreach ($items as $it) {
        $n++; $a = is_array($it) ? $it : (is_object($it) && method_exists($it, 'toArray') ? $it->toArray() : (array) $it);
        foreach ($a as $k => $v) if (is_numeric($v) && preg_match('/gross|net|amount|total|qty|quantity|vat|sales|count|cash|short/i', $k) && !preg_match('/_id$|^id$/', $k)) $out[$k] = ($out[$k] ?? 0) + $v;
    }
    $out = array_filter($out, fn ($v) => abs($v) > 0.0001);
    return "n=$n " . implode(' ', array_map(fn ($k, $v) => "$k=" . round($v, 2), array_keys(array_slice($out, 0, 9, true)), array_slice($out, 0, 9, true)));
};
foreach ($methods as $m) {
    try {
        $r = Illuminate\Http\Request::create('/x', 'GET', ['branch_id' => $branch, 'date_range' => $range, 'selectedRange' => 'Custom']);
        $r->attributes->set('company', $company); app()->instance('request', $r);
        $res = $c->$m($r);
        if (!($res instanceof Illuminate\View\View)) { echo "$m: returns ", get_class($res), "\n"; continue; }
        $parts = [];
        foreach ($res->getData() as $k => $v) {
            if (in_array($k, ['company', 'branches', 'paymentTypes', 'discountTypes', 'filterDiscountTypes'])) continue;
            if ($v instanceof Illuminate\Support\Collection || $v instanceof Illuminate\Pagination\AbstractPaginator || (is_array($v) && $v && is_array(reset($v)) || (is_array($v) && $v && is_object(reset($v)))))
                $parts[] = "[$k] " . $sumf($v instanceof Illuminate\Pagination\AbstractPaginator ? $v->items() : $v);
        }
        echo "$m: ", $parts ? implode(' | ', $parts) : '(no data list - loaded by the page itself)', "\n";
    } catch (\Throwable $e) { echo "$m: ERROR ", substr($e->getMessage(), 0, 150), "\n"; }
}
$tx = DB::connection('transactional_db')->table('transactions')->where('branch_id', $branch)->whereNotNull('receipt_number')->where('receipt_number','!=','')
    ->whereBetween('completed_at', [Carbon\Carbon::parse(explode(' - ', $range)[0])->format('Y-m-d 00:00:00'), Carbon\Carbon::parse(explode(' - ', $range)[1])->format('Y-m-d 23:59:59')]);
echo "TRUTH valid SIs=", (clone $tx)->where('is_void', 0)->count(), " gross=", (clone $tx)->where('is_void', 0)->sum('gross_sales'), " net(VAT incl)=", (clone $tx)->where('is_void', 0)->sum('net_sales'), " vat=", (clone $tx)->where('is_void', 0)->sum('vat_amount'), " | voided=", (clone $tx)->where('is_void', 1)->count(), " gross=", (clone $tx)->where('is_void', 1)->sum('gross_sales'), "\n";
