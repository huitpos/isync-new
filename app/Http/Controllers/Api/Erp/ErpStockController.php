<?php

namespace App\Http\Controllers\Api\Erp;

use App\Models\Branch;
use App\Models\Product;
use App\Services\ErpStock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// CL-107: stock movements approved in the ERP (write key). All or nothing; same erp_reference again = nothing again.
//   POST /transfers/dispatch   erp_reference, from_branch_id|from_branch_name, to_branch_id|to_branch_name, approved_by, dispatched_at,
//                              lines: product_code, qty (+ unit_cost when the sending branch is not on the POS)
//   POST /transfers/receive    erp_reference (of the dispatch), approved_by, received_at, lines: product_code, qty_received
//   POST /stock-adjustments    erp_reference, branch_id, approved_by, happened_at, reason, note, dr_reference, back_order_no,
//                              lines: product_code, qty (out for every reason except "found")
//   POST /repacks              erp_reference, branch_id, approved_by, happened_at, note,
//                              lines: from_code, qty_out, to_code, qty_in (cost of what went out becomes the cost of what came in)
//   GET  /transfers, GET /stock-adjustments
class ErpStockController extends ErpController
{
    public const REASONS = ['supplier_return', 'consignment_return', 'damage', 'disposal', 'internal_use', 'freebie', 'found', 'other'];

    private function asUser(Request $request): void
    {
        $u = \Laravel\Sanctum\PersonalAccessToken::find($request->attributes->get('erp_token_id'))?->tokenable;
        if ($u) auth()->setUser($u);
    }

    private function refuse(string $what, array $problems)
    {
        return response()->json(['success' => false, 'message' => "$what refused; nothing booked.", 'problems' => array_values($problems)], 422);
    }

    /** Resolve product codes and check them for a branch. Returns [products by code, problems]. */
    private function check(int $companyId, array $codes, ?Branch $branch, bool $allowInactive, string $label = 'line'): array
    {
        $products = Product::where('company_id', $companyId)->whereIn('code', $codes)->get()->keyBy('code');
        $sets = DB::table('bundle_product')->whereIn('product_id', $products->pluck('id'))->pluck('product_id')->flip();
        $problems = [];
        foreach (array_count_values(array_map('intval', $codes)) as $code => $n) if ($n > 1) $problems[] = "code $code listed twice";
        foreach ($codes as $i => $code) {
            $p = $products[(int) $code] ?? null; $w = "$label " . ($i + 1) . " (code $code)";
            if (!$p) { $problems[] = "$w: unknown product code"; continue; }
            if ($sets->has($p->id)) { $problems[] = "$w: a set has no stock of its own; send its pieces"; continue; }
            if (!$allowInactive && $p->status !== 'active') { $problems[] = "$w: inactive item; reactivate it first (with approval)"; continue; }
            if ($branch && !DB::table('branch_product')->where('branch_id', $branch->id)->where('product_id', $p->id)->exists()) $problems[] = "$w: not set up in branch {$branch->code}";
        }
        return [$products, $problems];
    }

    public function transferDispatch(Request $request)
    {
        $c = $this->companyId($request);
        $d = $request->validate([
            'erp_reference' => ['required', 'string', 'max:100'], 'approved_by' => ['required', 'string', 'max:191'], 'dispatched_at' => ['required', 'date', 'before_or_equal:now'],
            'from_branch_id' => ['nullable', 'integer', 'required_without:from_branch_name'], 'from_branch_name' => ['nullable', 'string', 'max:191'],
            'to_branch_id' => ['nullable', 'integer', 'required_without:to_branch_name'], 'to_branch_name' => ['nullable', 'string', 'max:191'],
            'lines' => ['required', 'array', 'min:1', 'max:2000'], 'lines.*.product_code' => ['required', 'integer'], 'lines.*.qty' => ['required', 'numeric', 'gt:0'],
            'lines.*.unit_cost' => ['nullable', 'numeric', 'gte:0'],
        ]);
        if ($t = DB::table('erp_transfers')->where('company_id', $c)->where('erp_reference', $d['erp_reference'])->first()) {
            return $this->ok($this->transfer($t), 1, ['message' => 'Already received earlier; nothing booked again.', 'already_received' => true]);
        }
        $problems = [];
        $from = !empty($d['from_branch_id']) ? Branch::where('company_id', $c)->find($d['from_branch_id']) : null;
        $to = !empty($d['to_branch_id']) ? Branch::where('company_id', $c)->find($d['to_branch_id']) : null;
        if (!empty($d['from_branch_id']) && !$from) $problems[] = 'from_branch_id not found';
        if (!empty($d['to_branch_id']) && !$to) $problems[] = 'to_branch_id not found';
        if (!$from && !$to) $problems[] = 'at least one of the two branches must be on the POS';
        if ($from && $to && $from->id === $to->id) $problems[] = 'from and to are the same branch';
        if ($problems) return $this->refuse('Transfer', $problems);
        $lines = collect($d['lines']);
        [$products, $p1] = $this->check($c, $lines->pluck('product_code')->all(), $from, false);
        [, $p2] = $to ? $this->check($c, $lines->pluck('product_code')->all(), $to, false) : [null, []];
        $problems = array_unique(array_merge($p1, $p2));
        if (!$from) foreach ($lines as $i => $l) if (!isset($l['unit_cost'])) $problems[] = 'line ' . ($i + 1) . ': unit_cost needed (the sending branch is not on the POS)';
        if ($problems) return $this->refuse('Transfer', $problems);
        $this->asUser($request);
        $id = DB::transaction(function () use ($c, $d, $from, $to, $lines, $products) {
            $id = DB::table('erp_transfers')->insertGetId([
                'company_id' => $c, 'erp_reference' => $d['erp_reference'], 'from_branch_id' => $from?->id, 'to_branch_id' => $to?->id,
                'from_branch_name' => $d['from_branch_name'] ?? $from?->name, 'to_branch_name' => $d['to_branch_name'] ?? $to?->name,
                'status' => 'dispatched', 'dispatched_at' => $d['dispatched_at'], 'dispatch_approved_by' => $d['approved_by'], 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($lines as $l) {
                $p = $products[(int) $l['product_code']];
                $cost = $from ? ErpStock::cost($p, $from->id) : (float) $l['unit_cost'];
                if ($from) ErpStock::out($p, $from, $id, 'erp_transfer_out', (float) $l['qty']);
                DB::table('erp_transfer_items')->insert(['erp_transfer_id' => $id, 'product_id' => $p->id, 'qty' => $l['qty'], 'unit_cost' => $cost, 'created_at' => now(), 'updated_at' => now()]);
            }
            return $id;
        });
        Log::info('ERP transfer dispatched', ['erp_transfer_id' => $id, 'company_id' => $c]);
        return $this->ok($this->transfer(DB::table('erp_transfers')->find($id)), 1, ['message' => $from ? 'Dispatched: stock taken out of the sending branch.' : 'Dispatch recorded (sending branch not on the POS).']);
    }

    public function transferReceive(Request $request)
    {
        $c = $this->companyId($request);
        $d = $request->validate([
            'erp_reference' => ['required', 'string', 'max:100'], 'approved_by' => ['required', 'string', 'max:191'], 'received_at' => ['required', 'date', 'before_or_equal:now'],
            'lines' => ['present', 'array', 'max:2000'], 'lines.*.product_code' => ['required', 'integer'], 'lines.*.qty_received' => ['required', 'numeric', 'gte:0'],
        ]);
        $t = DB::table('erp_transfers')->where('company_id', $c)->where('erp_reference', $d['erp_reference'])->first();
        if (!$t) return $this->refuse('Transfer receipt', ['no dispatch with this erp_reference; send the dispatch first']);
        if ($t->status === 'received') return $this->ok($this->transfer($t), 1, ['message' => 'Already received earlier; nothing booked again.', 'already_received' => true]);
        $items = DB::table('erp_transfer_items as i')->join('products as p', 'p.id', '=', 'i.product_id')->where('erp_transfer_id', $t->id)->get(['i.id', 'i.product_id', 'i.qty', 'i.unit_cost', 'p.code'])->keyBy('code');
        $problems = [];
        $got = [];
        foreach ($d['lines'] as $i => $l) {
            $code = (int) $l['product_code']; $w = 'line ' . ($i + 1) . " (code $code)";
            if (!$items->has($code)) { $problems[] = "$w: not in this transfer's dispatch"; continue; }
            if (isset($got[$code])) { $problems[] = "$w: listed twice"; continue; }
            if ((float) $l['qty_received'] > (float) $items[$code]->qty) { $problems[] = "$w: more received than dispatched (" . (float) $items[$code]->qty . ')'; continue; }
            $got[$code] = (float) $l['qty_received'];
        }
        if ($problems) return $this->refuse('Transfer receipt', $problems);
        $this->asUser($request);
        $to = $t->to_branch_id ? Branch::find($t->to_branch_id) : null;
        DB::transaction(function () use ($t, $d, $items, $got, $to) {
            foreach ($items as $code => $it) {
                $q = $got[$code] ?? 0.0; // not listed = nothing arrived
                if ($to && $q > 0) ErpStock::in(Product::find($it->product_id), $to, $t->id, 'erp_transfer_in', $q, (float) $it->unit_cost);
                DB::table('erp_transfer_items')->where('id', $it->id)->update(['qty_received' => $q, 'qty_lost' => round((float) $it->qty - $q, 4), 'updated_at' => now()]);
            }
            DB::table('erp_transfers')->where('id', $t->id)->update(['status' => 'received', 'received_at' => $d['received_at'], 'receipt_approved_by' => $d['approved_by'], 'updated_at' => now()]);
        });
        Log::info('ERP transfer received', ['erp_transfer_id' => $t->id]);
        return $this->ok($this->transfer(DB::table('erp_transfers')->find($t->id)), 1, ['message' => $to ? 'Received: stock added to the receiving branch at the sending branch\'s cost.' : 'Receipt recorded (receiving branch not on the POS).']);
    }

    public function adjust(Request $request)
    {
        $c = $this->companyId($request);
        $d = $request->validate([
            'erp_reference' => ['required', 'string', 'max:100'], 'branch_id' => ['required', 'integer'], 'approved_by' => ['required', 'string', 'max:191'],
            'happened_at' => ['required', 'date', 'before_or_equal:now'], 'reason' => ['required', 'in:' . implode(',', self::REASONS)],
            'note' => ['nullable', 'string', 'max:500'], 'dr_reference' => ['nullable', 'string', 'max:100'], 'back_order_no' => ['nullable', 'string', 'max:100'],
            'lines' => ['required', 'array', 'min:1', 'max:2000'], 'lines.*.product_code' => ['required', 'integer'], 'lines.*.qty' => ['required', 'numeric', 'gt:0'],
        ]);
        if ($a = DB::table('erp_adjustments')->where('company_id', $c)->where('erp_reference', $d['erp_reference'])->first()) {
            return $this->ok($this->adjustment($a), 1, ['message' => 'Already received earlier; nothing booked again.', 'already_received' => true]);
        }
        $branch = Branch::where('company_id', $c)->find($d['branch_id']);
        if (!$branch) return $this->refuse('Stock adjustment', ['branch not found']);
        $lines = collect($d['lines']);
        $in = $d['reason'] === 'found';
        [$products, $problems] = $this->check($c, $lines->pluck('product_code')->all(), $branch, !$in); // stock out of an inactive item is allowed (e.g. returning it)
        if ($problems) return $this->refuse('Stock adjustment', $problems);
        $this->asUser($request);
        $id = DB::transaction(function () use ($c, $d, $branch, $lines, $products, $in) {
            $id = DB::table('erp_adjustments')->insertGetId([
                'company_id' => $c, 'branch_id' => $branch->id, 'erp_reference' => $d['erp_reference'], 'kind' => 'adjustment', 'reason' => $d['reason'],
                'approved_by' => $d['approved_by'], 'happened_at' => $d['happened_at'], 'note' => $d['note'] ?? null, 'dr_reference' => $d['dr_reference'] ?? null,
                'back_order_no' => $d['back_order_no'] ?? null, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $value = 0;
            foreach ($lines as $l) {
                $p = $products[(int) $l['product_code']]; $q = (float) $l['qty']; $cost = ErpStock::cost($p, $branch->id);
                $r = $in ? ErpStock::in($p, $branch, $id, 'erp_adjustment', $q, 0) : ErpStock::out($p, $branch, $id, 'erp_adjustment', $q);
                $value += $q * $cost * ($in ? 1 : -1);
                DB::table('erp_adjustment_items')->insert(['erp_adjustment_id' => $id, 'product_id' => $p->id, 'qty' => $in ? $q : -$q, 'unit_cost' => $cost,
                    'stock_before' => $r[0] ?? null, 'stock_after' => $r[1] ?? null, 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('erp_adjustments')->where('id', $id)->update(['value' => round($value, 4)]);
            return $id;
        });
        Log::info('ERP stock adjustment', ['erp_adjustment_id' => $id, 'company_id' => $c, 'reason' => $d['reason']]);
        return $this->ok($this->adjustment(DB::table('erp_adjustments')->find($id)), 1, ['message' => 'Stock adjustment booked.']);
    }

    public function repack(Request $request)
    {
        $c = $this->companyId($request);
        $d = $request->validate([
            'erp_reference' => ['required', 'string', 'max:100'], 'branch_id' => ['required', 'integer'], 'approved_by' => ['required', 'string', 'max:191'],
            'happened_at' => ['required', 'date', 'before_or_equal:now'], 'note' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:1', 'max:500'], 'lines.*.from_code' => ['required', 'integer'], 'lines.*.qty_out' => ['required', 'numeric', 'gt:0'],
            'lines.*.to_code' => ['required', 'integer'], 'lines.*.qty_in' => ['required', 'numeric', 'gt:0'],
        ]);
        if ($a = DB::table('erp_adjustments')->where('company_id', $c)->where('erp_reference', $d['erp_reference'])->first()) {
            return $this->ok($this->adjustment($a), 1, ['message' => 'Already received earlier; nothing booked again.', 'already_received' => true]);
        }
        $branch = Branch::where('company_id', $c)->find($d['branch_id']);
        if (!$branch) return $this->refuse('Repack', ['branch not found']);
        $lines = collect($d['lines']);
        [$outs, $p1] = $this->check($c, $lines->pluck('from_code')->all(), $branch, true, 'from');
        [$ins, $p2] = $this->check($c, $lines->pluck('to_code')->all(), $branch, false, 'to');
        $problems = array_merge($p1, $p2);
        foreach ($lines as $i => $l) if ((int) $l['from_code'] === (int) $l['to_code']) $problems[] = 'line ' . ($i + 1) . ': from and to are the same item';
        if ($problems) return $this->refuse('Repack', $problems);
        $this->asUser($request);
        $id = DB::transaction(function () use ($c, $d, $branch, $lines, $outs, $ins) {
            $id = DB::table('erp_adjustments')->insertGetId([
                'company_id' => $c, 'branch_id' => $branch->id, 'erp_reference' => $d['erp_reference'], 'kind' => 'repack', 'reason' => 'repack',
                'approved_by' => $d['approved_by'], 'happened_at' => $d['happened_at'], 'note' => $d['note'] ?? null, 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($lines->values() as $n => $l) {
                $from = $outs[(int) $l['from_code']]; $to = $ins[(int) $l['to_code']];
                $qo = (float) $l['qty_out']; $qi = (float) $l['qty_in'];
                $fromCost = ErpStock::cost($from, $branch->id);
                $toCost = round($qo * $fromCost / $qi, 4); // value out = value in
                $o = ErpStock::out($from, $branch, $id, 'erp_repack_out', $qo);
                $i = ErpStock::in($to, $branch, $id, 'erp_repack_in', $qi, $toCost);
                DB::table('erp_adjustment_items')->insert([
                    ['erp_adjustment_id' => $id, 'product_id' => $from->id, 'qty' => -$qo, 'unit_cost' => $fromCost, 'stock_before' => $o[0] ?? null, 'stock_after' => $o[1] ?? null, 'pair' => $n + 1, 'created_at' => now(), 'updated_at' => now()],
                    ['erp_adjustment_id' => $id, 'product_id' => $to->id, 'qty' => $qi, 'unit_cost' => $toCost, 'stock_before' => $i[0] ?? null, 'stock_after' => $i[1] ?? null, 'pair' => $n + 1, 'created_at' => now(), 'updated_at' => now()],
                ]);
            }
            return $id;
        });
        Log::info('ERP repack', ['erp_adjustment_id' => $id, 'company_id' => $c]);
        return $this->ok($this->adjustment(DB::table('erp_adjustments')->find($id)), 1, ['message' => 'Repack booked.']);
    }

    public function transfers(Request $request)
    {
        $q = DB::table('erp_transfers')->where('company_id', $this->companyId($request));
        if ($request->filled('erp_reference')) $q->where('erp_reference', $request->erp_reference);
        if ($request->filled('status')) $q->where('status', $request->status);
        if ($request->filled('after')) $q->where('id', '>', (int) $request->after);
        $rows = $q->orderBy('id')->limit(100)->get();
        return $this->ok($rows->map(fn ($t) => $this->transfer($t))->values(), $rows->count(), ['next_after' => $rows->last()->id ?? $request->input('after')]);
    }

    public function adjustments(Request $request)
    {
        $q = DB::table('erp_adjustments')->where('company_id', $this->companyId($request));
        if ($request->filled('erp_reference')) $q->where('erp_reference', $request->erp_reference);
        if ($request->filled('after')) $q->where('id', '>', (int) $request->after);
        $rows = $q->orderBy('id')->limit(100)->get();
        return $this->ok($rows->map(fn ($a) => $this->adjustment($a))->values(), $rows->count(), ['next_after' => $rows->last()->id ?? $request->input('after')]);
    }

    private function transfer($t): array
    {
        $items = DB::table('erp_transfer_items as i')->join('products as p', 'p.id', '=', 'i.product_id')->where('erp_transfer_id', $t->id)->orderBy('i.id')
            ->get(['p.code', 'p.name', 'i.qty', 'i.unit_cost', 'i.qty_received', 'i.qty_lost']);
        return ['id' => (int) $t->id, 'erp_reference' => $t->erp_reference, 'status' => $t->status,
            'from_branch_id' => $t->from_branch_id ? (int) $t->from_branch_id : null, 'from_branch_name' => $t->from_branch_name,
            'to_branch_id' => $t->to_branch_id ? (int) $t->to_branch_id : null, 'to_branch_name' => $t->to_branch_name,
            'dispatched_at' => $t->dispatched_at, 'dispatch_approved_by' => $t->dispatch_approved_by, 'received_at' => $t->received_at, 'receipt_approved_by' => $t->receipt_approved_by,
            'lines' => $items->map(fn ($i) => ['product_code' => (int) $i->code, 'name' => $i->name, 'qty' => (float) $i->qty, 'unit_cost' => (float) $i->unit_cost,
                'qty_received' => $i->qty_received !== null ? (float) $i->qty_received : null, 'lost_in_transfer' => $i->qty_lost !== null ? (float) $i->qty_lost : null])->values()];
    }

    private function adjustment($a): array
    {
        $items = DB::table('erp_adjustment_items as i')->join('products as p', 'p.id', '=', 'i.product_id')->where('erp_adjustment_id', $a->id)->orderBy('i.id')
            ->get(['p.code', 'p.name', 'i.qty', 'i.unit_cost', 'i.stock_before', 'i.stock_after', 'i.pair']);
        return ['id' => (int) $a->id, 'erp_reference' => $a->erp_reference, 'kind' => $a->kind, 'reason' => $a->reason, 'branch_id' => (int) $a->branch_id,
            'approved_by' => $a->approved_by, 'happened_at' => $a->happened_at, 'note' => $a->note, 'dr_reference' => $a->dr_reference, 'back_order_no' => $a->back_order_no,
            'value' => round((float) $a->value, 2),
            'lines' => $items->map(fn ($i) => ['product_code' => (int) $i->code, 'name' => $i->name, 'qty' => (float) $i->qty, 'unit_cost' => (float) $i->unit_cost,
                'stock_before' => $i->stock_before !== null ? (float) $i->stock_before : null, 'stock_after' => $i->stock_after !== null ? (float) $i->stock_after : null,
                'repack_pair' => $i->pair ? (int) $i->pair : null])->values()];
    }
}
