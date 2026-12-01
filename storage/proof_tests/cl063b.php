<?php
use Illuminate\Support\Facades\DB;
$t = DB::connection('transactional_db'); $t->beginTransaction(); DB::beginTransaction();
try {
  $tpl = (array) $t->table('transactions')->where('branch_id', 3)->first(); unset($tpl['id']);
  $now = now();
  $t->table('transactions')->insert(array_merge($tpl, ['transaction_id' => 990009, 'completed_at' => $now->copy()->addHours(3)->format('Y-m-d H:i:s'), 'created_at' => $now, 'updated_at' => $now]));
  Cache::forget('clock_future_6_sale_' . now()->format('Ymd'));
  Artisan::call('pos:clock-audit'); echo trim(Artisan::output()) ?: 'nothing found', "\n";
  echo "machine 6 offset now: " . DB::table('pos_machines')->where('id', 6)->value('clock_offset_seconds') . "\n";
} finally { $t->rollBack(); DB::rollBack(); Cache::forget('clock_future_6_sale_' . now()->format('Ymd')); echo "rolled back, offset " . DB::table('pos_machines')->where('id', 6)->value('clock_offset_seconds') . "\n"; }
