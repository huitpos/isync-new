<x-default-layout>
    {{-- CL-078: sales invoice log - every SI: valid or voided (when, requested by, approved by, reason), from a charge or not --}}
    @section('title')
        Sales Invoice Log
    @endsection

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
                        <label class="form-label">Invoice dates</label>
                        <input type="text" name="date_range" class="form-control" value="{{ $dateText }}" placeholder="mm/dd/yyyy - mm/dd/yyyy">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Show</label>
                        <select name="status" class="form-select">
                            @foreach (['' => 'All', 'valid' => 'Valid', 'voided' => 'Voided', 'from_charge' => 'From a charge'] as $k => $l)
                                <option value="{{ $k }}" {{ $status === $k ? 'selected' : '' }}>{{ $l }}</option>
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
                @foreach ($missing as $mid => $nums)
                    <div class="alert alert-danger">{{ $machineNames[$mid] ?? ('Machine #' . $mid) }}: SI numbers missing in the series: {{ implode(', ', $nums) }}. These invoices have not reached the server.</div>
                @endforeach
            @else
                <p class="text-muted">No gaps in this branch's SI number series (every machine).</p>
            @endif
            <div class="table-responsive">
                <table class="table table-striped table-row-bordered gy-4">
                    <thead>
                        <tr class="fw-semibold fs-6 text-muted">
                            <td>SI No.</td><td>Date</td><td>Machine / cashier</td><td>From charge</td><td class="text-end">Amount (VAT incl.)</td><td class="text-end">VAT</td><td>Paid by</td><td>Status</td><td>Void (requested, approved, reason)</td>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($lines as $l)
                            <tr>
                                <td class="fw-bold"><a href="{{ route('company.reports.view-transaction', ['companySlug' => $company->slug, 'transactionId' => $l['server_id']]) }}">{{ $l['si_number'] }}</a></td>
                                <td>{{ $l['invoiced_at'] }}</td>
                                <td>{{ $l['machine']['name'] }}<div class="text-muted fs-8">{{ $l['cashier_name'] }}</div></td>
                                <td>
                                    @if ($l['from_charge'])
                                        {{ $l['from_charge']['charge_no_text'] ?? '-' }}<div class="text-muted fs-8">{{ $l['from_charge']['charge_account']['name'] }}</div>
                                    @endif
                                </td>
                                <td class="text-end">{{ number_format($l['net_sales'], 2) }}@if ($l['returned_amount'] > 0)<div class="text-warning fs-8">returned {{ number_format($l['returned_amount'], 2) }}</div>@endif</td>
                                <td class="text-end">{{ number_format($l['vat_amount'], 2) }}</td>
                                <td>@foreach ($l['payments'] as $p)<div>{{ $p['name'] }} {{ number_format($p['amount'], 2) }}</div>@endforeach @if ($l['change'] > 0)<div class="text-muted fs-8">change {{ number_format($l['change'], 2) }}</div>@endif</td>
                                <td>
                                    @if ($l['status'] === 'voided')
                                        <span class="badge badge-light-danger">Voided</span>
                                    @else
                                        <span class="badge badge-light-success">Valid</span>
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
                            <tr><td colspan="9" class="text-muted">No sales invoices in these dates.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</x-default-layout>
