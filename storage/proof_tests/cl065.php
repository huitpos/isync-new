<?php
$u = App\Models\User::find(2); auth()->guard('web')->setUser($u);
$co = App\Models\Company::find(1);
$res = app()->handle(Illuminate\Http\Request::create("/$co->slug/reports/z-stock-check", 'GET', ['branch_id' => 3, 'date_range' => '11/12/2026 - 11/12/2026']));
$txt = preg_replace('/\s+/', ' ', strip_tags($res->getContent()));
echo "page " . $res->getStatusCode() . ": " . (preg_match('/Z date.*?Checked(.{0,160})/', $txt, $m) ? trim($m[1]) : substr($txt, 0, 200)) . "\n";
echo "menu link present: " . (str_contains($res->getContent(), 'Z Stock Check') ? 'yes' : 'no') . "\n";
$n = App\Models\User::all()->first(fn ($x) => !App\Support\ChargeBalance::isAdmin($x));
if ($n) { auth()->guard('web')->setUser($n); $r2 = app()->handle(Illuminate\Http\Request::create("/$co->slug/reports/z-stock-check", 'GET', ['branch_id' => 3])); echo "non-admin: " . $r2->getStatusCode() . "\n"; auth()->guard('web')->setUser($u); }
$s = '2026-11-12 00:00:00'; $e = '2026-11-12 23:59:59';
echo "VAT Excel H2 Nov 12: " . (new App\Exports\VatSalesReportExport(3, $s, $e))->collection()->count() . " sales (was every sale ever)\n";
echo "VAT Excel H2 Nov 11: " . (new App\Exports\VatSalesReportExport(3, '2026-11-11 00:00:00', '2026-11-11 23:59:59'))->collection()->count() . " sales\n";
