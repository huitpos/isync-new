<?php

namespace App\Http\Controllers\Branch;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Barryvdh\DomPDF\Facade\Pdf;

use App\DataTables\Branch\StockTransferOrdersDataTable;

use App\Models\StockTransferOrder;
use App\Models\StockTransferDelivery;
use App\Models\Branch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

use App\Repositories\Interfaces\ProductRepositoryInterface;

class StockTransferOrderController extends Controller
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
    public function index(Request $request, StockTransferOrdersDataTable $dataTable)
    {
        $company = $request->attributes->get('company');
        $branch = $request->attributes->get('branch');

        return $dataTable->with([
            'branch_id' => $branch->id,
            'branch_slug' => $branch->slug,
            'company_slug' => $company->slug,
        ])->render('branch.stockTransferOrders.index', [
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
        $sto = StockTransferOrder::with([
            'items',
            'createdBy'
        ])->findOrFail($id);

        $company = $request->attributes->get('company');
        $branch = $request->attributes->get('branch');

        return view('branch.stockTransferOrders.show', [
            'sto' => $sto,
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
        // [CL-066] safe transfer sending (same protections as deliveries, CL-028):
        //  - only from the SENDING branch's own screen (stock used to come off whichever branch's screen was open);
        //  - only the next step is accepted: pending -> for review -> approved / rejected; a second click, a second
        //    tab or a reload can no longer approve twice (which created a second delivery = stock received twice);
        //  - quantities must be numbers, 0 or more; approval needs something to send and a unit conversion for each line;
        //  - status, stock and the delivery for the receiving branch are saved together or not at all.
        $company = $request->attributes->get('company');
        $branch = $request->attributes->get('branch');
        $status = (string) $request->input('status');
        $next = ['pending' => ['for_review'], 'for_review' => ['approved', 'rejected']];
        try {
            DB::transaction(function () use ($request, $id, $branch, $status, $next) {
                $sto = StockTransferOrder::with('items')->whereKey($id)->lockForUpdate()->firstOrFail();
                if ((int) $sto->source_branch_id !== (int) $branch->id) {
                    throw new \RuntimeException('This transfer is sent by another branch. Open it from the sending branch.');
                }
                if (!in_array($status, $next[$sto->status] ?? [], true)) {
                    throw new \RuntimeException('This transfer is already ' . str_replace('_', ' ', $sto->status) . '. Nothing was changed.');
                }
                if ($sto->items->isEmpty()) {
                    throw new \RuntimeException('This transfer has no items. Nothing was changed.');
                }
                foreach ((array) $request->item_id as $key => $itemId) {
                    $stoItem = $sto->items->firstWhere('id', $itemId);
                    if (!$stoItem) continue;
                    $q = $request->quantity[$key] ?? null;
                    if (!is_numeric($q) || (float) $q < 0) {
                        throw new \RuntimeException('Quantity for ' . ($stoItem->product->name ?? 'an item') . ' must be 0 or more. Nothing was changed.');
                    }
                    $stoItem->quantity = (float) $q;
                    $stoItem->save();
                }
                if ($status === 'approved') {
                    if ($sto->items->sum(fn ($i) => (float) $i->quantity) <= 0) {
                        throw new \RuntimeException('Nothing to send: all quantities are 0. Nothing was changed.');
                    }
                    foreach ($sto->items as $item) {
                        if ((float) $item->quantity > 0 && $this->productRepository->convertQuantity($item->product, 1, $item->uom_id) === null) {
                            throw new \RuntimeException('No unit conversion for ' . $item->product->name . ' in the unit used. Set it up first. Nothing was changed.');
                        }
                    }
                }
                $sto->status = $status;
                $sto->action_by = auth()->id();
                $sto->save();
                if ($status !== 'approved') return;

                foreach ($sto->items as $item) {
                    if ((float) $item->quantity <= 0) continue;
                    $this->productRepository->updateBranchQuantity($item->product, $branch, $sto->id, 'stock_transfer_orders', (float) $item->quantity, null, 'subtract', $item->uom_id);
                }

                // delivery for the receiving branch, numbered per receiving branch and day
                $dest = Branch::findOrFail($sto->destination_branch_id);
                $prefix = 'STD' . strtoupper($dest->code) . date('Ymd');
                $last = StockTransferDelivery::where('std_number', 'like', $prefix . '%')->lockForUpdate()->max('std_number');
                $counter = $last ? ((int) substr($last, strlen($prefix)) + 1) : 1;
                $std = new StockTransferDelivery();
                $std->fill([
                    'source_branch_id' => $sto->source_branch_id,
                    'destination_branch_id' => $sto->destination_branch_id,
                    'stock_transfer_order_id' => $sto->id,
                    'std_number' => $prefix . str_pad($counter, 4, '0', STR_PAD_LEFT),
                    'status' => 'pending',
                    'action_by' => auth()->id(),
                    'delivery_number' => '',
                ]);
                $std->save();
                $std->items()->createMany($sto->items->filter(fn ($i) => (float) $i->quantity > 0)->map(fn ($i) => [
                    'stock_transfer_order_item_id' => $i->id, 'product_id' => $i->product_id, 'uom_id' => $i->uom_id, 'qty' => $i->quantity,
                ])->values()->all());
            });
        } catch (\RuntimeException $e) {
            Log::warning('Transfer sending refused', ['stock_transfer_order_id' => $id, 'status' => $status, 'reason' => $e->getMessage()]);
            return redirect()->back()->with('error', $e->getMessage());
        }

        return redirect()->route('branch.stock-transfer-orders.index', ['companySlug' => $company->slug, 'branchSlug' => $branch->slug])->with('success', 'Data has been updated successfully!');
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
        $sto = StockTransferOrder::with([
            'items',
            'createdBy'
        ])->findOrFail($id);

        $company = $request->attributes->get('company');
        $branch = $request->attributes->get('branch');

        $pdf = Pdf::loadView('branch.stockTransferOrders.print', [
            'sto' => $sto,
            'company' => $company,
            'branch' => $branch
        ]);

        return $pdf->download("STO-$sto->sto_number.pdf");
    }
}