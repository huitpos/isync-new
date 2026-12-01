<?php
$r = Illuminate\Http\Request::create('/x', 'GET', ['branch_id' => 3]); $r->attributes->set('huit_company_id', 1);
$j = app(App\Http\Controllers\Api\Huit\HuitChargeController::class)->index($r)->getData(true);
echo "API count=", $j['count'], " next=", $j['next_after'], "\n";
foreach ($j['data'] as $d) echo ($d['charge_no_text'] ?? '-'), " ", $d['status'], " ", json_encode($d['void']), " changed=", $d['last_changed_at'], "\n";
$r2 = Illuminate\Http\Request::create('/x', 'GET', ['branch_id' => 3, 'after' => $j['next_after']]); $r2->attributes->set('huit_company_id', 1);
echo "AFTER count=", app(App\Http\Controllers\Api\Huit\HuitChargeController::class)->index($r2)->getData(true)['count'], "\n";
auth()->login(App\Models\User::find(2)); $u = route("company.reports.charge-log", ["companySlug" => App\Models\Company::find(1)->slug]);
$h = app()->handle(Illuminate\Http\Request::create($u . "?branch_id=3", "GET"));
echo "PAGE ", $h->getStatusCode(), " requested shown=", substr_count($h->getContent(), "Requested: Hernando"), "\n";
