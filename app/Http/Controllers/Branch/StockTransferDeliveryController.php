<?php

namespace App\Http\Controllers\Branch;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Barryvdh\DomPDF\Facade\Pdf;

use App\DataTables\Branch\StockTransferDeliveriesDataTable;

use App\Models\StockTransferDelivery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

use App\Repositories\Interfaces\ProductRepositoryInterface;

class StockTransferDeliveryController extends Controller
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
    public function index(Request $request, StockTransferDeliveriesDataTable $dataTable)
    {
        $company = $request->attributes->get('company');
        $branch = $request->attributes->get('branch');

        return $dataTable->with([
            'branch_id' => $branch->id,
            'branch_slug' => $branch->slug,
            'company_slug' => $company->slug,
        ])->render('branch.stockTransferDeliveries.index', [
            'company' => $company,
            'branch' => $branch,
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        //
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request, string $companySlug, string $branchSlug, string $id)
    {
        $std = StockTransferDelivery::with([
            'items',
            'createdBy'
        ])->findOrFail($id);

        $company = $request->attributes->get('company');
        $branch = $request->attributes->get('branch');

        return view('branch.stockTransferDeliveries.show', [
            'std' => $std,
            'company' => $company,
            'branch' => $branch
        ]);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $companySlug, string $branchSlug, string $id)
    {
        // [CL-066] safe transfer receiving:
        //  - only on the RECEIVING branch's own screen (stock used to go to whichever branch's screen was open);
        //  - only the next step: pending -> for review -> approved / rejected; approving twice is refused;
        //  - received quantity: 0 or more and never more than was sent (less is fine: damaged or short);
        //  - status and stock saved together or not at all; a line short of what was sent is logged.
        $company = $request->attributes->get('company');
        $branch = $request->attributes->get('branch');
        $status = (string) $request->input('status');
        $next = ['pending' => ['for_review'], 'for_review' => ['approved', 'rejected']];
        try {
            DB::transaction(function () use ($request, $id, $branch, $status, $next) {
                $std = StockTransferDelivery::with('items')->whereKey($id)->lockForUpdate()->firstOrFail();
                if ((int) $std->destination_branch_id !== (int) $branch->id) {
                    throw new \RuntimeException('This transfer is for another branch. Open it from the receiving branch.');
                }
                if (!in_array($status, $next[$std->status] ?? [], true)) {
                    throw new \RuntimeException('This transfer is already ' . str_replace('_', ' ', $std->status) . '. Nothing was changed.');
                }
                if ($std->items->isEmpty()) {
                    throw new \RuntimeException('This transfer has no items. Nothing was changed.');
                }
                $sent = DB::table('stock_transfer_order_items')->whereIn('id', $std->items->pluck('stock_transfer_order_item_id'))->pluck('quantity', 'id');
                foreach ((array) $request->item_id as $key => $itemId) {
                    $stdItem = $std->items->firstWhere('id', $itemId);
                    if (!$stdItem) continue;
                    $q = $request->qty[$key] ?? null;
                    $name = $stdItem->product->name ?? 'an item';
                    if (!is_numeric($q) || (float) $q < 0) {
                        throw new \RuntimeException("Quantity received for $name must be 0 or more. Nothing was changed.");
                    }
                    $max = (float) ($sent[$stdItem->stock_transfer_order_item_id] ?? $stdItem->qty);
                    if ((float) $q > $max + 0.00001) {
                        throw new \RuntimeException("$name: received " . (float) $q . ' is more than the ' . $max . ' sent. Nothing was changed.');
                    }
                    $stdItem->qty = (float) $q;
                    $stdItem->save();
                }
                $std->status = $status;
                $std->action_by = auth()->id();
                $std->save();
                if ($status !== 'approved') return;

                foreach ($std->items as $item) {
                    $sentQty = (float) ($sent[$item->stock_transfer_order_item_id] ?? $item->qty);
                    if ((float) $item->qty < $sentQty - 0.00001) {
                        Log::warning('Transfer received short', ['stock_transfer_delivery_id' => $std->id, 'product_id' => $item->product_id, 'sent' => $sentQty, 'received' => (float) $item->qty]);
                    }
                    if ((float) $item->qty <= 0) continue;
                    $before = DB::table('branch_product')->where('branch_id', $branch->id)->where('product_id', $item->product_id)->first();
                    $applied = $this->productRepository->updateBranchQuantity($item->product, $branch, $std->id, 'stock_transfer_deliveries', (float) $item->qty, null, 'add', $item->uom_id);
                    if ($applied) {
                        $this->carryCost($item, $std, $branch, $before);
                    }
                }
            });
        } catch (\RuntimeException $e) {
            Log::warning('Transfer receiving refused', ['stock_transfer_delivery_id' => $id, 'status' => $status, 'reason' => $e->getMessage()]);
            return redirect()->back()->with('error', $e->getMessage());
        }

        return redirect()->route('branch.stock-transfer-deliveries.index', ['companySlug' => $company->slug, 'branchSlug' => $branch->slug])->with('success', 'Data has been updated successfully!');
    }

    // [CL-067] transferred stock arrives at the SENDING branch's cost: the receiving branch's cost becomes the weighted
    // average of what it had and what came in (same rule as supplier deliveries, CL-014). No stock or no cost at the
    // receiving branch -> it takes the sending branch's cost. Sending branch without a cost -> unchanged, logged.
    private function carryCost($item, $std, $branch, $before): void
    {
        $product = $item->product;
        $perUnit = $this->productRepository->convertQuantity($product, 1, $item->uom_id);
        $srcCost = (float) DB::table('branch_product')->where('branch_id', $std->source_branch_id)->where('product_id', $product->id)->value('cost');
        if ($perUnit === null || $perUnit <= 0 || $srcCost <= 0) {
            Log::warning('Transfer cost not carried', ['stock_transfer_delivery_id' => $std->id, 'product_id' => $product->id, 'source_cost' => $srcCost, 'per_unit' => $perUnit]);
            return;
        }
        $qty = (float) $item->qty * $perUnit;
        $oldStock = (float) ($before->stock ?? 0);
        $oldCost = (float) ($before->cost ?? 0);
        $newCost = ($oldStock > 0 && $oldCost > 0)
            ? round(($oldStock * $oldCost + $qty * $srcCost) / ($oldStock + $qty), 4)
            : round($srcCost, 4);
        DB::table('branch_product')->where('branch_id', $branch->id)->where('product_id', $product->id)->update(['cost' => $newCost, 'updated_at' => now()]);
        Log::info('Transfer cost carried', ['stock_transfer_delivery_id' => $std->id, 'product_id' => $product->id, 'branch_id' => $branch->id,
            'old_stock' => $oldStock, 'old_cost' => $oldCost, 'received' => $qty, 'source_cost' => $srcCost, 'new_cost' => $newCost]);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }

    public function print(Request $request, string $companySlug, string $branchSlug, string $id)
    {
        $std = StockTransferDelivery::with([
            'items',
            'createdBy'
        ])->findOrFail($id);

        $company = $request->attributes->get('company');
        $branch = $request->attributes->get('branch');

        $pdf = Pdf::loadView('branch.stockTransferDeliveries.print', [
            'std' => $std,
            'company' => $company,
            'branch' => $branch
        ]);

        return $pdf->download("STD-$std->std_number.pdf");
    }
}
