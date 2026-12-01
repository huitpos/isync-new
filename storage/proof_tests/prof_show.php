<?php
$u = App\Models\User::find(2); auth()->login($u);
$slug = DB::table('companies')->where('id', 1)->value('slug');
$pid = DB::table('products')->where('code', 90254)->value('id');
foreach (['', '/edit'] as $suffix) {
    DB::flushQueryLog(); DB::enableQueryLog(); DB::connection('transactional_db')->enableQueryLog();
    $m0 = memory_get_usage(); gc_collect_cycles();
    $t = microtime(true);
    $r = app()->handle(Illuminate\Http\Request::create("/$slug/products/$pid$suffix", 'GET'));
    $ql = collect(DB::getQueryLog());
    echo "PAGE $suffix status=", $r->getStatusCode(), " ms=", round((microtime(true)-$t)*1000), " peakMB=", round(memory_get_peak_usage()/1048576), " queries=", $ql->count(), " html KB=", round(strlen($r->getContent())/1024), "\n";
    foreach ($ql->sortByDesc('time')->take(4) as $q) echo "   ", round($q['time']), "ms ", substr($q['query'], 0, 160), "\n";
}
