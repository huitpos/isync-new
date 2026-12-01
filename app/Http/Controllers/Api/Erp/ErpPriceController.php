<?php

namespace App\Http\Controllers\Api\Erp;

use App\Models\Branch;
use App\Models\Product;
use App\Services\ErpPricing;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// CL-094: price-only changes agreed in the ERP (no delivery). Needs an ERP key with "write".
//   POST /api/erp/v1/prices   erp_reference, approved_by, reason?, effective_at? (empty = at once),
//                             lines[]: product_code, branch_id, price, basis_cost?, below_cost_ok?
//   GET  /api/erp/v1/prices   ?erp_reference=... or ?after=<id>
// Same erp_reference again = nothing done, first result returned. Any refused line = nothing saved.
class ErpPriceController extends ErpController
{
    public function store(Request $request)
    {
        $companyId = $this->companyId($request);
        $data = $request->validate([
            'erp_reference' => ['required', 'string', 'max:100'],
            'approved_by' => ['required', 'string', 'max:191'],
            'reason' => ['nullable', 'string', 'max:500'],
            'effective_at' => ['nullable', 'date'],
            'lines' => ['required', 'array', 'min:1', 'max:1000'],
            'lines.*.product_code' => ['required', 'integer'],
            'lines.*.branch_id' => ['required', 'integer'],
            'lines.*.price' => ['required', 'numeric', 'gt:0'],
            'lines.*.basis_cost' => ['nullable', 'numeric', 'gt:0'],
            'lines.*.below_cost_ok' => ['nullable', 'boolean'],
        ]);
        $existing = DB::table('erp_price_changes')->where('company_id', $companyId)->where('kind', 'price')->where('erp_reference', $data['erp_reference'])->first();
        if ($existing) {
            return $this->ok($this->describe($existing), 1, ['message' => 'Already received earlier; nothing changed again.', 'already_received' => true]);
        }
        $lines = collect($data['lines']);
        $products = Product::where('company_id', $companyId)->whereIn('code', $lines->pluck('product_code'))->get()->keyBy('code');
        $branchIds = Branch::where('company_id', $companyId)->pluck('id')->map(fn ($i) => (int) $i)->all();
        $problems = [];
        $seen = [];
        foreach ($lines as $n => $l) {
            $p = $products[(int) $l['product_code']] ?? null;
            $where = 'line ' . ($n + 1) . ' (code ' . $l['product_code'] . ', branch ' . $l['branch_id'] . ')';
            if (!$p) { $problems[] = "$where: unknown product code"; continue; }
            if (!in_array((int) $l['branch_id'], $branchIds, true)) { $problems[] = "$where: branch not found"; continue; }
            if (!DB::table('branch_product')->where('branch_id', $l['branch_id'])->where('product_id', $p->id)->exists()) { $problems[] = "$where: product not set up in this branch"; continue; }
            $key = $p->id . '-' . $l['branch_id'];
            if (isset($seen[$key])) { $problems[] = "$where: same product and branch twice"; continue; }
            $seen[$key] = true;
            $floor = ErpPricing::floorCost($p, (int) $l['branch_id']);
            if ((float) $l['price'] < $floor && empty($l['below_cost_ok'])) {
                $problems[] = "$where: price " . $l['price'] . ' is below cost ' . round($floor, 2) . ' (send below_cost_ok=true if intended)';
            }
        }
        if ($problems) {
            return response()->json(['success' => false, 'message' => 'Price change refused; nothing changed.', 'problems' => $problems], 422);
        }
        $tokenUser = \Laravel\Sanctum\PersonalAccessToken::find($request->attributes->get('erp_token_id'))?->tokenable;
        if ($tokenUser) auth()->setUser($tokenUser);

        $later = !empty($data['effective_at']) && \Carbon\Carbon::parse($data['effective_at'])->isFuture();
        $id = DB::transaction(function () use ($data, $companyId, $lines, $products, $later) {
            $id = DB::table('erp_price_changes')->insertGetId([
                'company_id' => $companyId, 'kind' => 'price', 'erp_reference' => $data['erp_reference'],
                'approved_by' => $data['approved_by'], 'reason' => $data['reason'] ?? null,
                'effective_at' => $later ? \Carbon\Carbon::parse($data['effective_at']) : null,
                'status' => 'scheduled', 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($lines as $l) {
                DB::table('erp_price_change_items')->insert([
                    'erp_price_change_id' => $id, 'product_id' => $products[(int) $l['product_code']]->id, 'branch_id' => (int) $l['branch_id'],
                    'price' => $l['price'], 'basis_cost' => $l['basis_cost'] ?? null, 'below_cost_ok' => (bool) ($l['below_cost_ok'] ?? false),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            return $id;
        });
        $raised = $later ? [] : ErpPricing::applyChange($id);
        Log::info('ERP price change received', ['erp_price_change_id' => $id, 'company_id' => $companyId, 'scheduled' => $later]);
        return $this->ok($this->describe(DB::table('erp_price_changes')->find($id), $raised), 1,
            ['message' => $later ? 'Price change scheduled.' : 'Price change applied.']);
    }

    public function index(Request $request)
    {
        $q = DB::table('erp_price_changes')->where('company_id', $this->companyId($request));
        if ($request->filled('erp_reference')) $q->where('erp_reference', $request->erp_reference);
        if ($request->filled('kind')) $q->where('kind', $request->kind);
        if ($request->filled('after')) $q->where('id', '>', (int) $request->after);
        $rows = $q->orderBy('id')->limit(100)->get();
        $data = $rows->map(fn ($r) => $this->describe($r))->values();
        return $this->ok($data, $data->count(), ['next_after' => $rows->last()->id ?? $request->input('after')]);
    }

    public static function describeItems(int $changeId): array
    {
        return DB::table('erp_price_change_items as i')->join('products as p', 'p.id', '=', 'i.product_id')
            ->where('i.erp_price_change_id', $changeId)->orderBy('i.id')
            ->get(['p.code', 'p.name', 'i.branch_id', 'i.price', 'i.basis_cost', 'i.below_cost_ok', 'i.old_price', 'i.calculated_price', 'i.applied_price', 'i.result'])
            ->map(fn ($i) => [
                'product_code' => (int) $i->code, 'name' => $i->name, 'branch_id' => (int) $i->branch_id,
                'agreed_price' => (float) $i->price, 'basis_cost' => $i->basis_cost !== null ? (float) $i->basis_cost : null, 'below_cost_ok' => (bool) $i->below_cost_ok,
                'old_price' => $i->old_price !== null ? (float) $i->old_price : null,
                'calculated_price' => $i->calculated_price !== null ? (float) $i->calculated_price : null,
                'applied_price' => $i->applied_price !== null ? (float) $i->applied_price : null,
                'difference_from_calculated' => ($i->calculated_price !== null && $i->applied_price !== null) ? round((float) $i->applied_price - (float) $i->calculated_price, 2) : null,
                'result' => $i->result,
            ])->values()->all();
    }

    private function describe($c, array $raised = []): array
    {
        $codes = $raised ? Product::whereIn('id', array_keys($raised))->pluck('code', 'id') : collect();
        $other = [];
        foreach ($raised as $pid => $branches) foreach ($branches as $b => [$old, $new]) {
            $other[] = ['product_code' => (int) $codes[$pid], 'branch_id' => $b, 'old_price' => $old, 'new_price' => $new];
        }
        return [
            'id' => (int) $c->id, 'kind' => $c->kind, 'erp_reference' => $c->erp_reference, 'approved_by' => $c->approved_by, 'reason' => $c->reason,
            'effective_at' => $c->effective_at, 'status' => $c->status, 'applied_at' => $c->applied_at, 'received_at' => (string) $c->created_at,
            'lines' => self::describeItems((int) $c->id),
            // branches not in the message that went up because the base cost rose (double increase rule)
            'other_branches_raised' => $other,
        ];
    }
}
