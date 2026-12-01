<?php

namespace App\Http\Controllers\Api\Erp;

use App\Models\Branch;
use App\Models\Product;
use App\Services\DeliveryPosting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// CL-091: receivings approved in the ERP, sent to the POS. Needs an ERP key with "write" ticked.
//   POST /api/erp/v1/receivings   book one approved receiving (stock up, branch cost = weighted average,
//                                 prices up by the same % when cost rose - Hernando's receiving rule, as in the POS)
//   GET  /api/erp/v1/receivings   what the POS booked (?erp_reference=... or ?after=<id> paging)
// Sending the same erp_reference again books nothing and returns the first result (safe to retry).
// Big cost jumps are accepted (Hernando Nov 14: the ERP flags unusual price spikes itself).
class ErpReceivingController extends ErpController
{
    public function store(Request $request)
    {
        $companyId = $this->companyId($request);
        $data = $request->validate([
            'erp_reference' => ['required', 'string', 'max:100'],
            'branch_id' => ['required', 'integer'],
            'supplier_name' => ['nullable', 'string', 'max:191'],
            'supplier_invoice' => ['nullable', 'string', 'max:191'],
            'delivery_number' => ['nullable', 'string', 'max:191'],
            'received_on' => ['nullable', 'date'],
            'approved_by' => ['required', 'string', 'max:191'],
            'remarks' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:1', 'max:500'],
            // CL-093: identify each item by the POS product code (from GET /products); product_id still accepted
            'lines.*.product_code' => ['required_without:lines.*.product_id', 'nullable', 'integer'],
            'lines.*.product_id' => ['required_without:lines.*.product_code', 'nullable', 'integer'],
            'lines.*.uom_id' => ['nullable', 'integer'],
            'lines.*.qty' => ['required', 'numeric', 'gt:0'],
            'lines.*.unit_cost' => ['required', 'numeric', 'gte:0'],
            'lines.*.basis_cost' => ['nullable', 'numeric', 'gt:0'], // CL-095: paid unit cost prices were agreed on (same unit as unit_cost)
            // CL-094 option A: prices agreed in the ERP travel with the receiving
            'price_approved_by' => ['nullable', 'string', 'max:191'],
            'consignment' => ['nullable', 'boolean'], // CL-107: supplier's goods until sold
            'lines.*.prices' => ['nullable', 'array', 'max:50'],
            'lines.*.prices.*.branch_id' => ['required', 'integer'],
            'lines.*.prices.*.price' => ['required', 'numeric', 'gt:0'],
            'lines.*.prices.*.below_cost_ok' => ['nullable', 'boolean'],
            'lines.*.below_cost_ok' => ['nullable', 'boolean'], // CL-100: accept branches left below the new cost on purpose
        ]);

        $existing = DB::table('erp_receivings')->where('company_id', $companyId)->where('erp_reference', $data['erp_reference'])->first();
        if ($existing) {
            return $this->ok($this->describe($existing), 1, ['message' => 'Already received earlier; nothing booked again.', 'already_received' => true]);
        }

        $branch = Branch::where('company_id', $companyId)->find((int) $data['branch_id']);
        if (!$branch) {
            return response()->json(['success' => false, 'message' => 'Branch not found for this company.'], 422);
        }
        // CL-093: product codes -> POS product ids
        $codes = collect($data['lines'])->pluck('product_code')->filter(fn ($c) => $c !== null)->map(fn ($c) => (int) $c);
        $byCode = $codes->isEmpty() ? collect() : Product::where('company_id', $companyId)->whereIn('code', $codes)->pluck('id', 'code');
        $unknownCodes = $codes->reject(fn ($c) => $byCode->has($c))->values();
        if ($unknownCodes->isNotEmpty()) {
            return response()->json(['success' => false, 'message' => 'Unknown product_code(s) for this company; nothing booked.', 'unknown_product_codes' => $unknownCodes], 422);
        }
        foreach ($data['lines'] as $k => $l) {
            if (isset($l['product_code'])) $data['lines'][$k]['product_id'] = (int) $byCode[(int) $l['product_code']];
        }
        $productIds = collect($data['lines'])->pluck('product_id')->map(fn ($i) => (int) $i);
        if ($productIds->duplicates()->isNotEmpty()) {
            return response()->json(['success' => false, 'message' => 'Each product may appear only once per receiving (add the quantities together).',
                'duplicate_product_ids' => $productIds->duplicates()->values()], 422);
        }
        $products = Product::where('company_id', $companyId)->whereIn('id', $productIds)->get()->keyBy('id');
        $missing = $productIds->reject(fn ($i) => $products->has($i))->values();
        if ($missing->isNotEmpty()) {
            return response()->json(['success' => false, 'message' => 'Unknown product_id(s) for this company; nothing booked.', 'unknown_product_ids' => $missing], 422);
        }
        $notInBranch = $productIds->reject(fn ($i) => DB::table('branch_product')->where('branch_id', $branch->id)->where('product_id', $i)->exists())->values();
        if ($notInBranch->isNotEmpty()) {
            return response()->json(['success' => false, 'message' => 'Product(s) not set up in this branch; nothing booked.', 'product_ids_not_in_branch' => $notInBranch], 422);
        }
        // CL-105: a set is booked as its pieces; a piece may not also come in another line (set or single) of the same receiving
        $overlap = \App\Services\DeliveryPosting::overlaps($productIds->all());
        if ($overlap) {
            $codes = Product::whereIn('id', $overlap)->pluck('code')->map(fn ($c) => (int) $c)->values();
            return response()->json(['success' => false, 'message' => 'An item comes in twice once sets are opened into their pieces (a set and its piece, or two sets sharing a piece). Combine them into one line per piece; nothing booked.', 'overlapping_product_codes' => $codes], 422);
        }
        // CL-104: inactive items are refused; the ERP reactivates them first (POST /products/{code}/activate, with approval)
        $inactive = $products->filter(fn ($p) => $p->status !== 'active')->map(fn ($p) => (int) $p->code)->values();
        if ($inactive->isNotEmpty()) {
            return response()->json(['success' => false, 'message' => 'Inactive item(s); reactivate them first (with approval). Nothing booked.', 'inactive_product_codes' => $inactive], 422);
        }

        // CL-094: check the agreed prices before anything is booked (any problem = nothing booked)
        $repo = app(\App\Repositories\Interfaces\ProductRepositoryInterface::class);
        $companyBranches = Branch::where('company_id', $companyId)->pluck('id')->map(fn ($i) => (int) $i)->all();
        $problems = [];
        foreach (array_values($data['lines']) as $n => $l) {
            if (empty($l['prices'])) continue;
            $product = $products[(int) $l['product_id']];
            $uom = isset($l['uom_id']) ? (int) $l['uom_id'] : (int) $product->uom_id;
            $perUnit = $repo->convertQuantity($product, 1, $uom);
            $where = 'line ' . ($n + 1) . ' (code ' . $product->code . ')';
            if ($perUnit === null || $perUnit <= 0) { $problems[] = "$where: no unit conversion for this unit, prices cannot be checked"; continue; }
            $unitCost = max((float) $l['unit_cost'], (float) ($l['basis_cost'] ?? 0)) / $perUnit; // CL-095: never below the paid cost
            $seenB = [];
            foreach ($l['prices'] as $pr) {
                $b = (int) $pr['branch_id'];
                if (!in_array($b, $companyBranches, true)) { $problems[] = "$where branch $b: branch not found"; continue; }
                if (!DB::table('branch_product')->where('branch_id', $b)->where('product_id', $product->id)->exists()) { $problems[] = "$where branch $b: product not set up in this branch"; continue; }
                if (isset($seenB[$b])) { $problems[] = "$where branch $b: branch listed twice"; continue; }
                $seenB[$b] = true;
                if ((float) $pr['price'] < $unitCost && empty($pr['below_cost_ok'])) {
                    $problems[] = "$where branch $b: price " . $pr['price'] . ' is below the cost ' . round($unitCost, 2) . ' per selling unit (send below_cost_ok=true if intended)';
                }
            }
        }
        // CL-100: never leave a branch selling below the new paid cost (Hernando: selling at or below cost is never
        // acceptable). Work out each branch's price after this line (price rule, or the agreed price) before booking.
        foreach (array_values($data['lines']) as $n => $l) {
            if (!empty($l['below_cost_ok'])) continue;
            $product = $products[(int) $l['product_id']];
            $uom = isset($l['uom_id']) ? (int) $l['uom_id'] : (int) $product->uom_id;
            $perUnit = $repo->convertQuantity($product, 1, $uom);
            if ($perUnit === null || $perUnit <= 0) continue; // no conversion: cost is not applied either (result no_unit_conversion)
            $paid = max((float) $l['unit_cost'], (float) ($l['basis_cost'] ?? 0)) / $perUnit;
            if ($paid <= 0) continue; // free item: no price question
            $basis = (float) $product->price_basis_cost > 0 ? (float) $product->price_basis_cost : (float) $product->cost;
            $rises = $basis > 0 && $paid > $basis && !\App\Services\ErpPricing::scheduledCovers($product->id, $paid);
            $agreed = collect($l['prices'] ?? [])->keyBy(fn ($p) => (int) $p['branch_id']);
            $low = [];
            foreach (DB::table('branch_product')->where('product_id', $product->id)->where('price', '>', 0)->get(['branch_id', 'price']) as $row) {
                if ($agreed->has((int) $row->branch_id)) continue; // agreed prices were checked above
                $after = $rises ? ceil(round($row->price * ($paid / $basis), 4)) : (float) $row->price;
                if ($after < $paid) $low[] = 'branch ' . $row->branch_id . ' would sell at ' . $after;
            }
            if ($low) {
                $problems[] = 'line ' . ($n + 1) . ' (code ' . $product->code . '): new cost ' . round($paid, 2) . ' per selling unit is above the selling price - ' . implode(', ', $low)
                    . '. Send agreed prices for these branches, or below_cost_ok=true on the line if intended.';
            }
        }
        // CL-110: a set's cost must leave something for its main piece after the other pieces at their current cost
        foreach (array_values($data['lines']) as $n => $l) {
            $product = $products[(int) $l['product_id']];
            $uom = isset($l['uom_id']) ? (int) $l['uom_id'] : (int) $product->uom_id;
            if ($e = DeliveryPosting::setProblem($product, (float) $l['unit_cost'], $uom)) $problems[] = 'line ' . ($n + 1) . ': ' . $e;
        }
        if ($problems) {
            return response()->json(['success' => false, 'message' => 'Receiving refused; nothing booked.', 'problems' => $problems], 422);
        }

        // product saves record who changed them: the ERP's own login
        $tokenUser = \Laravel\Sanctum\PersonalAccessToken::find($request->attributes->get('erp_token_id'))?->tokenable;
        if ($tokenUser) auth()->setUser($tokenUser);

        $id = DB::transaction(function () use ($data, $companyId, $branch, $products) {
            $count = DB::table('erp_receivings')->where('branch_id', $branch->id)->lockForUpdate()->count();
            $rr = 'ERR' . strtoupper($branch->code) . now()->format('Ymd') . str_pad($count + 1, 4, '0', STR_PAD_LEFT);
            $id = DB::table('erp_receivings')->insertGetId([
                'company_id' => $companyId, 'branch_id' => $branch->id, 'erp_reference' => $data['erp_reference'], 'rr_number' => $rr,
                'supplier_name' => $data['supplier_name'] ?? null, 'supplier_invoice' => $data['supplier_invoice'] ?? null,
                'delivery_number' => $data['delivery_number'] ?? null, 'received_on' => $data['received_on'] ?? null,
                'approved_by' => $data['approved_by'], 'remarks' => $data['remarks'] ?? null, 'consignment' => (bool) ($data['consignment'] ?? false),
                'total_qty' => collect($data['lines'])->sum('qty'),
                'total_amount' => collect($data['lines'])->sum(fn ($l) => $l['qty'] * $l['unit_cost']),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $posted = 0; $skipped = 0; $priceChangeId = null;
            foreach (array_values($data['lines']) as $n => $l) {
                $product = $products[(int) $l['product_id']];
                $uom = isset($l['uom_id']) ? (int) $l['uom_id'] : (int) $product->uom_id;
                $pricesBefore = \App\Services\ErpPricing::branchPrices($product->id);
                $r = DeliveryPosting::postLine($product, $branch, $id, 'erp_receivings', (float) $l['qty'], $uom, (float) $l['unit_cost'],
                    ['note' => 'cost increase on ERP receiving ' . $rr . ' (id ' . $id . ')'], 'erp_receiving_id',
                    isset($l['basis_cost']) ? (float) $l['basis_cost'] : null);
                $result = $r === null ? 'already_posted' : (($r['cost_applied'] ?? false) ? 'posted' : 'no_unit_conversion');
                $result === 'posted' ? $posted++ : $skipped++;
                DB::table('erp_receiving_items')->insert([
                    'erp_receiving_id' => $id, 'line' => $n + 1, 'product_id' => $product->id, 'uom_id' => $uom,
                    'qty' => $l['qty'], 'unit_cost' => $l['unit_cost'], 'basis_cost' => $l['basis_cost'] ?? null, 'result' => $result,
                    'cost_per_base_unit' => $r['unit_cost'] ?? null, 'old_branch_cost' => $r['old_branch_cost'] ?? null,
                    'new_branch_cost' => $r['new_branch_cost'] ?? null, 'prices_raised' => (bool) ($r['prices_raised'] ?? false),
                    // CL-110b: a set: each piece's share of the set cost; review_price = share above the piece's base cost
                    // (piece prices are never changed by a set delivery: the ERP decides, e.g. through POST /prices)
                    'set_pieces' => is_array($r) && !empty($r['set']) ? json_encode(collect($r['pieces'])->map(function ($pc) {
                        $pp = Product::find($pc['product_id']);
                        $base = (float) ($pp->price_basis_cost > 0 ? $pp->price_basis_cost : $pp->cost);
                        return ['product_code' => (int) $pp->code, 'main' => $pc['main'], 'qty' => (float) $pc['qty'], 'unit_cost' => (float) $pc['unit_cost'],
                            'base_cost' => $base, 'review_price' => $pc['unit_cost'] > $base + 0.005];
                    })->values()) : null,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                // CL-094: record every branch price this line changed (rule) and apply the ERP's agreed prices
                $calculated = \App\Services\ErpPricing::branchPrices($product->id);
                $agreed = collect($l['prices'] ?? [])->keyBy(fn ($p) => (int) $p['branch_id']);
                $touched = collect($calculated)->filter(fn ($v, $b) => $agreed->has($b) || round($v, 4) != round($pricesBefore[$b] ?? 0, 4))->keys();
                if ($touched->isNotEmpty() && $priceChangeId === null) {
                    $priceChangeId = DB::table('erp_price_changes')->insertGetId([
                        'company_id' => $branch->company_id, 'kind' => 'receiving', 'erp_reference' => $data['erp_reference'], 'erp_receiving_id' => $id,
                        'approved_by' => $data['price_approved_by'] ?? $data['approved_by'], 'status' => 'applied', 'applied_at' => now(),
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
                foreach ($touched as $b) {
                    $applied = $calculated[$b];
                    if ($agreed->has($b)) {
                        $applied = (float) $agreed[$b]['price'];
                        \App\Services\ErpPricing::setBranchPrice($product, (int) $b, $applied, $r['price_cost'] ?? null,
                            'ERP agreed price on receiving ' . $rr . ' (calculated ' . $calculated[$b] . '), approved by ' . ($data['price_approved_by'] ?? $data['approved_by']));
                    }
                    DB::table('erp_price_change_items')->insert([
                        'erp_price_change_id' => $priceChangeId, 'product_id' => $product->id, 'branch_id' => (int) $b,
                        'price' => $applied, 'basis_cost' => $r['price_cost'] ?? null, 'below_cost_ok' => (bool) ($agreed[$b]['below_cost_ok'] ?? false),
                        'old_price' => $pricesBefore[$b] ?? null, 'calculated_price' => $calculated[$b], 'applied_price' => $applied,
                        'result' => $agreed->has($b) ? 'agreed' : 'calculated', 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }
            DB::table('erp_receivings')->where('id', $id)->update(['lines_posted' => $posted, 'lines_skipped' => $skipped]);
            return $id;
        });
        Log::info('ERP receiving booked', ['erp_receiving_id' => $id, 'company_id' => $companyId, 'erp_reference' => $data['erp_reference']]);
        return $this->ok($this->describe(DB::table('erp_receivings')->find($id)), 1, ['message' => 'Receiving booked.']);
    }

    public function index(Request $request)
    {
        $q = DB::table('erp_receivings')->where('company_id', $this->companyId($request));
        if ($request->filled('erp_reference')) $q->where('erp_reference', $request->erp_reference);
        if ($request->filled('branch_id')) $q->where('branch_id', (int) $request->branch_id);
        if ($request->filled('after')) $q->where('id', '>', (int) $request->after);
        $rows = $q->orderBy('id')->limit(100)->get();
        $data = $rows->map(fn ($r) => $this->describe($r))->values();
        return $this->ok($data, $data->count(), ['next_after' => $rows->last()->id ?? $request->input('after')]);
    }

    private function describe($r): array
    {
        $items = DB::table('erp_receiving_items as i')->join('products as p', 'p.id', '=', 'i.product_id')
            ->leftJoin('unit_of_measurements as u', 'u.id', '=', 'i.uom_id')
            ->where('i.erp_receiving_id', $r->id)->orderBy('i.line')
            ->get(['i.line', 'i.product_id', 'p.code', 'p.name', 'i.uom_id', 'u.name as uom_name', 'i.qty', 'i.unit_cost', 'i.basis_cost', 'i.result', 'i.cost_per_base_unit', 'i.old_branch_cost', 'i.new_branch_cost', 'i.prices_raised', 'i.set_pieces']);
        $prices = DB::table('erp_price_change_items as pi')->join('erp_price_changes as pc', 'pc.id', '=', 'pi.erp_price_change_id')
            ->where('pc.kind', 'receiving')->where('pc.erp_receiving_id', $r->id)->orderBy('pi.id')
            ->get(['pi.product_id', 'pi.branch_id', 'pi.old_price', 'pi.calculated_price', 'pi.applied_price', 'pi.result'])->groupBy('product_id');
        return [
            'id' => (int) $r->id, 'rr_number' => $r->rr_number, 'consignment' => (bool) ($r->consignment ?? false), 'erp_reference' => $r->erp_reference, 'branch_id' => (int) $r->branch_id,
            'supplier_name' => $r->supplier_name, 'supplier_invoice' => $r->supplier_invoice, 'delivery_number' => $r->delivery_number,
            'received_on' => $r->received_on, 'approved_by' => $r->approved_by, 'remarks' => $r->remarks,
            'booked_at' => (string) $r->created_at, 'lines_posted' => (int) $r->lines_posted, 'lines_skipped' => (int) $r->lines_skipped,
            'lines' => $items->map(fn ($i) => [
                'line' => (int) $i->line, 'product_id' => (int) $i->product_id, 'code' => $i->code, 'name' => $i->name, 'uom_id' => (int) $i->uom_id, 'unit' => $i->uom_name, // CL-093: POS name and unit, for the ERP to compare
                'qty' => (float) $i->qty, 'unit_cost' => (float) $i->unit_cost, 'basis_cost' => $i->basis_cost !== null ? (float) $i->basis_cost : null,
                'result' => $i->result, // posted | already_posted | no_unit_conversion (stock added, cost NOT changed: set the unit conversion)
                'cost_per_base_unit' => $i->cost_per_base_unit !== null ? (float) $i->cost_per_base_unit : null,
                'old_branch_cost' => $i->old_branch_cost !== null ? (float) $i->old_branch_cost : null,
                'new_branch_cost' => $i->new_branch_cost !== null ? (float) $i->new_branch_cost : null,
                'prices_raised' => (bool) $i->prices_raised,
                'set_pieces' => $i->set_pieces ? json_decode($i->set_pieces, true) : null, // CL-110b
                // CL-094: each branch price this line changed. result: calculated (price rule) | agreed (ERP price applied)
                'branch_prices' => ($prices[$i->product_id] ?? collect())->map(fn ($p) => [
                    'branch_id' => (int) $p->branch_id, 'old_price' => $p->old_price !== null ? (float) $p->old_price : null,
                    'calculated_price' => (float) $p->calculated_price, 'applied_price' => (float) $p->applied_price,
                    'difference_from_calculated' => round((float) $p->applied_price - (float) $p->calculated_price, 2), 'result' => $p->result,
                ])->values(),
            ])->values(),
        ];
    }
}
