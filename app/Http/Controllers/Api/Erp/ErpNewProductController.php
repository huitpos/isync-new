<?php

namespace App\Http\Controllers\Api\Erp;

use App\Models\Product;
use App\Repositories\Interfaces\ProductRepositoryInterface;
use App\Support\ProductName;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// CL-099: new items approved in the ERP (Hernando Nov 14: nothing reaches the POS without approval).
// The item is created through the same "add new item" step as the back office (same code numbering, same branch
// set-up, same checks: unique name, near-copy block, unique barcode/SKU), so it is an ordinary POS item.
//   GET  /api/erp/v1/catalog    departments, categories, subcategories, units, item types (ids to send)
//   POST /api/erp/v1/products   create one item (write key). Same erp_item_id again = nothing created, code returned.
class ErpNewProductController extends ErpController
{
    public function catalog(Request $request)
    {
        $c = $this->companyId($request);
        $q = fn ($t, $cols) => DB::table($t)->where('company_id', $c)->when(\Illuminate\Support\Facades\Schema::hasColumn($t, 'deleted_at'), fn ($x) => $x->whereNull('deleted_at'))->orderBy('name')->get($cols);
        return $this->ok([
            'departments' => $q('departments', ['id', 'name']),
            'categories' => $q('categories', ['id', 'name', 'department_id']),
            'subcategories' => $q('subcategories', ['id', 'name', 'category_id']),
            'units' => $q('unit_of_measurements', ['id', 'name']),
            'item_types' => $q('item_types', ['id', 'name', 'show_in_cashier']),
        ]);
    }

    public function store(Request $request)
    {
        $c = $this->companyId($request);
        $exists = fn ($t) => function ($attr, $v, $fail) use ($t, $c) {
            if (!DB::table($t)->where('company_id', $c)->where('id', (int) $v)->exists()) $fail("Unknown $attr for this company.");
        };
        $data = $request->validate([
            'erp_item_id' => ['required', 'string', 'max:100'],
            'approved_by' => ['required', 'string', 'max:191'],
            'name' => ['required', 'string', 'max:191'],
            'description' => ['nullable', 'string', 'max:191'],
            'abbreviation' => ['nullable', 'string', 'max:32'],   // short name on receipts; empty = the name, cut to 32
            'department_id' => ['required', 'integer', $exists('departments')],
            'category_id' => ['required', 'integer', $exists('categories')],
            'subcategory_id' => ['required', 'integer', $exists('subcategories')],
            'uom_id' => ['required', 'integer', $exists('unit_of_measurements')],
            'item_type_id' => ['required', 'integer', $exists('item_types')],
            'barcode' => ['nullable', 'string', 'max:191'],
            'sku' => ['nullable', 'string', 'max:191'],
            'part_number' => ['nullable', 'string', 'max:191'],
            'cost' => ['required', 'numeric', 'gte:0'],            // per selling unit, VAT included; 0 = not known yet (first DR sets it)
            'srp' => ['required', 'numeric', 'gt:0'],
            'branch_prices' => ['nullable', 'array'],             // empty = every active branch at the SRP
            'branch_prices.*.branch_id' => ['required', 'integer'],
            'branch_prices.*.price' => ['required', 'numeric', 'gt:0'],
            'vat_exempt' => ['nullable', 'boolean'],               // default false (VATable) - affects BIR receipts
            'discount_exempt' => ['nullable', 'boolean'],
            'below_cost_ok' => ['nullable', 'boolean'],
            'pieces' => ['nullable', 'array', 'max:50'],           // CL-105: a set: its pieces (product_code, qty per set)
            'pieces.*.product_code' => ['required', 'integer'],
            'pieces.*.qty' => ['required', 'numeric', 'gt:0'],
            'pieces.*.main' => ['nullable', 'boolean'],            // CL-110: the main piece takes the remainder of the set cost
        ]);

        $done = Product::where('company_id', $c)->where('erp_item_id', $data['erp_item_id'])->first();
        if ($done) {
            return $this->ok($this->describe($done), 1, ['message' => 'Already created earlier; nothing created again.', 'already_received' => true]);
        }

        $problems = [];
        if (Product::where('company_id', $c)->where('name', $data['name'])->exists()) $problems[] = 'name: an item with this name already exists';
        elseif ($same = ProductName::sameAs($c, $data['name'])) $problems[] = 'name: same item already exists as "' . $same->name . '" (code ' . $same->code . ')';
        foreach (['barcode', 'sku'] as $f) {
            if (!empty($data[$f]) && Product::where('company_id', $c)->where($f, $data[$f])->exists()) $problems[] = "$f: already used by another item";
        }
        if (DB::table('categories')->where('id', $data['category_id'])->value('department_id') != $data['department_id']) $problems[] = 'category_id: not in this department';
        if (DB::table('subcategories')->where('id', $data['subcategory_id'])->value('category_id') != $data['category_id']) $problems[] = 'subcategory_id: not in this category';
        $active = DB::table('branches')->where('company_id', $c)->where('status', 'active')->whereNull('deleted_at')->pluck('id')->map(fn ($i) => (int) $i)->all();
        $prices = collect($data['branch_prices'] ?? [])->keyBy(fn ($p) => (int) $p['branch_id']);
        foreach ($prices->keys() as $b) if (!in_array($b, $active, true)) $problems[] = "branch_prices: branch $b not found or not active";
        $cost = (float) $data['cost'];
        if ($cost > 0 && empty($data['below_cost_ok'])) {
            if ((float) $data['srp'] < $cost) $problems[] = 'srp: below cost (send below_cost_ok=true if intended)';
            foreach ($prices as $b => $p) if ((float) $p['price'] < $cost) $problems[] = "branch_prices: branch $b price below cost";
        }
        $bundled = []; $pieceInfo = [];
        foreach ($data['pieces'] ?? [] as $pc) {
            $piece = Product::where('company_id', $c)->where('code', (int) $pc['product_code'])->first(['id', 'status', 'cost']);
            if (!$piece) { $problems[] = 'pieces: unknown product code ' . $pc['product_code']; continue; }
            if (DB::table('bundle_product')->where('product_id', $piece->id)->exists()) { $problems[] = 'pieces: ' . $pc['product_code'] . ' is itself a set'; continue; }
            if (isset($bundled[$piece->id])) { $problems[] = 'pieces: ' . $pc['product_code'] . ' listed twice'; continue; }
            $bundled[$piece->id] = ['product_id' => $piece->id, 'quantity' => (float) $pc['qty']];
            $pieceInfo[$piece->id] = ['cost' => (float) $piece->cost, 'qty' => (float) $pc['qty'], 'main' => !empty($pc['main'])];
        }
        // CL-110: exactly one main piece; the set cost must leave something for it after the other pieces at their cost
        $mainId = null;
        if ($bundled) {
            $mains = array_keys(array_filter($pieceInfo, fn ($x) => $x['main']));
            if (count($mains) > 1) $problems[] = 'pieces: more than one main piece';
            elseif (count($mains) === 0) $problems[] = 'pieces: mark the main piece (main=true); it takes the rest of the set cost';
            else {
                $mainId = $mains[0];
                $acc = array_sum(array_map(fn ($id, $x) => $id === $mainId ? 0 : max(0, $x['cost']) * $x['qty'], array_keys($pieceInfo), $pieceInfo));
                if ($cost > 0 && $cost - $acc <= 0) $problems[] = 'pieces: set cost ' . round($cost, 2) . ' leaves nothing for the main piece after the other pieces at their current cost (' . round($acc, 2) . ')';
            }
        }
        if ($problems) {
            return response()->json(['success' => false, 'message' => 'Item refused; nothing created.', 'problems' => $problems], 422);
        }

        $tokenUser = \Laravel\Sanctum\PersonalAccessToken::find($request->attributes->get('erp_token_id'))?->tokenable;
        if ($tokenUser) auth()->setUser($tokenUser);
        $abbr = $data['abbreviation'] ?? null;
        $product = DB::transaction(function () use ($data, $c, $active, $prices, $cost, $abbr, $bundled, $mainId) {
            $product = app(ProductRepositoryInterface::class)->create([   // the back office's own "add new item" step
                'company_id' => $c, 'name' => $data['name'], 'description' => $data['description'] ?? $data['name'],
                'abbreviation' => $abbr ?: mb_substr($data['name'], 0, 32),
                'department_id' => $data['department_id'], 'category_id' => $data['category_id'], 'subcategory_id' => $data['subcategory_id'],
                'uom_id' => $data['uom_id'], 'delivery_uom_id' => $data['uom_id'], 'item_type_id' => $data['item_type_id'], 'image' => '',
                'sku' => $data['sku'] ?? null, 'barcode' => $data['barcode'] ?? null, 'part_number' => $data['part_number'] ?? null,
                'srp' => $data['srp'], 'cost' => $cost, 'markup' => 0, 'max_discount' => $data['srp'],
                'with_serial' => false, 'vat_exempt' => (bool) ($data['vat_exempt'] ?? false), 'discount_exempt' => (bool) ($data['discount_exempt'] ?? false),
                'open_price' => false, 'status' => 'active', 'minimum_stock_level' => 0, 'maximum_stock_level' => 0,
            ], array_values($bundled), []);
            if ($mainId) DB::table('bundle_product')->where('product_id', $product->id)->where('included_product_id', $mainId)->update(['is_main' => true]);
            // CL-099b: no barcode sent = the item code becomes the barcode (as on all other items), so the cashier finds it by code
            if (empty($data['barcode']) && !Product::where('company_id', $c)->where('barcode', (string) $product->code)->exists()) $product->barcode = (string) $product->code;
            $product->forceFill(['erp_item_id' => $data['erp_item_id'], 'erp_approved_by' => $data['approved_by'],
                'price_basis_cost' => $cost > 0 ? $cost : null])->save();
            foreach ($active as $b) {
                $product->branches()->syncWithoutDetaching([$b => ['price' => $prices->has($b) ? $prices[$b]['price'] : $data['srp'], 'cost' => $cost, 'markup' => null]]);
            }
            return $product;
        });
        Log::info('ERP new item created', ['company_id' => $c, 'product_id' => $product->id, 'code' => $product->code, 'erp_item_id' => $data['erp_item_id'], 'approved_by' => $data['approved_by']]);
        return $this->ok($this->describe($product->fresh()), 1, ['message' => 'Item created.']);
    }

    // CL-104: reactivate an inactive item after approval in the ERP (POST /api/erp/v1/products/{code}/activate:
    // approved_by, reason). Already active = nothing changed. Cashiers see it again at their next sync.
    public function activate(Request $request, $code)
    {
        $c = $this->companyId($request);
        $data = $request->validate(['approved_by' => ['required', 'string', 'max:191'], 'reason' => ['required', 'string', 'max:500']]);
        $p = Product::where('company_id', $c)->where('code', (int) $code)->first();
        if (!$p) return response()->json(['success' => false, 'message' => 'Unknown product code; nothing changed.'], 404);
        // CL-131: the approver and reason are kept for every request (also when already active) and given back
        $log = fn ($result) => DB::table('erp_activations')->insertGetId(['company_id' => $c, 'product_id' => $p->id, 'approved_by' => $data['approved_by'],
            'reason' => $data['reason'], 'result' => $result, 'token_id' => $request->attributes->get('erp_token_id'), 'created_at' => now(), 'updated_at' => now()]);
        $activation = fn ($id) => (array) DB::table('erp_activations')->where('id', $id)->first(['id', 'approved_by', 'reason', 'result', 'created_at as at']);
        if ($p->status === 'active') {
            return $this->ok($this->describe($p), 1, ['message' => 'Already active; nothing changed.', 'already_active' => true, 'activation' => $activation($log('already_active'))]);
        }
        DB::table('products')->where('id', $p->id)->update(['status' => 'active', 'updated_at' => now()]);
        $id = $log('activated');
        Log::info('ERP reactivated item', ['company_id' => $c, 'product_id' => $p->id, 'code' => $p->code, 'approved_by' => $data['approved_by'], 'reason' => $data['reason']]);
        return $this->ok($this->describe($p->fresh()), 1, ['message' => 'Item reactivated.', 'activation' => $activation($id)]);
    }

    private function describe(Product $p): array
    {
        return [
            'product_code' => (int) $p->code, 'product_id' => (int) $p->id, 'erp_item_id' => $p->erp_item_id, 'name' => $p->name,
            'abbreviation' => $p->abbreviation, 'unit_id' => (int) $p->uom_id, 'srp' => (float) $p->srp, 'cost' => (float) $p->cost,
            'status' => $p->status, 'vat_exempt' => (bool) $p->vat_exempt, 'approved_by' => $p->erp_approved_by, 'created_at' => (string) $p->created_at,
            'set_pieces' => DB::table('bundle_product as b')->join('products as x', 'x.id', '=', 'b.included_product_id')->where('b.product_id', $p->id)
                ->get(['x.code', 'b.quantity', 'b.is_main'])->map(fn ($x) => ['product_code' => (int) $x->code, 'qty' => (float) $x->quantity, 'main' => (bool) $x->is_main])->values(),
            'branches' => DB::table('branch_product')->where('product_id', $p->id)->get(['branch_id', 'price'])
                ->map(fn ($b) => ['branch_id' => (int) $b->branch_id, 'price' => (float) $b->price])->values(),
        ];
    }
}
