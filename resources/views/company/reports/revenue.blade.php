<x-default-layout>
    {{-- CL-085: management revenue report (not a BIR report): sales, cost, gross profit and money kept per payment type --}}
    @section('title')
        Revenue Report
    @endsection

    @php
        $m = fn ($v) => number_format((float) $v, 2);
    @endphp
    <div class="card">
        <div class="card-body py-4">
            <form class="mt-3" method="GET">
                <div class="row mb-5">
                    <div class="col-md-3">
                        <label class="form-label">Branch</label>
                        <select name="branch_id" class="form-select">
                            <option value="" {{ $branchId ? '' : 'selected' }}>All branches</option>
                            @foreach ($branches as $branch)
                                <option value="{{ $branch->id }}" {{ $branch->id == $branchId ? 'selected' : '' }}>{{ $branch->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Dates</label>
                        <input type="text" name="date_range" class="form-control" value="{{ $dateText }}" placeholder="mm/dd/yyyy - mm/dd/yyyy">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Per</label>
                        <select name="group" class="form-select">
                            @foreach (['day' => 'Day', 'month' => 'Month', 'year' => 'Year'] as $k => $l)
                                <option value="{{ $k }}" {{ $group === $k ? 'selected' : '' }}>{{ $l }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-4">
                        <button type="submit" class="btn btn-primary mt-8">Show</button>
                        <button type="submit" name="csv" value="1" class="btn btn-light mt-8">Download</button>
                    </div>
                </div>
            </form>

            <p class="text-muted fs-7">Management report, not for BIR (BIR figures: Z Reading Report). Item costs are recorded including the supplier's VAT (credited as input VAT), so gross profit = sales without VAT − cost without VAT (cost ÷ 1.12). GP % is against cost without VAT. A sale counts on the day it is paid; voided sales and unpaid charges are left out. Payment columns are money kept (cash after change).</p>

            <div class="table-responsive">
                <table class="table table-row-bordered gy-3 fs-7">
                    <thead>
                        <tr class="fw-semibold text-muted">
                            <td>{{ ucfirst($group) }}</td>
                            @if (!$branchId)<td>Branch</td>@endif
                            <td class="text-end">No. of sales</td>
                            <td class="text-end">Sales (VAT incl.)</td>
                            <td class="text-end">VAT</td>
                            <td class="text-end">Sales without VAT</td>
                            <td class="text-end">Cost (VAT incl.)</td>
                            <td class="text-end">Cost without VAT</td>
                            <td class="text-end">Gross profit</td>
                            <td class="text-end">GP % on cost</td>
                            @foreach ($types as $t)<td class="text-end">{{ $t }}</td>@endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($out as $l)
                            <tr class="{{ $l['kind'] === 'period' && !$branchId ? 'fw-bold bg-light' : '' }}">
                                <td>{{ $l['period'] }}</td>
                                @if (!$branchId)<td>{{ $l['branch'] }}</td>@endif
                                <td class="text-end">{{ $l['count'] }}</td>
                                <td class="text-end">{{ $m($l['sales']) }}</td>
                                <td class="text-end">{{ $m($l['vat']) }}</td>
                                <td class="text-end">{{ $m($l['sales_ex_vat']) }}</td>
                                <td class="text-end">{{ $m($l['cost']) }}</td>
                                <td class="text-end">{{ $m($l['cost_ex_vat']) }}</td>
                                <td class="text-end">{{ $m($l['gross_profit']) }}</td>
                                <td class="text-end">{{ $l['gp_pct_cost'] === null ? '-' : number_format($l['gp_pct_cost'], 2) . '%' }}</td>
                                @foreach ($l['payments'] as $v)<td class="text-end">{{ $m($v) }}</td>@endforeach
                            </tr>
                        @empty
                            <tr><td colspan="20" class="text-muted">No sales in these dates.</td></tr>
                        @endforelse
                    </tbody>
                    @if (count($out))
                        <tfoot>
                            <tr class="fw-bolder border-top border-dark">
                                <td>Total</td>
                                @if (!$branchId)<td>{{ $total['branch'] }}</td>@endif
                                <td class="text-end">{{ $total['count'] }}</td>
                                <td class="text-end">{{ $m($total['sales']) }}</td>
                                <td class="text-end">{{ $m($total['vat']) }}</td>
                                <td class="text-end">{{ $m($total['sales_ex_vat']) }}</td>
                                <td class="text-end">{{ $m($total['cost']) }}</td>
                                <td class="text-end">{{ $m($total['cost_ex_vat']) }}</td>
                                <td class="text-end">{{ $m($total['gross_profit']) }}</td>
                                <td class="text-end">{{ $total['gp_pct_cost'] === null ? '-' : number_format($total['gp_pct_cost'], 2) . '%' }}</td>
                                @foreach ($total['payments'] as $v)<td class="text-end">{{ $m($v) }}</td>@endforeach
                            </tr>
                        </tfoot>
                    @endif
                </table>
            </div>
        </div>
    </div>
</x-default-layout>
