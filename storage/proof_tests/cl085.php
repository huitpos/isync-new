<?php
auth()->login(App\Models\User::find(2)); $s = App\Models\Company::find(1)->slug;
foreach ([['', 'day'], ['3', 'day'], ['', 'month'], ['', 'year']] as [$b, $g]) {
    $u = route('company.reports.revenue', ['companySlug' => $s]) . '?' . http_build_query(['branch_id' => $b, 'group' => $g, 'date_range' => '11/01/2026 - 11/13/2026', 'csv' => 1]);
    $r = app()->handle(Illuminate\Http\Request::create($u, 'GET'));
    echo "== branch=[$b] per $g: ", $r->getStatusCode(), "\n", $r->getContent();
}
$u = route('company.reports.revenue', ['companySlug' => $s]) . '?date_range=11/01/2026 - 11/13/2026';
echo "PAGE ", app()->handle(Illuminate\Http\Request::create($u, 'GET'))->getStatusCode(), "\n";
