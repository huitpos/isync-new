<x-default-layout>
    {{-- CL-091: receivings approved in the ERP and booked into POS stock --}}
    @section('title')
        ERP Receivings
    @endsection

    <div class="card">
        <div class="card-body py-4">
            <form class="mt-3" method="GET">
                <div class="row mb-5">
                    <div class="col-md-4">
                        <label class="form-label">Branch</label>
                        <select name="branch_id" class="form-select">
                            @foreach ($branches as $branch)
                                <option value="{{ $branch->id }}" {{ $branch->id == $branchId ? 'selected' : '' }}>{{ $branch->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Booked dates</label>
                        <input type="text" name="date_range" class="form-control" value="{{ $dateText }}" placeholder="mm/dd/yyyy - mm/dd/yyyy">
                    </div>
                    <div class="col-md-4">
                        <button type="submit" class="btn btn-primary mt-8">Show</button>
                        <button type="submit" name="csv" value="1" class="btn btn-light mt-8">Download</button>
                    </div>
                </div>
            </form>
            <p class="text-muted fs-7">Receivings checked and approved in the ERP, booked here automatically: stock added, branch cost = weighted average, and selling prices raised by the same % when the cost went up. "No unit conversion" means the stock was added but the cost was not changed: set up the unit conversion for that item.</p>

            @forelse ($receivings as $r)
                <div class="border rounded p-4 mb-4">
                    <div class="d-flex flex-wrap gap-5 mb-3">
                        <div><span class="text-muted">RR No.</span> <b>{{ $r->rr_number }}</b></div>
                        <div><span class="text-muted">ERP ref.</span> {{ $r->erp_reference }}</div>
                        <div><span class="text-muted">Booked</span> {{ $r->created_at }}</div>
                        <div><span class="text-muted">Supplier</span> {{ $r->supplier_name ?? '-' }} {{ $r->supplier_invoice ? '(' . $r->supplier_invoice . ')' : '' }}</div>
                        <div><span class="text-muted">DR No.</span> {{ $r->delivery_number ?? '-' }}</div>{{-- CL-093b --}}
                        <div><span class="text-muted">DR date</span> {{ $r->received_on ?? '-' }}</div>
                        <div><span class="text-muted">Approved by</span> {{ $r->approved_by }}</div>
                        @if ($r->lines_skipped)<div><span class="badge badge-light-warning">{{ $r->lines_skipped }} line(s) need attention</span></div>@endif
                    </div>
                    <table class="table table-row-bordered gy-2 fs-7 mb-0">
                        <thead><tr class="text-muted"><td>#</td><td>Item</td><td class="text-end">Qty</td><td>Unit</td><td class="text-end">Unit cost</td><td class="text-end">Branch cost before → after</td><td>Prices</td><td>Result</td></tr></thead>
                        <tbody>
                        @foreach ($lines[$r->id] ?? [] as $l)
                            <tr>
                                <td>{{ $l->line }}</td>
                                <td>{{ $l->code }} {{ $l->name }}</td>
                                <td class="text-end">{{ rtrim(rtrim(number_format($l->qty, 4), '0'), '.') }}</td>
                                <td>{{ $l->uom }}</td>
                                <td class="text-end">{{ number_format($l->unit_cost, 2) }}</td>
                                <td class="text-end">{{ $l->old_branch_cost !== null ? number_format($l->old_branch_cost, 2) . ' → ' . number_format($l->new_branch_cost, 2) : '-' }}</td>
                                <td>{!! $l->prices_raised ? '<span class="badge badge-light-info">raised</span>' : '' !!}</td>
                                <td>{!! $l->result === 'posted' ? '<span class="badge badge-light-success">booked</span>' : '<span class="badge badge-light-warning">' . e(str_replace('_', ' ', $l->result)) . '</span>' !!}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            @empty
                <p class="text-muted">No ERP receivings for this branch in these dates.</p>
            @endforelse
        </div>
    </div>
</x-default-layout>
