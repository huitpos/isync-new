<?php

namespace App\Http\Controllers\Api\Erp;

use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// CL-097: base-cost load (write key). The ERP sends, per item, the cost its current prices were set on, in the POS
// selling unit. Only the base cost changes (the cost the price rule compares a DR with); no selling price changes.
//   POST /api/erp/v1/base-costs  erp_reference, approved_by, dry_run?, lines[]: product_code, base_cost (max 2000 lines;
//                                send more in several loads with different references)
//   dry_run=true: nothing saved, the reply shows what would change.
class ErpBaseCostController extends ErpController
{
    public function store(Request $request)
    {
        $companyId = $this->companyId($request);
        $data = $request->validate([
            'erp_reference' => ['required', 'string', 'max:100'],
            'approved_by' => ['required', 'string', 'max:191'],
            'dry_run' => ['nullable', 'boolean'],
            'lines' => ['required', 'array', 'min:1', 'max:2000'],
            'lines.*.product_code' => ['required', 'integer'],
            'lines.*.base_cost' => ['required', 'numeric', 'gt:0'],
        ]);
        $dry = (bool) ($data['dry_run'] ?? false);
        if (!$dry && ($done = DB::table('erp_base_cost_loads')->where('company_id', $companyId)->where('erp_reference', $data['erp_reference'])->first())) {
            return $this->ok(['id' => $done->id, 'lines' => $done->lines, 'changed' => $done->changed], 1, ['message' => 'Already loaded earlier; nothing changed again.', 'already_received' => true]);
        }
        $lines = collect($data['lines']);
        $dups = $lines->pluck('product_code')->duplicates()->values();
        if ($dups->isNotEmpty()) {
            return response()->json(['success' => false, 'message' => 'Each product may appear only once; nothing changed.', 'duplicate_product_codes' => $dups], 422);
        }
        $products = Product::where('company_id', $companyId)->whereIn('code', $lines->pluck('product_code'))->get(['id', 'code', 'cost', 'price_basis_cost'])->keyBy('code');
        $unknown = $lines->pluck('product_code')->reject(fn ($c) => $products->has((int) $c))->values();
        if ($unknown->isNotEmpty()) {
            return response()->json(['success' => false, 'message' => 'Unknown product_code(s); nothing changed.', 'unknown_product_codes' => $unknown], 422);
        }
        $changes = [];
        foreach ($lines as $l) {
            $p = $products[(int) $l['product_code']];
            $old = (float) $p->price_basis_cost > 0 ? (float) $p->price_basis_cost : (float) $p->cost;
            $new = round((float) $l['base_cost'], 4);
            if (round($old, 4) != $new) $changes[] = ['product_id' => $p->id, 'product_code' => (int) $p->code, 'old_base_cost' => $old, 'new_base_cost' => $new,
                'change_pct' => $old > 0 ? round(($new - $old) / $old * 100, 1) : null];
        }
        if ($dry) {
            return $this->ok(array_map(fn ($c) => array_diff_key($c, ['product_id' => 1]), $changes), count($changes),
                ['message' => 'Dry run: nothing saved. ' . count($changes) . ' of ' . $lines->count() . ' base costs would change.']);
        }
        $id = DB::transaction(function () use ($data, $companyId, $lines, $changes) {
            $id = DB::table('erp_base_cost_loads')->insertGetId(['company_id' => $companyId, 'erp_reference' => $data['erp_reference'],
                'approved_by' => $data['approved_by'], 'lines' => $lines->count(), 'changed' => count($changes), 'created_at' => now(), 'updated_at' => now()]);
            foreach ($changes as $c) {
                DB::table('products')->where('id', $c['product_id'])->update(['price_basis_cost' => $c['new_base_cost']]); // updated_at untouched: machines need nothing
                DB::table('erp_base_cost_load_items')->insert(['erp_base_cost_load_id' => $id, 'product_id' => $c['product_id'],
                    'old_base_cost' => $c['old_base_cost'], 'new_base_cost' => $c['new_base_cost'], 'created_at' => now(), 'updated_at' => now()]);
            }
            return $id;
        });
        Log::info('ERP base-cost load', ['id' => $id, 'company_id' => $companyId, 'lines' => $lines->count(), 'changed' => count($changes)]);
        return $this->ok(array_map(fn ($c) => array_diff_key($c, ['product_id' => 1]), $changes), count($changes),
            ['message' => 'Base costs loaded: ' . count($changes) . ' of ' . $lines->count() . ' changed. No selling price changed.', 'load_id' => $id]);
    }
}
