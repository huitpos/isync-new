<x-default-layout>

    @section('title')
        X Reading Report
    @endsection

    <div class="card">
        <div class="card-body py-4">
            <form class="mt-3" method="POST" novalidate>
                @csrf

                <div class="row mb-5">
                    <div class="col-md-4">
                        <label class="form-label">Branch</label>

                        <select id="branch_id" name="branch_id" class="form-select @error('branch') is-invalid @enderror" required>
                            @foreach ($branches as $branch)
                                <option value="{{ $branch->id }}" {{ $branch->id == $branchId ? 'selected' : '' }}>{{ $branch->name }}</option>
                            @endforeach
                        </select>

                        @error('branch')
                            <div class="invalid-feedback"> {{ $message }}</div>
                        @enderror
                    </div>

                    <div class="col-md-4">
                        <label class="form-label">Date</label>
                        <input id="date_range" 
                            data-selected-range="{{ $selectedRangeParam }}" 
                            data-kt-daterangepicker="true" 
                            data-start-date="{{ $startDateParam }}" 
                            data-end-date="{{ $endDateParam }}" 
                            name="date_range" 
                            type="text" 
                            class="form-control"
                            data-kt-daterangepicker-opens="right"
                        />
                    </div>

                    <div class="col-md-4">
                        <button type="submit" class="btn btn-primary mt-8">Export</button>
                    </div>
                </div>
            </form>

            <div class="table-responsive">
                <table id="kt_datatable_zero_configuration" class="table table-striped table-row-bordered gy-5">
                    <thead>
                        <tr class="fw-semibold fs-6 text-muted">
                            <th>Machine #</th>
                            <th>Shift No</th>
                            <th>X-reading #</th>
                            <th>Beginning SI #</th>
                            <th>Ending SI #</th>
                            <th>Cut Off Date</th>
                            <th>Gross Sales</th>
                            <th>Net Sales</th>
                            <th>Vatable Sales</th>
                            <th>Vat Exempt Sales</th>
                            <th>Vat Amount</th>
                            <th>Vat Discount</th>

                            @foreach ($paymentTypes as $paymentType)
                                <th>{{ $paymentType->name }}</th>
                            @endforeach

                            <th>Service Charge</th>
                            <th>Short/Over</th>
                            <th>Cash Sales</th>
                            <th>Charge Cash</th>
                            <th>Payouts</th>
                            <th>Expected Cash</th>
                            <th>Counted Cash</th>
                            <th>Short/Over (recomputed)</th>
                            <th>Cash Fund</th>
                            <th>Void</th>

                            @foreach ($discountTypes as $discountType)
                                <th>{{ $discountType->name }}</th>
                            @endforeach

                            <th>Cashier Name</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($cutoffs as $cutoff)
                            @php
                                $transactions = \App\Models\Transaction::where([
                                    'cut_off_id' => $cutoff->cut_off_id,
                                    'pos_machine_id' => $cutoff->pos_machine_id, // CL-054: this machine only
                                    'branch_id' => $cutoff->branch_id,
                                ])
                                ->get();

                                $transactionIds = $transactions->pluck('transaction_id')->unique()->toArray();
                            @endphp
                            <tr>
                                <th>{{ $cutoff->machine->machine_number }}</th>
                                <th>{{ $cutoff->shift_number }}</th>
                                <th>{{ $cutoff->reading_number }}</th>
                                <th>{{ $cutoff->beginning_or }}</th>
                                <th>{{ $cutoff->ending_or }}</th>
                                <th>{{ $cutoff->treg }}</th>
                                <th>{{ number_format($cutoff->gross_sales, 2) }}</th>
                                <th>{{ number_format($cutoff->net_sales - $cutoff->vat_amount, 2) }}</th>
                                <th>{{ number_format($cutoff->vatable_sales, 2) }}</th>
                                <th>{{ number_format($cutoff->vat_exempt_sales, 2) }}</th>
                                <th>{{ number_format($cutoff->vat_amount, 2) }}</th>
                                <th>{{ number_format($cutoff->vat_expense, 2) }}</th>

                                @php $split = \App\Support\PaymentSplit::byType($cutoff->branch_id, $cutoff->pos_machine_id, [$cutoff->cut_off_id]); @endphp{{-- CL-055: per machine, no voids, cash net of change --}}

                                @foreach ($paymentTypes as $paymentType)                                    <th>{{ number_format($split[$paymentType->id] ?? 0, 2) }}</th>
                                @endforeach

                                <th>{{ number_format($cutoff->total_service_charge, 2) }}</th>
                                <th>{{ number_format($cutoff->total_short_over, 2) }}</th>
                                @php $xc = \App\Support\XCash::breakdown($cutoff); @endphp{{-- CL-054 --}}
                                <th>{{ number_format($xc['cash_sales'], 2) }}</th>
                                <th>{{ number_format($xc['charge_cash_received'], 2) }}</th>
                                <th>{{ number_format($xc['payouts'], 2) }}</th>
                                <th>{{ number_format($xc['expected'], 2) }}</th>
                                <th>{{ number_format($xc['counted'], 2) }}</th>
                                <th>{{ number_format($xc['short_over_recomputed'], 2) }}</th>
                                <th>{{ number_format($xc['cash_fund'], 2) }}</th>
                                <th>{{ number_format($cutoff->void_amount, 2) }}</th>

                                @foreach ($discountTypes as $discountType)
                                    @php
                                        $discounts = \App\Models\Discount::where([
                                            'discount_type_id' => $discountType->id,
                                            'pos_machine_id' => $cutoff->pos_machine_id, // CL-054
                                            'branch_id' => $cutoff->branch_id,
                                        ])
                                        ->whereIn('transaction_id', $transactionIds)
                                        ->get();

                                    @endphp
                                    <th>{{ number_format($discounts->sum('discount_amount'), 2) }}</th>
                                @endforeach

                                <th>{{ $cutoff->cashier_name }}</th>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    @push('scripts')
        <script>
            $("#kt_datatable_zero_configuration").DataTable();

            document.addEventListener('DOMContentLoaded', (event) => {
                const dateRange = document.getElementById('date_range');
                const branchId = document.getElementById('branch_id');

                function updateURLAndRefresh() {
                    const dateValue = dateRange.value;
                    const branchValue = branchId.value;

                    const selectedRange = $("#date_range").attr("data-selected-range");
                    const startDate = $("#date_range").attr("data-start-date");
                    const endDate = $("#date_range").attr("data-end-date");

                    const url = new URL(window.location.href);
                    if (dateValue) {
                        url.searchParams.set('date_range', dateValue);
                    } else {
                        url.searchParams.delete('date_range');
                    }
                    if (branchValue) {
                        url.searchParams.set('branch_id', branchValue);
                    } else {
                        url.searchParams.delete('branch_id');
                    }

                    //use selectedRange, startDate, endDate in searchParams
                    url.searchParams.set('selectedRange', selectedRange);
                    url.searchParams.set('startDate', startDate);
                    url.searchParams.set('endDate', endDate);   

                    window.location.href = url.toString();
                }

                dateRange.addEventListener('change', updateURLAndRefresh);
                branchId.addEventListener('change', updateURLAndRefresh);

                $("#date_range").on("change.datetimepicker", ({date, oldDate}) => {
                    updateURLAndRefresh()
                });
            });
        </script>
    @endpush
</x-default-layout>