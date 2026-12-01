<?php
// CL-096 key names - rolled back.
DB::beginTransaction();
auth()->login(App\Models\User::find(2));
$h = fn ($r) => app()->handle($r);
$keys = DB::table('personal_access_tokens')->where('name', 'huit')->get(['id', 'abilities', 'huit_label']);
echo "existing keys: ", $keys->count(), " ", json_encode($keys->map(fn ($k) => [$k->id, $k->abilities])), "\n";
$u = route('company.huit-api.index', ['companySlug' => 'huit-proof']);
$r = $h(Illuminate\Http\Request::create($u, 'GET')); echo "PAGE ", $r->getStatusCode(), " name field=", str_contains($r->getContent(), 'Key name (which ERP module') ? 'yes' : 'no', "\n";
$req = Illuminate\Http\Request::create(route('company.huit-api.store', ['companySlug' => 'huit-proof']), 'POST', ['write' => 1, 'huit_label' => 'Test label']);
$req->setLaravelSession(app('session.store')); app('session.store')->put('_token', 'x'); $req->merge(['_token' => 'x']);
$r = $h($req); $new = DB::table('personal_access_tokens')->where('name', 'huit')->orderByDesc('id')->first(['id', 'huit_label', 'abilities', 'expires_at']);
echo "CREATE ", $r->getStatusCode(), " newest key label=", $new->huit_label, " abilities=", $new->abilities, " expires=", substr($new->expires_at, 0, 10), "\n";
$req = Illuminate\Http\Request::create(route('company.huit-api.label', ['companySlug' => 'huit-proof', 'key' => $new->id]), 'POST', ['huit_label' => 'Renamed', '_token' => 'x']);
$req->setLaravelSession(app('session.store')); $r = $h($req);
echo "RENAME ", $r->getStatusCode(), " label=", DB::table('personal_access_tokens')->where('id', $new->id)->value('huit_label'), "\n";
$plain = App\Models\User::where('email', 'huit-api-company-1@integration.invalid')->first()->createToken('huit', ['huit:read']); $plain->accessToken->forceFill(['huit_label' => 'Ping test'])->save();
auth()->logout();
$r = $h(Illuminate\Http\Request::create('/api/erp/v1/ping', 'GET', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $plain->plainTextToken, 'HTTP_ACCEPT' => 'application/json']));
echo "PING ", $r->getStatusCode(), " key_name=", json_decode($r->getContent(), true)['data']['key_name'] ?? 'missing', "\n";
DB::rollBack(); echo "rolled back; keys now ", DB::table('personal_access_tokens')->where('name', 'huit')->count(), "\n";
