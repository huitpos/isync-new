<?php

namespace App\Http\Controllers\Branch;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

use App\Models\PurchaseOrder;
use App\Models\PurchaseDelivery;
use App\Models\Branch;

use App\DataTables\Branch\PurchaseDeliveriesDataTable;

use App\Repositories\Interfaces\ProductRepositoryInterface;

use Barryvdh\DomPDF\Facade\Pdf;

class PurchaseDeliveryController extends Controller
{
    protected $productRepository;

    public function __construct(
        ProductRepositoryInterface $productRepository
    ) {
        $this->productRepository = $productRepository;
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request, PurchaseDeliveriesDataTable $dataTable)
    {
        $company = $request->attributes->get('company');
        $branch = $request->attributes->get('branch');
        $search = $request->query('search', null);

        return $dataTable->with([
            'branch_id' => $branch->id,
            'branch_slug' => $branch->slug,
            'company_slug' => $company->slug,
            'status' => $request->query('status', null),
            'search' => $search,
        ])->render('branch.purchaseDeliveries.index', [
            'company' => $company,
            'branch' => $branch,
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request, string $companySlug, string $branchSlug, string $purchaseOrderId)
    {
        $po = PurchaseOrder::with('items')->findOrFail($purchaseOrderId);
        $company = $request->attributes->get('company');
        $branch = $request->attributes->get('branch');

        return view('branch.purchaseDeliveries.create', compact('po', 'company', 'branch'));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request, string $companySlug, string $branchSlug)
    {
        $company = $request->attributes->get('company');
        $branch = $request->attributes->get('branch');

        $request->validate([
            'purchase_order_id' => 'required|exists:purchase_orders,id',
            'sales_invoice_number' => 'required|unique:purchase_deliveries,sales_invoice_number',
            'delivery_number' => 'required',
            'items.*.unit_price' => 'required',
            'items.*.qty' => 'required',
        ], [
            'items.*.unit_price.required' => 'The unit price field is required.',
            'items.*.qty.required' => 'The quantity field is required.',
        ]);

        // [CL-028] PO update and the new delivery with its items are saved together or not at all
        DB::transaction(function () use ($request, $branch) {
        // update PO
        $po = PurchaseOrder::with('items')->lockForUpdate()->findOrFail($request->purchase_order_id);
        $po->total = $request->grandtotal;
        if ($request->is_closed == "1") {
            $po->is_closed = 1;
        };
        $po->save();

        //update PO items
        foreach ($request->items as $item) {
            $poItem = $po->items->where('id', $item['purchase_order_item_id'])->first();
            $poItem->balance = $item['balance'];
            $poItem->unit_price = $item['unit_price'];
            $poItem->save();
        }

        $poCount = PurchaseDelivery::where([
            'branch_id' => $branch->id
        ])->count();

        $branchCode = strtoupper($branch->code);
        $date = date('Ymd');
        $counter = str_pad($poCount+1, 4, '0', STR_PAD_LEFT);
        $pdNumber = "MRI$branchCode$date$counter";

        $pdData = [
            'purchase_order_id' => $request->purchase_order_id,
            'sales_invoice_number' => $request->sales_invoice_number,
            'delivery_number' => $request->delivery_number,
            'total_qty' => $request->total_qty,
            'total_amount' => $request->total_amount,
            'pd_number' => $pdNumber,
            'branch_id' => $branch->id,
        ];

        $pd = PurchaseDelivery::create($pdData);

        $pd->items()->createMany($request->items);
        });

        return redirect()->route('branch.purchase-deliveries.index', ['companySlug' => $company->slug, 'branchSlug' => $branch->slug])->with('success', 'Data has been updated successfully!');
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request,string $companySlug, string $branchSlug, string $id)
    {
        $pd = PurchaseDelivery::with('items', 'purchaseOrder')->findOrFail($id);

        $company = $request->attributes->get('company');
        $branch = $request->attributes->get('branch');

        return view('branch.purchaseDeliveries.show', compact('pd', 'company', 'branch'));
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {

    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request,string $companySlug, string $branchSlug, string $id)
    {
        // [CL-028] safe approval: only Approve/Reject is accepted, only while the delivery is still
        // pending, only when it has items, and the whole approval (status, stock, cost, prices, PO
        // balances) is saved together or not at all. A second click, a second tab or a reload can no
        // longer approve twice or reject an approved delivery.
        $status = $request->input('status');
        if (!in_array($status, ['approved', 'rejected'], true)) {
            return redirect()->back()->with('error', 'Choose Approve or Reject.');
        }

        $confirmUnusual = $request->boolean('confirm_unusual_cost');
        $confirmBelowCost = $request->boolean('confirm_below_cost');
        $pieceReview = [];
        try {
            DB::transaction(function () use ($id, $status, $confirmUnusual, $confirmBelowCost, &$pieceReview) {
                $pd = PurchaseDelivery::whereKey($id)->lockForUpdate()->firstOrFail();
                if ($pd->status !== 'pending') {
                    throw new \RuntimeException('This delivery is already ' . $pd->status . '. Nothing was changed.');
                }
                if ($pd->items()->count() === 0) {
                    throw new \RuntimeException('This delivery has no items. Nothing was changed.');
                }
                // [CL-104] inactive items: an item may have been deactivated for a reason - reactivate it first (with permission)
                if ($status === 'approved') {
                    $inactive = $pd->items()->with('product')->get()->filter(fn ($i) => $i->product && $i->product->status !== 'active')->map(fn ($i) => $i->product->name)->unique()->values();
                    if ($inactive->isNotEmpty()) {
                        throw new \RuntimeException('Inactive item(s): ' . $inactive->implode(', ') . '. An item may have been deactivated for a reason; have it reactivated first (with permission). Nothing was changed.');
                    }
                }
                // [CL-105] sets are booked as their pieces; the same piece twice in one delivery would be booked once
                if ($status === 'approved' && \App\Services\DeliveryPosting::overlaps($pd->items()->pluck('product_id')->all())) {
                    throw new \RuntimeException('A piece comes in twice in this delivery once sets are opened into their pieces (a set and its piece, or two sets sharing a piece). Put each piece on one line. Nothing was changed.');
                }
                // [CL-110] a set's cost must leave something for its main piece after the other pieces at their current cost
                if ($status === 'approved') {
                    foreach ($pd->items()->with('product')->get() as $it) {
                        if ($it->product && ($e = \App\Services\DeliveryPosting::setProblem($it->product, (float) $it->unit_price, $it->uom_id))) {
                            throw new \RuntimeException($e . ' Nothing was changed.');
                        }
                    }
                }
                // [CL-031] a cost far above the current cost is probably an encoding mistake: stop and ask.
                if ($status === 'approved' && !$confirmUnusual) {
                    $unusual = $this->unusualCosts($pd);
                    if (!empty($unusual)) {
                        throw new \DomainException(implode(' ', $unusual));
                    }
                }
                // [CL-115] never leave a branch selling below the new cost without saying so (same rule as ERP receiving, CL-100)
                if ($status === 'approved' && !$confirmBelowCost) {
                    $low = $this->belowCost($pd);
                    if (!empty($low)) {
                        throw new \App\Exceptions\BelowCostException(implode(' ', $low));
                    }
                }
                // [CL-117] set deliveries: a main piece whose share of the set cost is above its base cost (for price review)
                if ($status === 'approved') {
                    $pieceReview = $this->setPieceReview($pd);
                }
                $this->applyStatus($pd, $status, $id);
            });
        } catch (\App\Exceptions\BelowCostException $e) {
            Log::warning('Delivery approval stopped: below cost', ['purchase_delivery_id' => $id, 'detail' => $e->getMessage()]);
            return redirect()->back()
                ->with('error', $e->getMessage() . ' Raise the selling price first (Products), or, if selling below cost is intended, tick "Selling below cost intended" and approve again.')
                ->with('below_cost', true);
        } catch (\DomainException $e) {
            Log::warning('Delivery approval stopped: unusual cost', ['purchase_delivery_id' => $id, 'detail' => $e->getMessage()]);
            return redirect()->back()
                ->with('error', $e->getMessage() . ' Please check the unit price. If it is correct, tick "Cost increase confirmed" and approve again.')
                ->with('unusual_cost', true);
        } catch (\RuntimeException $e) {
            Log::warning('Delivery approval refused', ['purchase_delivery_id' => $id, 'status' => $status, 'reason' => $e->getMessage()]);
            return redirect()->back()->with('error', $e->getMessage());
        }

        $back = redirect()->back()->with('success', 'Purchase delivery status updated successfully');
        if ($pieceReview) {
            $back = $back->with('warning', 'Set pieces to review (their share of the set cost is above the cost their price is based on; their price was not changed): ' . implode('; ', $pieceReview) . '.');
        }
        return $back;
    }

    // [CL-115] lines after which some branch would sell below the new cost (the price rule's raise included)
    private function belowCost(PurchaseDelivery $pd): array
    {
        $out = [];
        foreach ($pd->items as $item) {
            $product = $item->product;
            if (!$product) continue;
            $perUnit = $this->productRepository->convertQuantity($product, 1, $item->uom_id);
            if ($perUnit === null || $perUnit <= 0) continue;
            $paid = (float) $item->unit_price / $perUnit;
            if ($paid <= 0) continue;
            $basis = (float) $product->price_basis_cost > 0 ? (float) $product->price_basis_cost : (float) $product->cost;
            $rises = $basis > 0 && $paid > $basis && !\App\Services\ErpPricing::scheduledCovers($product->id, $paid);
            $low = [];
            foreach (DB::table('branch_product as bp')->join('branches as b', 'b.id', '=', 'bp.branch_id')->where('bp.product_id', $product->id)->where('bp.price', '>', 0)->get(['b.name', 'bp.price']) as $row) {
                $after = $rises ? ceil(round($row->price * ($paid / $basis), 4)) : (float) $row->price;
                if ($after < $paid) $low[] = $row->name . ' ' . number_format($after, 2);
            }
            if ($low) {
                $out[] = sprintf('%s: new cost %s is above the selling price after this delivery (%s).', $product->name, number_format($paid, 2), implode(', ', $low));
            }
        }
        return $out;
    }

    // [CL-117] main pieces whose share of a delivered set's cost is above their own base cost
    private function setPieceReview(PurchaseDelivery $pd): array
    {
        $out = [];
        foreach ($pd->items as $item) {
            $set = $item->product;
            if (!$set || !$set->bundledItems()->exists()) continue;
            $perSet = $this->productRepository->convertQuantity($set, 1, $item->uom_id);
            if ($perSet === null || $perSet <= 0) $perSet = 1;
            $split = \App\Services\DeliveryPosting::setCostSplit($set, (float) $item->unit_price / $perSet);
            if (isset($split['error'])) continue;
            $main = \App\Models\Product::find($split['main']);
            $base = (float) $main->price_basis_cost > 0 ? (float) $main->price_basis_cost : (float) $main->cost;
            $share = (float) $split['costs'][$main->id];
            if ($share > $base + 0.005) {
                $out[] = sprintf('%s (in %s): share %s, price based on %s', $main->name, $set->name, number_format($share, 2), number_format($base, 2));
            }
        }
        return $out;
    }

    // [CL-031] lines whose cost is more than the allowed % above the cost the current prices are based on.
    private function unusualCosts(PurchaseDelivery $pd): array
    {
        $limit = (float) config('erp.unusual_cost_increase', 0.30);
        $out = [];
        foreach ($pd->items as $item) {
            $product = $item->product;
            $perUnit = $this->productRepository->convertQuantity($product, 1, $item->uom_id);
            if ($perUnit === null || $perUnit <= 0) continue;
            $newCost = round($item->unit_price / $perUnit, 4);
            $basis = (float) ($product->price_basis_cost ?? 0) > 0 ? (float) $product->price_basis_cost : (float) $product->cost;
            if ($basis > 0 && $newCost > $basis * (1 + $limit)) {
                $out[] = sprintf('%s: unit cost %s is %d%% above the current cost %s.',
                    $product->name, number_format($newCost, 2), round(($newCost / $basis - 1) * 100), number_format($basis, 2));
            }
        }
        return $out;
    }

    // [CL-028] the original approve/reject steps, unchanged, now run inside one database transaction.
    private function applyStatus(PurchaseDelivery $pd, string $status, string $id): void
    {
        $branch = Branch::findOrFail($pd->branch_id);

        $pd->status = $status;
        $pd->action_by = auth()->user()->id;
        $pd->save();

        if ($status == 'rejected') {
            foreach ($pd->items as $item) {
                $poItem = $item->purchaseOrderItem;
                $poItem->balance = $poItem->balance + $item->qty;
                $poItem->save();
            }

            $pd->purchaseOrder->is_closed = 0;
            $pd->purchaseOrder->save();
        } else {
            foreach ($pd->items as $item) {
                // CL-091: same booking as before, now shared with receivings from the ERP (App\Services\DeliveryPosting)
                \App\Services\DeliveryPosting::postLine(
                    $item->product, $branch, $id, 'purchase_deliveries', (float) $item->qty, $item->uom_id, (float) $item->unit_price,
                    ['purchase_delivery_id' => $pd->id, 'note' => 'cost increase on delivery ' . $pd->pd_number], 'purchase_delivery_id'
                );
            }
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }

    public function print(Request $request, string $slug, string $branchSlug, string $id)
    {
        $pr = PurchaseDelivery::with([
            'items',
            'createdBy'
        ])->findOrFail($id);

        $company = $request->attributes->get('company');

        $pdf = Pdf::loadView('company.purchaseDeliveries.print', [
            'pr' => $pr,
            'company' => $company,
            'branch' => $pr->branch
        ]);

        return $pdf->download("PD-$pr->pd_number.pdf");
    }
}
