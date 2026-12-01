<?php

namespace App\Http\Controllers\Api\Erp;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// CL-093: the POS product list, so the ERP can keep the POS product code beside each ERP item.
//   GET /api/erp/v1/products                       all products, 500 per page (?after=<id> for the next page)
//   GET /api/erp/v1/products?changed_since=<time>  only items added or edited since then (new items, renames)
// The code is given by the POS, never changes and is never reused (products are not deleted).
class ErpProductController extends ErpController
{
    public function index(Request $request)
    {
        $request->validate(['changed_since' => ['nullable', 'date'], 'after' => ['nullable', 'integer'], 'branch_id' => ['nullable', 'integer']]);
        $companyId = $this->companyId($request);
        $q = DB::table('products as p')->leftJoin('unit_of_measurements as u', 'u.id', '=', 'p.uom_id')
            ->where('p.company_id', $companyId);
        if ($request->filled('changed_since')) $q->where('p.updated_at', '>=', $request->changed_since);
        if ($request->filled('after')) $q->where('p.id', '>', (int) $request->after);
        if ($request->filled('branch_id')) {
            $q->whereExists(fn ($e) => $e->from('branch_product as bp')->whereColumn('bp.product_id', 'p.id')->where('bp.branch_id', (int) $request->branch_id));
        }
        $rows = $q->orderBy('p.id')->limit(500)
            ->get(['p.id', 'p.code', 'p.name', 'p.uom_id', 'u.name as unit', 'p.barcode', 'p.sku', 'p.status', 'p.srp', 'p.cost', 'p.price_basis_cost', 'p.erp_item_id', 'p.created_at', 'p.updated_at']);
        $branches = DB::table('branch_product')->whereIn('product_id', $rows->pluck('id'))->get(['product_id', 'branch_id', 'price', 'cost', 'stock'])
            ->groupBy('product_id');
        // CL-105: pieces of each set (a set has no stock of its own)
        $pieces = DB::table('bundle_product as b')->join('products as x', 'x.id', '=', 'b.included_product_id')->whereIn('b.product_id', $rows->pluck('id'))
            ->get(['b.product_id', 'x.code', 'b.quantity', 'b.is_main'])->groupBy('product_id');
        $data = $rows->map(fn ($p) => [
            'code' => (int) $p->code, 'product_id' => (int) $p->id, 'name' => $p->name, 'unit' => $p->unit, 'uom_id' => (int) $p->uom_id,
            'erp_item_id' => $p->erp_item_id, 'barcode' => $p->barcode, 'sku' => $p->sku, 'status' => $p->status,
            // CL-094: for the ERP's price check. base_cost = the cost current prices were set on (the price rule compares
            // a DR cost with it); latest_cost = last DR cost per selling unit; branch cost = branch average (stock value only)
            'srp' => (float) $p->srp, 'latest_cost' => (float) $p->cost,
            'base_cost' => (float) ($p->price_basis_cost > 0 ? $p->price_basis_cost : $p->cost),
            'set_pieces' => ($pieces[$p->id] ?? collect())->map(fn ($x) => ['product_code' => (int) $x->code, 'qty' => (float) $x->quantity, 'main' => (bool) $x->is_main])->values(),
            'branch_ids' => ($branches[$p->id] ?? collect())->pluck('branch_id')->map(fn ($b) => (int) $b)->values(),
            'branches' => ($branches[$p->id] ?? collect())->map(fn ($b) => ['branch_id' => (int) $b->branch_id, 'price' => (float) $b->price, 'cost' => (float) $b->cost,
                // CL-114: stock in the item's own unit; a set has none of its own (null) - its pieces carry it
                'stock' => isset($pieces[$p->id]) ? null : (float) $b->stock])->values(),
            'created_at' => (string) $p->created_at, 'updated_at' => (string) $p->updated_at,
        ])->values();
        return $this->ok($data, $data->count(), ['next_after' => $rows->count() === 500 ? $rows->last()->id : null]);
    }

    /**
     * CL-114: stock per branch (GET /api/erp/v1/stock). branch_id (optional), changed_since (items whose stock moved
     * since then - from the stock log), negative=1 (only items below zero), after=<row id> for the next 1000.
     * Sets are not listed (no stock of their own); their pieces are, with in_sets = the set codes they belong to.
     */
    public function stock(Request $request)
    {
        $request->validate(['branch_id' => ['nullable', 'integer'], 'changed_since' => ['nullable', 'date'], 'negative' => ['nullable', 'boolean'], 'after' => ['nullable', 'integer'],
            'status' => ['nullable', 'in:active,inactive'], 'in_stock' => ['nullable', 'boolean'], 'as_of' => ['nullable', 'date', 'before_or_equal:now'], 'product_code' => ['nullable', 'integer']]);
        $c = $this->companyId($request);
        $q = DB::table('branch_product as bp')->join('products as p', 'p.id', '=', 'bp.product_id')->join('branches as b', 'b.id', '=', 'bp.branch_id')
            ->leftJoin('unit_of_measurements as u', 'u.id', '=', 'p.uom_id')
            ->where('p.company_id', $c)->where('b.company_id', $c)
            ->whereNotExists(fn ($e) => $e->from('bundle_product as s')->whereColumn('s.product_id', 'p.id'));
        if ($request->filled('branch_id')) $q->where('bp.branch_id', (int) $request->branch_id);
        if ($request->boolean('negative')) $q->where('bp.stock', '<', 0);
        if ($request->filled('product_code')) $q->where('p.code', (int) $request->product_code); // CL-133
        // CL-131: e.g. status=inactive&in_stock=1 = inactive items still holding stock (count them before reactivating)
        if ($request->filled('status')) $q->where('p.status', $request->status);
        if ($request->boolean('in_stock')) $q->where('bp.stock', '>', 0);
        if ($request->filled('changed_since')) {
            $q->whereExists(fn ($e) => $e->from('product_count_logs as l')->whereColumn('l.product_id', 'bp.product_id')->whereColumn('l.branch_id', 'bp.branch_id')
                ->where('l.created_at', '>=', $request->changed_since));
        }
        if ($request->filled('after')) $q->where('bp.id', '>', (int) $request->after);
        $rows = $q->orderBy('bp.id')->limit(1000)->get(['bp.id', 'bp.branch_id', 'p.id as product_id', 'p.code', 'p.name', 'p.status', 'u.name as unit', 'bp.stock', 'bp.cost']);
        $sets = DB::table('bundle_product as x')->join('products as s', 's.id', '=', 'x.product_id')->whereIn('x.included_product_id', $rows->pluck('product_id')->unique())
            ->get(['x.included_product_id', 's.code'])->groupBy('included_product_id');
        // CL-133 (Q4): as_of=<time> gives the stock at that moment: stock now minus every logged change after it
        $later = [];
        if ($request->filled('as_of') && $rows->isNotEmpty()) {
            foreach (DB::table('product_count_logs')->whereIn('branch_id', $rows->pluck('branch_id')->unique())->whereIn('product_id', $rows->pluck('product_id')->unique())
                ->where('created_at', '>', $request->as_of)->groupBy('branch_id', 'product_id')
                ->select('branch_id', 'product_id', DB::raw('SUM(new_quantity - old_quantity) as moved'))->get() as $m) $later[$m->branch_id][$m->product_id] = (float) $m->moved;
        }
        $data = $rows->map(fn ($r) => [
            'branch_id' => (int) $r->branch_id, 'product_code' => (int) $r->code, 'name' => $r->name, 'status' => $r->status, 'unit' => $r->unit,
            'stock' => $s = round((float) $r->stock - ($later[$r->branch_id][$r->product_id] ?? 0), 4),
            'branch_cost' => (float) $r->cost, 'stock_value' => round($s * (float) $r->cost, 2),
            'in_sets' => ($sets[$r->product_id] ?? collect())->pluck('code')->map(fn ($x) => (int) $x)->values(),
        ])->values();
        return $this->ok($data, $data->count(), ['next_after' => $rows->count() === 1000 ? $rows->last()->id : null, 'as_of' => $request->filled('as_of') ? (string) $request->as_of : now()->toDateTimeString()]);
    }
}
