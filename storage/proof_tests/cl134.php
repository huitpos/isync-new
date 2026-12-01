<?php
// CL-134 test (rolled back): re-activating a cleared machine must hand it the NEW device record and retire the old one.
DB::beginTransaction();
Laravel\Sanctum\Sanctum::actingAs(App\Models\User::find(1));
$m = DB::table('pos_machines')->where('id', 10)->first();             // TST OFFICE CASHIER
$before = DB::table('pos_devices')->where('pos_machine_id', 10)->orderBy('id')->get(['id', 'status']);
echo "before: ", $before->map(fn ($d) => "$d->id:$d->status")->implode(' '), "\n";
$call = function () use ($m) {
    $r = Illuminate\Http\Request::create('/api/activate-machine', 'POST', ['product_key' => $m->product_key, 'serial' => 'TEST-CL134', 'model' => 'test', 'android_id' => 'cl134',
        'manufacturer' => 'test', 'board' => 'test'], [], [], ['HTTP_ACCEPT' => 'application/json']);
    $res = app()->handle($r); return [$res->getStatusCode(), json_decode($res->getContent(), true)];
};
[$s, $j] = $call();
echo "1 while the current device is active: $s ", $j['message'] ?? '', " (expected refusal)\n";
DB::table('pos_devices')->where('pos_machine_id', 10)->update(['status' => 'inactive']);   // as when the app data is cleared and the old one released
[$s, $j] = $call();
$given = $j['data']['device_info']['id'] ?? ($j['data'][0]['device_info']['id'] ?? null);
$after = DB::table('pos_devices')->where('pos_machine_id', 10)->orderBy('id')->get(['id', 'status']);
$newest = $after->last();
echo "2 activation: $s, reply device id ", var_export($given, true), ", newest ", $newest->id, " ", $newest->status, " | after: ", $after->map(fn ($d) => "$d->id:$d->status")->implode(' '), "\n";
echo "   ", ($given == $newest->id && $after->where('status', 'active')->count() === 1) ? "PASS" : "FAIL", "\n";
DB::rollBack();
