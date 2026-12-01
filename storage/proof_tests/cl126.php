<?php
DB::beginTransaction();
$dev = DB::table('pos_devices')->whereIn('pos_machine_id', [4, 5])->orderBy('pos_machine_id')->pluck('id', 'pos_machine_id');
echo "devices ", json_encode($dev), "\n";
$c = app(App\Http\Controllers\Api\MachineSessionController::class);
$call = fn ($m, $d) => json_decode($c->$m(Illuminate\Http\Request::create('/', 'POST', $d))->getContent(), true);
echo "1 cashier on H6 cashier: ", json_encode($call('start', ['device_id' => $dev[4], 'user_id' => 5])['data']), "\n";
echo "2 same cashier on tablet: ", json_encode($call('start', ['device_id' => $dev[5], 'user_id' => 5])['data']), "\n";
echo "3 admin on two machines: ", json_encode($call('start', ['device_id' => $dev[4], 'user_id' => 7])['data']), " / ", json_encode($call('start', ['device_id' => $dev[5], 'user_id' => 7])['data']), "\n";
echo "4 supervisor frees it: ", json_encode($call('start', ['device_id' => $dev[5], 'user_id' => 5, 'override_by' => 'Visor Test2'])['data']), "\n";
echo "5 back on the first machine now: ", json_encode($call('start', ['device_id' => $dev[4], 'user_id' => 5])['data']), "\n";
$call('end', ['device_id' => $dev[4], 'user_id' => 5]);
echo "6 after logout there, tablet: ", json_encode($call('start', ['device_id' => $dev[5], 'user_id' => 5])['data']), "\n";
DB::table('machine_sessions')->where('user_id', 5)->update(['last_seen_at' => now()->subMinutes(4)]);
echo "7 tablet silent 4 min, cashier machine: ", json_encode($call('start', ['device_id' => $dev[4], 'user_id' => 5])['data']), "\n";
DB::rollBack();
