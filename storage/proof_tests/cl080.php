<?php
auth()->login(App\Models\User::find(2)); $s = App\Models\Company::find(1)->slug;
$get = function ($name, $q) use ($s) { $u = route($name, ['companySlug' => $s]) . '?' . http_build_query($q);
    $r = app()->handle(Illuminate\Http\Request::create($u, 'GET')); return $r->getStatusCode(); };
foreach ([['3'], ['3 OR 1=1'], ['999'], ['2'], ['']] as [$b]) {
    echo "sub-category branch_id=[$b]: ", $get('company.reports.subcategory-sales-report', ['branch_id' => $b, 'date_range' => '11/10/2026 - 11/13/2026']), "\n";
}
echo "audit trail own machine 6: ", $get('company.reports.audit-trail', ['branch_id' => 3, 'machine_id' => 6]), "  machine 9999: ", $get('company.reports.audit-trail', ['branch_id' => 3, 'machine_id' => 9999]), "  machine '6 or 1': ", $get('company.reports.audit-trail', ['machine_id' => '6 or 1']), "\n";
echo "stock card product 143: ", $get('company.reports.stock-card', ['branch_id' => 3, 'product_id' => 143]), "  product 99999999: ", $get('company.reports.stock-card', ['branch_id' => 3, 'product_id' => 99999999]), "\n";
echo "dashboard All: ", $get('company.dashboard', ['branch_id' => '']), "\n";
$r = app()->handle(Illuminate\Http\Request::create('/' . $s . '/reports/export-custom-users', 'GET')); echo "export-custom-users: ", $r->getStatusCode(), "\n";
// smoke: every company GET page without parameters
$bad = [];
foreach (Route::getRoutes() as $rt) {
    if (!in_array('GET', $rt->methods()) || !str_starts_with((string) $rt->getName(), 'company.')) continue;
    $params = array_diff($rt->parameterNames(), ['companySlug']); if ($params) continue;
    try { $code = app()->handle(Illuminate\Http\Request::create(route($rt->getName(), ['companySlug' => $s]), 'GET'))->getStatusCode(); } catch (\Throwable $e) { $code = 'EXC'; }
    if (!in_array($code, [200, 302])) $bad[] = $rt->getName() . "=$code";
}
echo "SMOKE not-ok: ", implode(', ', $bad) ?: 'none', "\n";
