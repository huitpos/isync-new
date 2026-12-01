<?php
auth()->login(App\Models\User::find(2)); $s = App\Models\Company::find(1)->slug;
$u = route('company.reports.payment-summary-details', ['companySlug' => $s]) . '?' . http_build_query(['payment_type' => 'Cash', 'branch_id' => 3, 'date_range' => '11/12/2026 - 11/13/2026', 'draw' => 1, 'start' => 0, 'length' => 25, 'order' => [['column' => 0, 'dir' => 'asc']]]);
$r = Illuminate\Http\Request::create($u, 'GET'); $r->headers->set('X-Requested-With', 'XMLHttpRequest');
$j = json_decode(app()->handle($r)->getContent(), true);
foreach ($j['data'] ?? [] as $d) echo $d['receipt_number'], " X", $d['x_number'], " handed=", $d['handed_over'], " change=", $d['change'], " kept=", $d['kept'], "\n";
echo "TOTAL kept=", $j['totalAmount'] ?? 'ERR ' . substr(json_encode($j), 0, 200), "\n";
$r = Illuminate\Http\Request::create($u . '&order[0][column]=9&order[0][dir]=desc', 'GET'); $r->headers->set('X-Requested-With', 'XMLHttpRequest'); echo "sort by kept: ", app()->handle($r)->getStatusCode(), "\n";
$q = Illuminate\Http\Request::create('/x', 'GET', ['branch_id' => 3]); $q->attributes->set('huit_company_id', 1);
foreach (app(App\Http\Controllers\Api\Huit\HuitSalesInvoiceController::class)->index($q)->getData(true)['data'] as $d) echo "ERP ", $d['si_number'], " x_key=", $d['x_key'] ?? 'null', " cash_kept=", $d['cash_kept'], "\n";
echo "X keys: ", json_encode(DB::connection('transactional_db')->table('cut_offs')->where('branch_id', 3)->get(['pos_machine_id', 'cut_off_id', 'reading_number'])), "\n";
