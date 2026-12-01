<?php
$u = App\Models\User::find(2); auth()->guard('web')->setUser($u);
$co = App\Models\Company::find(1); $b = App\Models\Branch::find(3);
$p = ['branch_id' => 3, 'date_range' => '11/12/2026 - 11/12/2026', 'selectedRange' => 'Custom', 'startDate' => '2026-11-12', 'endDate' => '2026-11-12'];
$routes = ['sales-invoices-report','payment-summary-report','vat-sales-report','discounts-report','item-sales','top-performing-products','category-sales-report','department-sales-report','sales-return-report','subcategory-sales-report','hourly-sales-report','monthly-sales-summary-report','hourly-transaction-report','sales-transaction-report'];
$bad = 0;
foreach ($routes as $r) {
  $url = "/$co->slug/reports/$r";
  $res = app()->handle(Illuminate\Http\Request::create($url, 'GET', $p));
  $body = $res->getContent();
  $err = (str_contains($body, 'SQLSTATE') || $res->getStatusCode() >= 500);
  if ($err || $res->getStatusCode() != 200) { $bad++; preg_match('/SQLSTATE[^<]{0,200}/', $body, $m); echo "company $r: " . $res->getStatusCode() . " " . ($m[0] ?? '') . "\n"; }
}
foreach (['sales-invoices-report','vat-sales-report','discounts-reports','item-sales','sales-transaction-report'] as $r) {
  $res = app()->handle(Illuminate\Http\Request::create("/$co->slug/$b->slug/reports/$r", 'GET', $p));
  if ($res->getStatusCode() != 200 || str_contains($res->getContent(), 'SQLSTATE')) { $bad++; echo "branch $r: " . $res->getStatusCode() . "\n"; }
}
foreach (["/$co->slug/dashboard-data", "/$co->slug/$b->slug/dashboard-data"] as $url) {
  $res = app()->handle(Illuminate\Http\Request::create($url, 'GET', []));
  if ($res->getStatusCode() != 200 || str_contains($res->getContent(), 'SQLSTATE')) { $bad++; echo "$url: " . $res->getStatusCode() . " " . substr($res->getContent(), 0, 200) . "\n"; }
  else echo "$url ok: " . substr(preg_replace('/\s+/', ' ', $res->getContent()), 0, 300) . "\n";
}
$s = '2026-11-12 00:00:00'; $e = '2026-11-12 23:59:59';
foreach (['VatSalesReportExport','CategorySalesReportExport','DepartmentSalesReportExport','SubCategorySalesReportExport','HourlySalesReportExport','HourlySalesSummaryExport','HourlyTransactionReportExport','MonthlySalesSummaryExport','SalesInvoicesReportExport','SalesReturnReportExport','TopPerformingProductsExport'] as $cls) {
  try { $x = new ("App\\Exports\\$cls")(3, $s, $e);
    $m = method_exists($x, 'collection') ? 'collection' : (method_exists($x, 'array') ? 'array' : (method_exists($x, 'view') ? 'view' : null));
    $out = $m ? $x->$m() : null; if ($out instanceof Illuminate\View\View) $out->render();
    $n = is_countable($out) ? count($out) : ($out instanceof Illuminate\Support\Collection ? $out->count() : '-');
    echo "$cls: ok ($n rows)\n";
  } catch (\Throwable $t) { $bad++; echo "$cls: FAIL " . substr($t->getMessage(), 0, 200) . "\n"; }
}
try { $x = new App\Exports\DiscountsReportExport(3, $s, $e, []); $x->collection(); echo "DiscountsReportExport: ok\n"; } catch (\Throwable $t) { $bad++; echo "Discounts FAIL " . substr($t->getMessage(),0,200) . "\n"; }
echo "problems: $bad\n";
