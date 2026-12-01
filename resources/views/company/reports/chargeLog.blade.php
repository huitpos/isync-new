<x-default-layout>
    {{-- CL-076: charge log - every charge slip by Charge No.: unpaid, converted to SI, or voided (same data the ERP gets) --}}
    @section('title')
        Charge Log
    @endsection

    @php $labels = ['unpaid' => ['Unpaid', 'warning'], 'converted' => ['Converted to SI', 'success'], 'voided' => ['Voided', 'danger'], 'converted_voided' => ['SI voided', 'danger']]; @endphp
    <div class="card">
        <div class="card-body py-4">
            <form class="mt-3" method="GET">
                <div class="row mb-5">
                    <div class="col-md-3">
                        <label class="form-label">Branch</label>
                        <select name="branch_id" class="form-select">
                            @foreach ($branches as $branch)
                                <option value="{{ $branch->id }}" {{ $branch->id == $branchId ? 'selected' : '' }}>{{ $branch->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Charge dates</label>
                        <input type="text" name="date_range" class="form-control" value="{{ $dateText }}" placeholder="mm/dd/yyyy - mm/dd/yyyy">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Status</label>
                        <select name="status" class="form-select">
                            <option value="">All</option>
                            @foreach ($labels as $k => $l)
                                <option value="{{ $k }}" {{ $status === $k ? 'selected' : '' }}>{{ $l[0] }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-3">
                        <button type="submit" class="btn btn-primary mt-8">Show</button>
                        <button type="submit" name="csv" value="1" class="btn btn-light mt-8">Download</button>
                    </div>
                </div>
            </form>

            @if (count($missing))
                <div class="alert alert-danger">Charge numbers missing in this branch's series: {{ collect($missing)->map(fn ($n) => str_pad($n, 4, '0', STR_PAD_LEFT))->implode(', ') }}. A charge with these numbers has not reached the server.</div>
            @else
                <p class="text-muted">No gaps in this branch's charge number series.</p>
            @endif
            <div class="table-responsive">
                <table class="table table-striped table-row-bordered gy-4">
                    <thead>
                        <tr class="fw-semibold fs-6 text-muted">
                            <td>Charge No.</td><td>Charged</td><td>Customer</td><td class="text-end">Amount</td><td>Cashier</td><td>Status</td><td>Sales invoice</td><td>Void (requested by, approved by, reason)</td>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($lines as $l)
                            <tr>
                                <td class="fw-bold">{{ $l['charge_no_text'] ?? '-' }}<div class="text-muted fs-8">{{ $l['control_number'] }}</div></td>
                                <td>{{ $l['charged_at'] }}</td>
                                <td>{{ $l['charge_account']['name'] ?? '-' }}</td>
                                <td class="text-end">{{ number_format($l['amount'], 2) }}</td>
                                <td>{{ $l['cashier_name'] }}</td>
                                <td><span class="badge badge-light-{{ $labels[$l['status']][1] }}">{{ $labels[$l['status']][0] }}</span></td>
                                <td>
                                    @if ($l['sales_invoice'])
                                        SI {{ $l['sales_invoice']['receipt_number'] }}<div class="text-muted fs-8">{{ $l['sales_invoice']['converted_at'] }}
                                        @foreach ($l['sales_invoice']['payments'] as $p) · {{ $p['name'] }} {{ number_format($p['amount'], 2) }} @endforeach</div>
                                    @endif
                                </td>
                                <td>
                                    @if ($l['void'])
                                        {{ $l['void']['voided_at'] }}
                                        <div>Requested: {{ $l['void']['requested_by'] ?? '-' }}</div>
                                        <div>Approved: {{ $l['void']['approved_by'] }}</div>
                                        <div><i>{{ $l['void']['reason'] }}</i></div>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="8" class="text-muted">No charges in these dates.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</x-default-layout>
