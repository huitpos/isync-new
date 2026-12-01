<?php

namespace App\Http\Controllers\Branch;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

use App\Models\ProductDisposal;

use App\DataTables\Branch\ProductDisposalsDataTable;

use App\Repositories\Interfaces\ProductRepositoryInterface;

class ProductDisposalController extends Controller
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
    public function index(Request $request, ProductDisposalsDataTable $dataTable)
    {
        $company = $request->attributes->get('company');
        $branch = $request->attributes->get('branch');

        return $dataTable->with([
            'branch_id' => $branch->id,
            'branch_slug' => $branch->slug,
            'company_slug' => $company->slug,
            'status' => $request->query('status', null),
        ])->render('branch.productDisposals.index', [
            'company' => $company,
            'branch' => $branch,
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request)
    {
        $company = $request->attributes->get('company');
        $branch = $request->attributes->get('branch');

        $departments = $company->departments()->where([
            'status' => 'active'
        ])->get();

        $reasons = $company->productDisposalReasons()->where([
            'status' => 'active'
        ])->get();

        return view('branch.productDisposals.create', [
            'company' => $company,
            'branch' => $branch,
            'departments' => $departments,
            'reasons' => $reasons
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $request->validate([
            'department_id' => 'required',
            'pr_items' => 'required',
            'pr_items.*.product_id' => 'required',
            'pr_items.*.uom_id' => 'required_with:pr_items.*.product_id',
            'pr_items.*.quantity' => 'required_with:pr_items.*.product_id',
        ],
        [
            'pr_items' => 'Product is required',
            'pr_items.*.quantity' => 'Quantity field required',
            'pr_items.*.uom_id' => 'The product you selected has no UOM. Please assign a UOM first before continuing'
        ]);

        $branch = $request->attributes->get('branch');
        $company = $request->attributes->get('company');

        $postData = $request->all();

        $disposalsData = $request->all();
        $disposalsData['branch_id'] = $branch->id;
        $disposalsData['action_by'] = auth()->user()->id;
        unset($disposalsData['pr_items']);

        $pdisCount = ProductDisposal::where([
            'branch_id' => $branch->id
        ])->count();

        $branchCode = strtoupper($branch->code);
        $date = date('Ymd');
        $counter = str_pad($pdisCount+1, 4, '0', STR_PAD_LEFT);
        $pdisNumber = "PDIS$branchCode$date$counter";

        $disposalsData['pdis_number'] = $pdisNumber;

        //save the purchase request and its items using model
        $productDisposal = new ProductDisposal();
        $productDisposal->fill($disposalsData);
        $productDisposal->save();

        foreach($postData['pr_items'] as &$item) {
            unset($item['pr_selected_product_text']);
            unset($item['pr_selected_uom_text']);
            unset($item['barcode']);
        }

        $productDisposal->items()->createMany($postData['pr_items']);

        return redirect()->route('branch.product-disposals.index', ['companySlug' => $company->slug, 'branchSlug' => $branch->slug])->with('success', 'Product disposals has been created.');
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request, string $companySlug, string $branchSlug, string $id)
    {
        $disposal = ProductDisposal::with([
            'items',
            'productDisposalReason',
            'createdBy'
        ])->findOrFail($id);

        $company = $request->attributes->get('company');
        $branch = $request->attributes->get('branch');

        return view('branch.productDisposals.show', [
            'disposal' => $disposal,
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
        // [CL-066] safe disposal approval: only on the disposal's own branch screen, only once while pending
        // (approve or reject), quantities > 0 with a unit conversion, status and stock saved together.
        $company = $request->attributes->get('company');
        $branch = $request->attributes->get('branch');
        $status = (string) $request->input('status');
        try {
            \DB::transaction(function () use ($id, $branch, $status) {
                $disposal = ProductDisposal::with('items')->whereKey($id)->lockForUpdate()->firstOrFail();
                if ((int) $disposal->branch_id !== (int) $branch->id) {
                    throw new \RuntimeException('This disposal belongs to another branch. Open it from that branch.');
                }
                if ($disposal->status !== 'pending' || !in_array($status, ['approved', 'rejected'], true)) {
                    throw new \RuntimeException('This disposal is already ' . $disposal->status . '. Nothing was changed.');
                }
                if ($status === 'approved') {
                    foreach ($disposal->items as $item) {
                        if ((float) $item->quantity <= 0) throw new \RuntimeException('Quantity for ' . $item->product->name . ' must be more than 0. Nothing was changed.');
                        if ($this->productRepository->convertQuantity($item->product, 1, $item->uom_id) === null) {
                            throw new \RuntimeException('No unit conversion for ' . $item->product->name . ' in the unit used. Nothing was changed.');
                        }
                    }
                }
                $disposal->status = $status;
                $disposal->action_by = auth()->id();
                $disposal->save();
                if ($status === 'approved') {
                    foreach ($disposal->items as $item) {
                        $this->productRepository->updateBranchQuantity($item->product, $branch, $disposal->id, 'product_disposals', (float) $item->quantity, null, 'subtract', $item->uom_id);
                    }
                }
            });
        } catch (\RuntimeException $e) {
            \Log::warning('Disposal approval refused', ['product_disposal_id' => $id, 'status' => $status, 'reason' => $e->getMessage()]);
            return redirect()->back()->with('error', $e->getMessage());
        }

        return redirect()->route('branch.product-disposals.index', ['companySlug' => $company->slug, 'branchSlug' => $branch->slug])->with('success', 'Data has been updated successfully!');
    }

    /**
     * Print the specified product disposal as PDF.
     */
    public function print(Request $request, string $companySlug, string $branchSlug, string $id)
    {
        $disposal = ProductDisposal::with([
            'items',
            'createdBy',
            'productDisposalReason'
        ])->findOrFail($id);

        $company = $request->attributes->get('company');
        $branch = $request->attributes->get('branch');

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('branch.productDisposals.print', [
            'disposal' => $disposal,
            'company' => $company,
            'branch' => $branch
        ]);

        return $pdf->download("PDIS-{$disposal->pdis_number}.pdf");
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }
}
