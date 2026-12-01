<x-default-layout>
    @section('title')
        {{ $product->name }}
    @endsection

    @section('breadcrumbs')
        {{ Breadcrumbs::render('admin.products.show', $company, $product) }}
    @endsection

    <div class="card">
        <div class="card-body">
            <h2>{{ $product->name }}</h2>

            @if($product->image)
            <div class="pb-1 fs-6">
                <div class="fw-bold mt-5">Image</div>
                <div class="text-gray-600">
                    <div class="image-input-wrapper w-125px h-125px" style="border: 1px dashed #92A0B3; background-size:contain; background-repeat: no-repeat; background-image: url('{{ Storage::disk('s3')->url($product->image) }}');"></div>
                </div>
            </div>
            @else
            <div class="pb-1 fs-6">
                <div class="fw-bold mt-5">Image</div>
                <div class="text-gray-600">
                    <div class="image-input-wrapper w-125px h-125px" style="border: 1px dashed #92A0B3; background-size:contain; background-repeat: no-repeat; background-image: url('https://isync-bucket.s3.ap-southeast-1.amazonaws.com/images/no-image.png');"></div>
                </div>
            </div>
            @endif

            <div class="pb-1 fs-6 mt-7">
                <div class="fw-bold">Description</div>
                <div class="text-gray-600">{{ $product->description }}</div>
            </div>

            <div class="pb-1 fs-6 mt-2">
                <div class="fw-bold">Item Code</div>
                <div class="text-gray-600">{{ $product->code }}</div>
            </div>

            {{-- CL-122: has this item ever been used in iSync? (to judge before making it inactive) --}}
            @php($usage = \App\Support\ProductUsage::of($product))
            <div class="pb-1 fs-6 mt-2">
                <div class="fw-bold">Used in iSync</div>
                <div class="text-gray-600">
                    @if ($usage['used'])
                        <span class="badge badge-light-success">Yes</span>
                        @if ($usage['sales']) {{ number_format($usage['sales']) }} sale line(s), last {{ \Illuminate\Support\Str::of($usage['last_sale'])->substr(0, 10) }}. @endif
                        @if ($usage['moves']) {{ number_format($usage['moves']) }} stock movement(s), last {{ \Illuminate\Support\Str::of($usage['last_move'])->substr(0, 10) }}. @endif
                        @foreach ($usage['documents'] as $label => $n) {{ $n }} in {{ $label }}. @endforeach
                        @if ($usage['is_set']) It is a set. @endif
                        @if ($usage['piece_of_sets']) Piece of set(s) {{ implode(', ', $usage['piece_of_sets']) }}. @endif
                        @if ($usage['erp']) Created by the ERP. @endif
                    @else
                        <span class="badge badge-light-warning">No</span>
                        Never sold, received, moved or counted in iSync (sales before the branch used iSync are not included).
                    @endif
                </div>
            </div>

            <div class="pb-1 fs-6 mt-2">
                <div class="fw-bold">SKU</div>
                <div class="text-gray-600">{{ $product->sku }}</div>
            </div>

            <div class="pb-1 fs-6 mt-2">
                <div class="fw-bold">Item Abbreviation</div>
                <div class="text-gray-600">{{ $product->abbreviation }}</div>
            </div>

            <div class="pb-1 fs-6 mt-2">
                <div class="fw-bold">UOM</div>
                <div class="text-gray-600">{{ $product->uom->name }}</div>
            </div>

            <div class="pb-1 fs-6 mt-2">
                <div class="fw-bold">Barcode</div>
                <div class="text-gray-600">{{ $product->barcode }}</div>
            </div>

            <div class="pb-1 fs-6 mt-2">
                <div class="fw-bold">Deparment.</div>
                <div class="text-gray-600">{{ $product->department->name }}</div>
            </div>

            <div class="pb-1 fs-6 mt-2">
                <div class="fw-bold">Category</div>
                <div class="text-gray-600">{{ $product->category->name }}</div>
            </div>

            <div class="pb-1 fs-6 mt-2">
                <div class="fw-bold">Sub-Category</div>
                <div class="text-gray-600">{{ $product->subcategory?->name }}</div>
            </div>

            <h3 class="mt-5">Price</h3>

            <div class="pb-1 fs-6 mt-2">
                <div class="fw-bold">SRP</div>
                <div class="text-gray-600">{{ $product->srp }}</div>
            </div>

            <div class="pb-1 fs-6 mt-2">
                <div class="fw-bold">Cost</div>
                <div class="text-gray-600">{{ $product->cost }}</div>
            </div>

            <div class="pb-1 fs-6 mt-2">
                <div class="fw-bold">Vat Exempt</div>
                <div class="text-gray-600">{{ $product->vat_exempt ? 'Yes' : 'No' }}</div>
            </div>

            <div class="pb-1 fs-6 mt-2">
                <div class="fw-bold">Discount Exempt</div>
                <div class="text-gray-600">{{ $product->discount_exempt ? 'Yes' : 'No' }}</div>
            </div>

            <div class="pb-1 fs-6 mt-2">
                <div class="fw-bold">Open Price</div>
                <div class="text-gray-600">{{ $product->open_price ? 'Yes' : 'No' }}</div>
            </div>

            <div class="pb-1 fs-6 mt-2">
                <div class="fw-bold">With Serial</div>
                <div class="text-gray-600">{{ $product->with_serial ? 'Yes' : 'No' }}</div>
            </div>

            <h3 class="mt-5 mb-2">Raw Materials</h3>

            <div class="pb-1 fs-6 mt-2">
                <div class="table-responsive">
                    <table class="table table-bordered">
                        <thead>
                            <tr class="fw-bold fs-6 text-gray-800">
                                <th>Product</th>
                                <th>Quantity</th>
                                <th>Unit of Measurement</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($product->rawItems as $rawMaterial)
                                <tr>
                                    <td>{{ $rawMaterial->name }}</td>
                                    <td>{{ $rawMaterial->raw_item->quantity }}</td>
                                    <td>{{ $rawMaterial->uom->name }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

            <h3 class="mt-5 mb-3">Stock Level</h3>

            <div class="pb-1 fs-6 mt-2">
                <div class="fw-bold">Min. Stock Level</div>
                <div class="text-gray-600">{{ $product->minimum_stock_level }}</div>
            </div>

            <div class="pb-1 fs-6 mt-2">
                <div class="fw-bold">Max. Stock Level</div>
                <div class="text-gray-600">{{ $product->maximum_stock_level }}</div>
            </div>

            <div class="pb-1 fs-6 mt-2">
                <div class="fw-bold">Running Stock Level</div>
                <div class="text-gray-600">{{ $product->stock_on_hand }}</div>
            </div>

            <h3>Bundled Items</h3>

            <div class="pb-1 fs-6 mt-2">
                <div class="table-responsive">
                    <table class="table table-bordered">
                        <thead>
                            <tr class="fw-bold fs-6 text-gray-800">
                                <th>Product</th>
                                <th>Quantity</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($product->bundledItems as $item)
                                <tr>
                                    <td>{{ $item->name }}</td>
                                    <td>{{ $item->bundled_item->quantity }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="pb-1 fs-6 mt-2">
                <div class="fw-bold">Item Type</div>
                <div class="text-gray-600">{{ $product->itemType?->name }}</div>
            </div>

            <div class="pb-1 fs-6 mt-2">
                <div class="fw-bold">Mark Up Type</div>
                <div class="text-gray-600">{{ $product->markup_type }}</div>
            </div>

            <h3 class="mt-5">Branch SRP</h3>
            <table class="table table-row-dashed table-row-gray-500 gy-7">
                <thead>
                    <tr class="fw-bold fs-6 text-gray-800">
                        <th>Branch</th>
                        <th>Srp</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($srpBranches as $branch)
                        <tr>
                            <td>{{ $branch->name }}</td>
                            <td>
                                {{ isset($branch->products[0]) ? $branch->products[0]->pivot?->price : $product->srp }}
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</x-default-layout>
