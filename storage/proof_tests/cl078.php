<?php
$call = function ($p) { $r = Illuminate\Http\Request::create('/x', 'GET', $p); $r->attributes->set('huit_company_id', 1);
    $x = app(App\Http\Controllers\Api\Huit\HuitSalesInvoiceController::class)->index($r); return [$x->getStatusCode(), $x->getData(true)]; };
[$s, $j] = $call(['branch_id' => 3]);
echo "API $s count=", $j['count'], " missing=", json_encode($j['missing_si_numbers']), "\n";
foreach ($j['data'] as $d) echo $d['si_number'], " ", $d['invoiced_at'], " net=", $d['net_sales'], " vat=", $d['vat_amount'], " ", $d['status'], " charge=", $d['from_charge']['charge_no_text'] ?? '-', " pay=", json_encode($d['payments']), " void=", json_encode($d['void']), "\n";
[$s, $j] = $call(['branch_id' => 3, 'with_items' => 1]); echo "ITEMS-NO-FILTER $s ", $j['message'] ?? '', "\n";
[$s, $j] = $call(['key' => '3-6-T6', 'with_items' => 1]); echo "ITEMS-KEY $s count=", $j['count'], " lines=", count($j['data'][0]['items'] ?? []), " first=", json_encode($j['data'][0]['items'][0] ?? null), "\n";
[$s, $j] = $call(['branch_id' => 3, 'date_from' => '2026-11-12', 'date_to' => '2026-11-12', 'with_items' => 1]); echo "ITEMS-DAY $s count=", $j['count'], " lines=", collect($j['data'])->sum(fn ($d) => count($d['items'])), "\n";
[$s, $j] = $call(['branch_id' => 2]); echo "H6 count=", $j['count'], " missing=", json_encode($j['missing_si_numbers']), "\n";
echo "CHARGELOG ", json_encode(collect(App\Support\ChargeLog::lines(DB::connection('transactional_db')->table('transactions')->where('branch_id', 3)->where('is_account_receivable', 1)->where('is_void', 1)->get()))->pluck('void.requested_by')), "\n";
auth()->login(App\Models\User::find(2)); $u = route("company.reports.si-log", ["companySlug" => App\Models\Company::find(1)->slug]);
$h = app()->handle(Illuminate\Http\Request::create($u . "?branch_id=3&date_range=11/01/2026 - 11/13/2026", "GET"));
echo "PAGE ", $h->getStatusCode(), " rows=", substr_count($h->getContent(), 'fw-bold">00-'), " gaps=", str_contains($h->getContent(), 'No gaps') ? 'none' : 'warned', "\n";
$c = app()->handle(Illuminate\Http\Request::create($u . "?branch_id=3&date_range=11/01/2026 - 11/13/2026&csv=1", "GET")); echo "CSV ", $c->getStatusCode(), "\n", substr($c->getContent(), 0, 600), "\n";
