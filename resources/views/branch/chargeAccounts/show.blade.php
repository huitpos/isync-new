<x-default-layout>
    @section('title')
        {{ $chargeAccount->name }}
    @endsection

    <div class="card">
        <div class="card-body">
            <div class="pb-1 fs-6 mb-2">
                <div class="fw-bold">Name</div>
                <div class="text-gray-600">{{ $chargeAccount->name }}</div>
            </div>

            <div class="pb-1 fs-6 mb-2">
                <div class="fw-bold">Address</div>
                <div class="text-gray-600">{{ $chargeAccount->address }}</div>
            </div>

            <div class="pb-1 fs-6 mb-2">
                <div class="fw-bold">Contact Number</div>
                <div class="text-gray-600">{{ $chargeAccount->contact_number }}</div>
            </div>

            <div class="pb-1 fs-6 mb-2">
                <div class="fw-bold">Email</div>
                <div class="text-gray-600">{{ $chargeAccount->email }}</div>
            </div>

            <div class="pb-1 fs-6 mb-2">
                <div class="fw-bold">Credit Limit</div>
                <div class="text-gray-600">{{ number_format($chargeAccount->credit_limit, 2) }} ({{ $chargeAccount->status }})</div>
            </div>

            {{-- CL-060: what is still owed, what is left, and every limit change --}}
            @php($left = (float) $chargeAccount->credit_limit - (float) $chargeAccount->balance)
            <div class="pb-1 fs-6 mb-2">
                <div class="fw-bold">Unpaid charges</div>
                <div class="text-gray-600">{{ number_format($chargeAccount->balance, 2) }}</div>
            </div>
            <div class="pb-1 fs-6 mb-2">
                <div class="fw-bold">Available</div>
                <div class="{{ $left < 0 ? 'text-danger fw-bold' : 'text-gray-600' }}">{{ number_format($left, 2) }}{{ $left < 0 ? ' OVER THE LIMIT' : '' }}</div>
            </div>
            <div class="pb-1 fs-6 mb-4">
                <div class="fw-bold">Unpaid charges (oldest first)</div>
                @if ($chargeAccount->unpaid_charges->isEmpty())
                    <div class="text-gray-600">None</div>
                @else
                    <table class="table table-sm table-row-bordered mb-1">
                        <thead><tr class="fw-semibold text-muted"><td>Date charged</td><td>Charge No. (control no.)</td><td class="text-end">Amount</td><td class="text-end">Age</td></tr></thead>
                        <tbody>
                            @foreach ($chargeAccount->unpaid_charges as $c)
                                <tr>
                                    <td>{{ $c->charged_at ? substr($c->charged_at, 0, 16) : '-' }}</td>
                                    <td>{{ $c->charge_ref }} <span class="text-muted fs-8">({{ $c->control_number }})</span></td>
                                    <td class="text-end">{{ number_format($c->amount, 2) }}</td>
                                    <td class="text-end {{ ($c->age_days ?? 0) > 30 ? 'text-danger fw-bold' : '' }}">{{ $c->age_days === null ? '-' : $c->age_days . ' d' }}</td>
                                </tr>
                            @endforeach
                            <tr class="fw-bold"><td colspan="2">{{ $chargeAccount->unpaid_charges->count() }} charge(s)</td><td class="text-end">{{ number_format($chargeAccount->unpaid_charges->sum('amount'), 2) }}</td><td></td></tr>
                        </tbody>
                    </table>
                    <a href="javascript:window.print()" class="btn btn-sm btn-light">Print statement</a>
                @endif
            </div>
            <div class="pb-1 fs-6 mb-2">
                <div class="fw-bold">Limit changes</div>
                @forelse($chargeAccount->limit_changes as $c)
                    <div class="text-gray-600">{{ $c->created_at }} — {{ $c->user_name ?? 'unknown' }}: {{ $c->old_limit === null ? 'created with' : number_format($c->old_limit, 2) . ' →' }} {{ number_format($c->new_limit, 2) }}{{ $c->old_status !== $c->new_status ? ' (' . ($c->old_status ?? '-') . ' → ' . $c->new_status . ')' : '' }}</div>
                @empty
                    <div class="text-gray-600">None recorded (changes are kept from Nov 12, 2026)</div>
                @endforelse
            </div>
        </div>
    </div>
</x-default-layout>
