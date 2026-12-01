<?php
$dev = App\Models\PosDevice::whereHas('machine', fn ($q) => $q->where('id', 6))->first();
$c = app(App\Http\Controllers\Api\MachineController::class);
$fake = now()->subMinutes(12)->format('Y-m-d H:i:s');
$r = $c->serverTime(Illuminate\Http\Request::create('/x', 'GET', ['device_id' => $dev->id, 'device_time' => $fake]));
$m = App\Models\PosMachine::find(6);
echo "server answer: " . json_encode($r->getData(true)['data']) . " | machine 6 offset " . $m->clock_offset_seconds . "s\n";
$c->serverTime(Illuminate\Http\Request::create('/x', 'GET', ['device_id' => $dev->id, 'device_time' => now()->format('Y-m-d H:i:s')]));
echo "after correct time: offset " . App\Models\PosMachine::find(6)->clock_offset_seconds . "s\n";
$t = new App\DataTables\Admin\BranchMachinesDataTable(); 
echo "machine list column: " . strip_tags((new ReflectionMethod($t, 'dataTable'))->invoke($t, App\Models\PosMachine::query()->where('id', 6))->toJson()->getData(true)['data'][0]['app_and_clock'] ?? '?') . "\n";
