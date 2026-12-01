<?php

namespace App\Http\Controllers\Api\Erp;

use App\Models\Branch;
use App\Models\Product;
use App\Repositories\Interfaces\ProductRepositoryInterface;
use App\Services\StockAtTime;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// CL-106: physical counts approved in the ERP. POST /api/erp/v1/counts (write key), GET /api/erp/v1/counts.
// Count-time rule: the count is the stock at counted_at; moves that happened after that time are kept on top.
// Types: opening (first count of a branch, reported apart from shrinkage), full, partial. Items not listed: unchanged.
// All or nothing; same erp_reference again = nothing changed again.
class ErpCountController extends ErpController
{
    public function store(Request $request)
    {
        $companyId = $this->companyId($request);
        $data = $request->validate([
            'erp_reference' => ['required', 'string', 'max:100'],
            'branch_id' => ['required', 'integer'],
            'approved_by' => ['required', 'string', 'max:191'],
            'counted_at' => ['required', 'date', 'before_or_equal:now'],
            'count_type' => ['required', 'in:opening,full,partial'],
            'lines' => ['required', 'array', 'min:1', 'max:20000'],
            'lines.*.product_code' => ['required', 'integer'],
            'lines.*.counted_qty' => ['required', 'numeric', 'gte:0'],
            'lines.*.counted_at' => ['nullable', 'date', 'before_or_equal:now'],
            'lines.*.note' => ['nullable', 'string', 'max:500'],
        ]);
        $done = DB::table('erp_counts')->where('company_id', $companyId)->where('erp_reference', $data['erp_reference'])->first();
        if ($done) {
            return $this->ok($this->describe($done), 1, ['message' => 'Already received earlier; nothing changed again.', 'already_received' => true]);
        }
        $branch = Branch::where('company_id', $companyId)->find($data['branch_id']);
        if (!$branch) return response()->json(['success' => false, 'message' => 'Branch not found for this company; nothing changed.'], 422);

        $lines = collect($data['lines']);
        $problems = [];
        if (($d = $lines->pluck('product_code')->duplicates())->isNotEmpty()) $problems[] = 'product codes listed twice: ' . $d->unique()->implode(', ');
        $products = Product::where('company_id', $companyId)->whereIn('code', $lines->pluck('product_code'))->get()->keyBy('code');
        $sets = DB::table('bundle_product')->whereIn('product_id', $products->pluck('id'))->pluck('product_id')->flip();
        $skip = [];
        foreach ($lines as $n => $l) {
            $p = $products[(int) $l['product_code']] ?? null;
            $w = 'line ' . ($n + 1) . ' (code ' . $l['product_code'] . ')';
            if (!$p) { $problems[] = "$w: unknown product code"; continue; }
            if (!DB::table('branch_product')->where('branch_id', $branch->id)->where('product_id', $p->id)->exists()) { $problems[] = "$w: not set up in this branch"; continue; }
            $isSet = $sets->has($p->id);
            if (($p->status !== 'active' || $isSet) && (float) $l['counted_qty'] > 0) {
                $problems[] = $isSet ? "$w: a set has no stock of its own; count its pieces" : "$w: inactive item; reactivate it first (with approval)";
                continue;
            }
            if ($p->status !== 'active' || $isSet) $skip[$n] = $isSet ? 'set counted 0: a set has no stock of its own' : 'inactive item counted 0: nothing to change';
        }
        if ($problems) {
            return response()->json(['success' => false, 'message' => 'Count refused; nothing changed.', 'problems' => $problems], 422);
        }
        $tokenUser = \Laravel\Sanctum\PersonalAccessToken::find($request->attributes->get('erp_token_id'))?->tokenable;
        if ($tokenUser) auth()->setUser($tokenUser);

        $repo = app(ProductRepositoryInterface::class);
        $id = DB::transaction(function () use ($data, $companyId, $branch, $lines, $products, $skip, $repo) {
            $id = DB::table('erp_counts')->insertGetId([
                'company_id' => $companyId, 'branch_id' => $branch->id, 'erp_reference' => $data['erp_reference'], 'count_type' => $data['count_type'],
                'approved_by' => $data['approved_by'], 'counted_at' => $data['counted_at'], 'lines' => $lines->count(),
                'created_by' => auth()->id(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $more = 0; $less = 0;
            foreach ($lines as $n => $l) {
                $p = $products[(int) $l['product_code']];
                if (isset($skip[$n])) { // CL-106b: skipped lines also come back, with the reason
                    DB::table('erp_count_items')->insert(['erp_count_id' => $id, 'product_id' => $p->id, 'counted_at' => \Carbon\Carbon::parse($l['counted_at'] ?? $data['counted_at'])->format('Y-m-d H:i:s'),
                        'pos_at_count' => 0, 'counted_qty' => 0, 'difference' => 0, 'moves_after' => 0, 'new_stock' => 0, 'result' => 'skipped', 'reason' => $skip[$n],
                        'note' => $l['note'] ?? null, 'created_at' => now(), 'updated_at' => now()]);
                    continue;
                }
                $row = DB::table('branch_product')->where('branch_id', $branch->id)->where('product_id', $p->id)->lockForUpdate()->first(['stock', 'cost']);
                $at = $l['counted_at'] ?? $data['counted_at'];
                $at = \Carbon\Carbon::parse($at)->format('Y-m-d H:i:s');
                $after = round(StockAtTime::movesAfter($branch->id, $p->id, $at), 4);
                $current = (float) ($row->stock ?? 0);
                $posAtCount = round($current - $after, 4);
                $counted = (float) $l['counted_qty'];
                $new = round($counted + $after, 4);
                $diff = round($counted - $posAtCount, 4);
                $cost = (float) ($row->cost ?? 0) > 0 ? (float) $row->cost : (float) $p->cost;
                $value = round($diff * $cost, 4);
                if ($value > 0) $more += $value; else $less += -$value;
                if (round($new, 4) != round($current, 4)) {
                    $repo->updateBranchQuantity($p, $branch, $id, 'erp_counts', $new, null, 'replace');
                }
                DB::table('erp_count_items')->insert([
                    'erp_count_id' => $id, 'product_id' => $p->id, 'counted_at' => $at, 'pos_at_count' => $posAtCount, 'counted_qty' => $counted,
                    'difference' => $diff, 'moves_after' => $after, 'new_stock' => $new, 'unit_cost' => $cost, 'difference_value' => $value,
                    'note' => $l['note'] ?? null, 'result' => round($new, 4) != round($current, 4) ? 'applied' : 'unchanged', 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            DB::table('erp_counts')->where('id', $id)->update(['value_more' => $more, 'value_less' => $less]);
            return $id;
        });
        Log::info('ERP count received', ['erp_count_id' => $id, 'company_id' => $companyId, 'branch_id' => $branch->id, 'type' => $data['count_type'], 'lines' => $lines->count()]);
        return $this->ok($this->describe(DB::table('erp_counts')->find($id)), 1, ['message' => 'Count applied.']);
    }

    public function index(Request $request)
    {
        $q = DB::table('erp_counts')->where('company_id', $this->companyId($request));
        if ($request->filled('erp_reference')) $q->where('erp_reference', $request->erp_reference);
        if ($request->filled('after')) $q->where('id', '>', (int) $request->after);
        $rows = $q->orderBy('id')->limit(20)->get();
        $data = $rows->map(fn ($r) => $this->describe($r))->values();
        return $this->ok($data, $data->count(), ['next_after' => $rows->last()->id ?? $request->input('after')]);
    }

    private function describe($c): array
    {
        $items = DB::table('erp_count_items as i')->join('products as p', 'p.id', '=', 'i.product_id')->where('i.erp_count_id', $c->id)->orderBy('i.id')
            ->get(['p.code', 'p.name', 'i.counted_at', 'i.pos_at_count', 'i.counted_qty', 'i.difference', 'i.moves_after', 'i.new_stock', 'i.unit_cost', 'i.difference_value', 'i.note', 'i.result', 'i.reason']);
        return [
            'id' => (int) $c->id, 'erp_reference' => $c->erp_reference, 'branch_id' => (int) $c->branch_id, 'count_type' => $c->count_type,
            'approved_by' => $c->approved_by, 'counted_at' => $c->counted_at, 'received_at' => (string) $c->created_at,
            'lines' => (int) $c->lines, 'lines_applied' => $items->where('result', 'applied')->count(), 'lines_unchanged' => $items->where('result', 'unchanged')->count(), 'lines_skipped' => $items->where('result', 'skipped')->count(),
            'total_value_more' => round((float) $c->value_more, 2), 'total_value_less' => round((float) $c->value_less, 2),
            'total_value_net' => round((float) $c->value_more - (float) $c->value_less, 2),
            'items' => $items->map(fn ($i) => [
                'product_code' => (int) $i->code, 'name' => $i->name, 'counted_at' => $i->counted_at,
                'pos_stock_at_count' => (float) $i->pos_at_count, 'counted_qty' => (float) $i->counted_qty, 'difference' => (float) $i->difference,
                'moves_after_count' => (float) $i->moves_after, 'new_stock' => (float) $i->new_stock,
                'unit_cost' => (float) $i->unit_cost, 'difference_value' => round((float) $i->difference_value, 2), 'note' => $i->note,
                'result' => $i->result, 'reason' => $i->reason,
            ])->values(),
        ];
    }
}
