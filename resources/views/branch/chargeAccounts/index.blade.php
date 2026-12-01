<x-default-layout>

    @section('title')
        Customer Informations
    @endsection

    <div class="card">
        <div class="card-header border-0 pt-6">
            <div class="card-title">
                <div class="d-flex align-items-center position-relative my-1">
                    {!! getIcon('magnifier', 'fs-3 position-absolute ms-5') !!}
                    <input type="text" data-kt-user-table-filter="search" class="form-control form-control-solid w-250px ps-13" placeholder="Search" id="searchBar"/>
                </div>
            </div>

            <div class="card-toolbar">
                <div class="d-flex justify-content-end" data-kt-user-table-toolbar="base">
                    @if(\App\Support\ChargeBalance::isAdmin(auth()->user())) {{-- CL-060: only Admin creates --}}
                    <a href="{{ route('branch.charge-accounts.create', ['companySlug' => $company->slug, 'branchSlug' => $branch->slug]) }}" class="btn btn-primary">
                        {!! getIcon('plus', 'fs-2', '', 'i') !!}
                        Add Customer Information
                    </a>
                    @endif
                </div>
            </div>
        </div>

        <div class="card-body py-4">
            <div class="table-responsive">
                {{ $dataTable->table() }}
            </div>
        </div>
    </div>

    {{-- CL-090b: which cashier machines may make charges (one per branch keeps the Charge No. series unique) --}}
    <div class="card mt-5">
        <div class="card-body py-4">
            <h4 class="mb-2">Cashier machines that take charges</h4>
            <p class="text-muted fs-7 mb-4">With two cashier machines in this branch, let only one take charges, so the branch's Charge No. series can never repeat. A machine set to "No" can still collect payments on charges. A change applies at the machine's next opening sync, or at once after Sync all on that machine.</p>
            <table class="table table-row-bordered gy-3">
                <thead><tr class="fw-semibold text-muted"><td>Machine</td><td>Takes charges</td><td></td></tr></thead>
                <tbody>
                @forelse ($cashiers as $m)
                    <tr>
                        <td>{{ $m->name }} <span class="text-muted">(No. {{ $m->machine_number }})</span></td>
                        <td>{!! $m->allow_charge ? '<span class="badge badge-light-success">Yes</span>' : '<span class="badge badge-light-danger">No</span>' !!}</td>
                        <td>
                            @if(\App\Support\ChargeBalance::isAdmin(auth()->user()))
                            <form method="POST" action="{{ route('branch.charge-machines.update', ['companySlug' => $company->slug, 'branchSlug' => $branch->slug, 'machineId' => $m->id]) }}">
                                @csrf
                                <input type="hidden" name="allow_charge" value="{{ $m->allow_charge ? 0 : 1 }}">
                                <button type="submit" class="btn btn-sm btn-light">{{ $m->allow_charge ? 'Stop charges here' : 'Allow charges here' }}</button>
                            </form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="3" class="text-muted">No cashier machines in this branch.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @push('scripts')
        {{ $dataTable->scripts() }}
        <script>
            document.getElementById('searchBar').addEventListener('keyup', function () {
                window.LaravelDataTables['clusters-table'].search(this.value).draw();
            });
        </script>
    @endpush

</x-default-layout>
