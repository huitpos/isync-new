<x-default-layout>
    {{-- CL-065: each Z (after the real-time stock switch) compared with the stock its sales moved one by one --}}
    @section('title')
        Z Stock Check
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
                        <label class="form-label">Z dates</label>
                        <input type="text" name="date_range" class="form-control" value="{{ $dateText }}" placeholder="mm/dd/yyyy - mm/dd/yyyy">
                    </div>
                    <div class="col-md-4">
                        <button type="submit" class="btn btn-primary mt-8">Show</button>
                    </div>
                </div>
            </form>

            @if (!$switch)
                <div class="alert alert-secondary">Real-time stock is not switched on for this company: stock still moves at the Z, so there is nothing to check.</div>
            @else
                <p class="text-muted">Real-time stock since {{ $switch }}. About 10 minutes after each Z arrives, its item list is compared with the stock its sales moved one by one. A difference means a sale that did not reach the server, a sale moved twice, or a line changed afterwards.</p>
                <div class="table-responsive">
                    <table class="table table-striped table-row-bordered gy-4">
                        <thead>
                            <tr class="fw-semibold fs-6 text-muted">
                                <td>Z date</td><td>Machine</td><td>Z No.</td><td>Result</td><td>Items</td><td>Differences (item: Z / moved by sales)</td><td>Checked</td>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($rows as $r)
                                <tr>
                                    <td>{{ $r->z_date }}</td>
                                    <td>{{ $r->machine }}</td>
                                    <td>{{ $r->reading_number }}</td>
                                    <td>
                                        @if ($r->matched === null)
                                            <span class="text-muted">waiting</span>
                                        @elseif ($r->matched)
                                            <span class="text-success fw-bold">Matched</span>
                                        @else
                                            <span class="text-danger fw-bold">Differs</span>
                                        @endif
                                    </td>
                                    <td>{{ $r->items_checked }}</td>
                                    <td>
                                        @foreach ($r->diffs as $d)
                                            <div>{{ $d['product'] ?? ('#' . $d['product_id']) }}: {{ rtrim(rtrim(number_format($d['z_qty'], 4), '0'), '.') }} / {{ rtrim(rtrim(number_format($d['moved_by_sales'], 4), '0'), '.') }}</div>
                                        @endforeach
                                    </td>
                                    <td>{{ $r->checked_at }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="7" class="text-muted">No Zs after the switch in these dates.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>
</x-default-layout>
