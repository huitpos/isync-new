<?php
$u = App\Models\User::find(2); auth()->guard('web')->setUser($u);
$co = App\Models\Company::find(1); $b = App\Models\Branch::find(3);
$res = app()->handle(Illuminate\Http\Request::create("/$co->slug/$b->slug/charge-accounts/1", 'GET'));
$t = preg_replace('/\s+/', ' ', strip_tags($res->getContent()));
echo "account page " . $res->getStatusCode() . ": " . (preg_match('/Unpaid charges \(oldest first\)(.{0,260})/', $t, $m) ? trim($m[1]) : substr($t, 0, 200)) . "\n";
