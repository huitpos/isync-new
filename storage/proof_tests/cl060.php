<?php
// CL-060 bench test (read-only except a rolled-back limit edit)
use Illuminate\Support\Facades\DB;
$a = DB::table('charge_accounts')->where('name', 'like', 'CUST-001%')->first() ?? DB::table('charge_accounts')->first();
echo "account $a->id branch $a->branch_id limit $a->credit_limit status $a->status\n";
$b = App\Support\ChargeBalance::unpaid([$a->id]);
echo "unpaid: " . $b[$a->id] . "\n";
$r = app(App\Http\Controllers\Api\MiscController::class)->chargeAccountBalance(request(), $a->branch_id, $a->id);
echo "live API: " . json_encode($r->getData(true)['data']) . "\n";
$list = app(App\Http\Controllers\Api\MiscController::class)->chargeAccounts($a->branch_id)->getData(true)['data'];
foreach ($list as $x) echo "list: id {$x['id']} limit {$x['credit_limit']} balance {$x['balance']} at {$x['balance_at']}\n";
Artisan::call('pos:charge-limits'); echo "limit job: " . (trim(Artisan::output()) ?: "nothing over") . "\n";
// admin rule
foreach ([2] as $uid) { $u = App\Models\User::find($uid); echo "user $uid ($u->name) admin: " . (App\Support\ChargeBalance::isAdmin($u) ? 'yes' : 'no') . "\n"; }
$nonAdmin = App\Models\User::all()->first(fn ($u) => !App\Support\ChargeBalance::isAdmin($u));
echo "a non-admin user exists: " . ($nonAdmin ? "yes (id $nonAdmin->id)" : "no") . "\n";
if ($nonAdmin) { auth()->login($nonAdmin); try { $c = app(App\Http\Controllers\Branch\ChargeAccountController::class); $m = new ReflectionMethod($c, 'adminOnly'); $m->setAccessible(true); $m->invoke($c); echo "non-admin: ALLOWED (bad)\n"; } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { echo "non-admin: refused " . $e->getStatusCode() . "\n"; } }
