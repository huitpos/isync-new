<?php
$rows = DB::connection('transactional_db')->table('transactions')->where('branch_id', 3)->where('is_account_receivable', 1)->orderBy('id')->get();
foreach (App\Support\ChargeLog::lines($rows) as $l) {
    echo "LINE ", $l['charge_no_text'] ?? '-', " ", $l['charged_at'], " ", $l['charge_account']['name'] ?? 'none', " ", $l['amount'], " ", $l['status'],
        $l['void'] ? " void by " . $l['void']['approved_by'] . " reason=" . $l['void']['reason'] : "", "\n";
}
echo "MISSING ", json_encode(App\Support\ChargeLog::missingNumbers(3)), "\n";
echo "FEED ", json_encode(DB::table('branches')->where('company_id', 1)->pluck('huit_feed_from', 'id')), "\n";
$r = Illuminate\Http\Request::create('/api/erp/v1/charges', 'GET', ['branch_id' => 3]);
$r->attributes->set('huit_company_id', 1);
$j = app(App\Http\Controllers\Api\Huit\HuitChargeController::class)->index($r)->getData(true);
echo "API count=", $j['count'], " next=", $j['next_after'], " msg=", $j['message'] ?? '', " first=", json_encode($j['data'][0] ?? null), "\n";
$u = App\Models\User::find(2); auth()->login($u);
$resp = app()->handle(Illuminate\Http\Request::create('/company/' . (App\Models\Company::find(1)->slug ?? '') . '/reports/charge-log?branch_id=3', 'GET'));
echo "PAGE status=", $resp->getStatusCode(), "\n";
