<?php

namespace App\Http\Controllers\Api\Erp;

use App\Support\SalesInvoiceLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// CL-133 (Inventory module, Nov 16 Q1/Q8), read only.
//   GET /api/erp/v1/stock-movements  every stock change, from the POS stock history
//       ?after=<movement id> (next page, 1000 at a time) | changed_since=<time> | branch_id | product_code
//   GET /api/erp/v1/machines         per POS machine: last contact, last item download, last sale received, SI gaps
class ErpMovementController extends ErpController
{
    public const TYPES = [
        'sale_orders' => 'sale', 'sale_orders_revert' => 'sale_void', 'erp_receivings' => 'receiving', 'erp_counts' => 'count',
        'erp_transfer_out' => 'transfer_out', 'erp_transfer_in' => 'transfer_in', 'erp_adjustment' => 'adjustment',
        'erp_repack_out' => 'repack_out', 'erp_repack_in' => 'repack_in', 'purchase_deliveries' => 'receiving_pos',
        'stock_transfer_orders' => 'transfer_out_pos', 'stock_transfer_deliveries' => 'transfer_in_pos',
        'product_physical_counts' => 'count_pos', 'product_disposals' => 'disposal_pos', 'end_of_days' => 'z_reading_old',
        'end_of_days_undo' => 'z_reading_undo', 'stock_reset_data20' => 'proof_reset',
    ];

    public function movements(Request $request)
    {
        $request->validate(['after' => ['nullable', 'integer'], 'changed_since' => ['nullable', 'date'], 'branch_id' => ['nullable', 'integer'],
            'product_code' => ['nullable', 'integer']]);
        $c = $this->companyId($request);
        $q = DB::table('product_count_logs as l')->join('products as p', 'p.id', '=', 'l.product_id')->join('branches as b', 'b.id', '=', 'l.branch_id')
            ->leftJoin('unit_of_measurements as u', 'u.id', '=', 'p.uom_id')
            ->leftJoin('branch_product as bp', fn ($j) => $j->on('bp.product_id', '=', 'l.product_id')->on('bp.branch_id', '=', 'l.branch_id'))
            ->where('p.company_id', $c)->where('b.company_id', $c);
        if ($request->filled('after')) $q->where('l.id', '>', (int) $request->after);
        if ($request->filled('changed_since')) $q->where('l.created_at', '>=', $request->changed_since);
        if ($request->filled('branch_id')) $q->where('l.branch_id', (int) $request->branch_id);
        if ($request->filled('product_code')) $q->where('p.code', (int) $request->product_code);
        $rows = $q->orderBy('l.id')->limit(1000)->get(['l.id', 'l.branch_id', 'l.product_id', 'p.code', 'p.name', 'u.name as unit', 'l.object_type', 'l.object_id',
            'l.pos_machine_id', 'l.old_quantity', 'l.new_quantity', 'l.created_at', 'bp.cost as branch_cost']);

        // references and cost at the time, looked up once per type
        $by = $rows->groupBy('object_type');
        $ids = fn ($t) => ($by[$t] ?? collect())->pluck('object_id')->unique()->values();
        $ref = []; $cost = [];
        foreach (['erp_receivings' => 'erp_receivings', 'erp_counts' => 'erp_counts', 'erp_transfer_out' => 'erp_transfers', 'erp_transfer_in' => 'erp_transfers',
                  'erp_adjustment' => 'erp_adjustments', 'erp_repack_out' => 'erp_adjustments', 'erp_repack_in' => 'erp_adjustments'] as $t => $table) {
            if ($ids($t)->isEmpty()) continue;
            foreach (DB::table($table)->whereIn('id', $ids($t))->get(['id', 'erp_reference']) as $h) $ref[$t][$h->id] = $h->erp_reference;
        }
        if ($ids('erp_receivings')->isNotEmpty()) {
            $codeToId = [];
            foreach (DB::table('erp_receiving_items')->whereIn('erp_receiving_id', $ids('erp_receivings'))->get(['erp_receiving_id', 'product_id', 'cost_per_base_unit', 'unit_cost', 'set_pieces']) as $i) {
                $cost['erp_receivings'][$i->erp_receiving_id][$i->product_id] = $i->cost_per_base_unit ?? $i->unit_cost;
                // a set's pieces carry their own cost in set_pieces (CL-110b)
                foreach ((array) json_decode((string) $i->set_pieces, true) as $sp) {
                    if (!isset($sp['product_code'], $sp['unit_cost'])) continue;
                    $pid = $codeToId[$sp['product_code']] ??= DB::table('products')->where('code', $sp['product_code'])->value('id');
                    if ($pid) $cost['erp_receivings'][$i->erp_receiving_id][$pid] = $sp['unit_cost'];
                }
            }
        }
        foreach (['erp_transfer_out' => ['erp_transfer_items', 'erp_transfer_id'], 'erp_transfer_in' => ['erp_transfer_items', 'erp_transfer_id'],
                  'erp_adjustment' => ['erp_adjustment_items', 'erp_adjustment_id'], 'erp_repack_out' => ['erp_adjustment_items', 'erp_adjustment_id'],
                  'erp_repack_in' => ['erp_adjustment_items', 'erp_adjustment_id'], 'erp_counts' => ['erp_count_items', 'erp_count_id']] as $t => [$table, $fk]) {
            if ($ids($t)->isEmpty()) continue;
            foreach (DB::table($table)->whereIn($fk, $ids($t))->get([$fk, 'product_id', 'unit_cost']) as $i) $cost[$t][$i->$fk][$i->product_id] = $i->unit_cost;
        }
        $saleIds = $ids('sale_orders')->merge($ids('sale_orders_revert'))->unique()->values();
        if ($saleIds->isNotEmpty()) {
            $orders = DB::connection('transactional_db')->table('orders as o')
                ->leftJoin('transactions as t', fn ($j) => $j->on('t.transaction_id', '=', 'o.transaction_id')->on('t.pos_machine_id', '=', 'o.pos_machine_id'))
                ->whereIn('o.id', $saleIds)->get(['o.id', 'o.product_id', 'o.order_id', 'o.transaction_id', 'o.pos_machine_id', 'o.cost', 't.receipt_number']);
            foreach ($orders as $o) {
                $ref['sale'][$o->id] = $o->receipt_number; $cost['sale'][$o->id][$o->product_id] = $o->cost;
                // a set line moves its pieces under the set line's reference: take each piece's own line cost
                foreach (DB::connection('transactional_db')->table('orders')->where('transaction_id', $o->transaction_id)->where('pos_machine_id', $o->pos_machine_id)
                    ->where('bundle_order_id', $o->order_id)->get(['product_id', 'cost']) as $pc) $cost['sale'][$o->id][$pc->product_id] = $pc->cost;
            }
        }

        $data = $rows->map(function ($r) use ($ref, $cost) {
            $t = $r->object_type; $isSale = in_array($t, ['sale_orders', 'sale_orders_revert'], true);
            $reference = $isSale ? ($ref['sale'][$r->object_id] ?? null) : ($ref[$t][$r->object_id] ?? null);
            $unitCost = $isSale ? ($cost['sale'][$r->object_id][$r->product_id] ?? null) : ($cost[$t][$r->object_id][$r->product_id] ?? null);
            $source = $unitCost !== null ? ($isSale ? 'sale line' : 'document') : 'branch cost now';
            if ($unitCost === null) $unitCost = $r->branch_cost;
            $change = round((float) $r->new_quantity - (float) $r->old_quantity, 4);
            return [
                'id' => (int) $r->id, 'branch_id' => (int) $r->branch_id, 'product_code' => (int) $r->code, 'name' => $r->name, 'unit' => $r->unit,
                'type' => self::TYPES[$t] ?? $t, 'change' => $change,
                'stock_before' => round((float) $r->old_quantity, 4), 'stock_after' => round((float) $r->new_quantity, 4),
                'at' => (string) $r->created_at, 'reference' => $reference, 'pos_document_id' => (int) $r->object_id,
                'pos_machine_id' => $r->pos_machine_id ? (int) $r->pos_machine_id : null,
                'unit_cost' => $unitCost !== null ? round((float) $unitCost, 4) : null, 'cost_source' => $source,
                'value' => $unitCost !== null ? round($change * (float) $unitCost, 2) : null,
            ];
        })->values();
        return $this->ok($data, $data->count(), ['next_after' => $rows->count() === 1000 ? (int) $rows->last()->id : null, 'as_of' => now()->toDateTimeString()]);
    }

    public function machines(Request $request)
    {
        $request->validate(['branch_id' => ['nullable', 'integer']]);
        $c = $this->companyId($request);
        $q = DB::table('pos_machines as m')->join('branches as b', 'b.id', '=', 'm.branch_id')->where('b.company_id', $c)->whereNull('m.deleted_at');
        if ($request->filled('branch_id')) $q->where('m.branch_id', (int) $request->branch_id);
        $machines = $q->orderBy('m.branch_id')->orderBy('m.id')->get(['m.id', 'm.name', 'm.branch_id', 'b.name as branch', 'm.machine_number', 'm.type', 'm.status',
            'm.app_version', 'm.last_product_sync_at', 'm.last_product_sync_type', 'm.last_product_sync_items', 'm.clock_offset_seconds']);
        $ids = $machines->pluck('id');
        $seen = DB::table('machine_sessions')->whereIn('pos_machine_id', $ids)->groupBy('pos_machine_id')
            ->select('pos_machine_id', DB::raw('MAX(last_seen_at) as last_seen'))->pluck('last_seen', 'pos_machine_id');
        $open = DB::table('machine_sessions as s')->join('users as u', 'u.id', '=', 's.user_id')->whereIn('s.pos_machine_id', $ids)->whereNull('s.logged_out_at')
            ->where('s.last_seen_at', '>=', now()->subMinutes(3))->get(['s.pos_machine_id', 'u.name'])->groupBy('pos_machine_id');
        $sales = DB::connection('transactional_db')->table('transactions')->whereIn('pos_machine_id', $ids)->groupBy('pos_machine_id')
            ->select('pos_machine_id', DB::raw('MAX(updated_at) as last_received'), DB::raw('MAX(receipt_number) as last_si'))->get()->keyBy('pos_machine_id');
        $gaps = [];
        foreach ($machines->pluck('branch_id')->unique() as $b) $gaps += SalesInvoiceLog::missingNumbers((int) $b);
        $data = $machines->map(fn ($m) => [
            'machine_id' => (int) $m->id, 'name' => $m->name, 'branch_id' => (int) $m->branch_id, 'branch' => $m->branch, 'machine_number' => $m->machine_number,
            'type' => $m->type, 'status' => $m->status, 'app_version' => $m->app_version,
            'last_contact' => isset($seen[$m->id]) ? (string) $seen[$m->id] : null,
            'signed_in_now' => ($open[$m->id] ?? collect())->pluck('name')->values(),
            'last_item_download' => $m->last_product_sync_at ? (string) $m->last_product_sync_at : null, 'last_item_download_type' => $m->last_product_sync_type,
            'last_sale_received' => isset($sales[$m->id]) ? (string) $sales[$m->id]->last_received : null,
            'last_si' => $sales[$m->id]->last_si ?? null,
            'missing_si' => $gaps[$m->id] ?? [],   // numbers skipped in this machine's series: sales not yet uploaded (or lost)
            'clock_offset_seconds' => $m->clock_offset_seconds !== null ? (int) $m->clock_offset_seconds : null,
        ])->values();
        return $this->ok($data, $data->count(), ['as_of' => now()->toDateTimeString()]);
    }
}
