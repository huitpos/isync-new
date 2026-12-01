<x-default-layout>
    @section('title')
        ERP API key
    @endsection

    {{-- CL-036 --}}
    <div class="card">
        <div class="card-body py-4">
            <p>An ERP API key lets your ERP read this company's POS data (Z readings, X readings and cash, later sales and stock) and, if allowed, send commands (prices, deliveries). Address: <code>{{ url('/api/erp/v1') }}</code>. Keep the key secret: enter it only in your ERP's protected settings. Companies without an ERP do not need a key; the reports in the back office give the same data.</p>

            @if (session('erp_new_key'))
                <div class="alert alert-warning">
                    <div class="fw-bold mb-2">New key — copy it now into your ERP. It will not be shown again.</div>
                    <input type="text" readonly class="form-control font-monospace" value="{{ session('erp_new_key') }}" onclick="this.select()"/>
                </div>
            @endif

            {{-- CL-044 --}}
            <div class="alert alert-light mb-6">Your current internet address: <strong>{{ $myAddress }}</strong>. Open this page from the computer that runs the ERP check (head office) and copy this address into "Only from address" to limit the key to it. Leave it empty to allow any address. Browser calls to the ERP API are always refused.</div>

            {{-- CL-103: per-function switch --}}
            @php($erpFn = \App\Support\ErpFunctions::all($company))
            <form method="POST" action="{{ route('company.erp-api.functions', ['companySlug' => $company->slug]) }}" class="mb-8">
                @csrf
                <label class="form-label fw-bold">Done in the ERP</label>
                <div class="form-text mb-2">Tick a function to have it done in your ERP and sent here through the ERP link; its back-office screens can then be viewed and printed but not saved. Leave everything unticked if you have no ERP (the POS does it all).</div>
                <table class="table table-sm align-middle" style="max-width: 620px">
                    @foreach (\App\Support\ErpFunctions::LIST as $k => $label)
                        <tr>
                            <td style="width: 60px">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" role="switch" name="erp_fn[{{ $k }}]" value="1" id="erp_fn_{{ $k }}" @checked($erpFn[$k])/>
                                </div>
                            </td>
                            <td><label for="erp_fn_{{ $k }}">{{ $label }}</label></td>
                            <td class="text-muted">{{ $erpFn[$k] ? 'Done in the ERP' : 'Done in the POS' }}</td>
                        </tr>
                    @endforeach
                </table>
                <button type="submit" class="btn btn-sm btn-primary">Save</button>
            </form>

            {{-- CL-047: feed start date per branch --}}
            <form method="POST" action="{{ route('company.erp-api.feed-from', ['companySlug' => $company->slug]) }}" class="mb-6">
                @csrf
                <label class="form-label fw-bold">Feed starts from (business date), per branch</label>
                <div class="form-text mb-2">The ERP receives a branch's data only from this day on. Set it to the day the updated POS went live at that branch. Empty = that branch sends nothing.</div>
                <table class="table table-sm" style="max-width: 520px">
                    @foreach ($branches as $b)
                        <tr><td>{{ $b->code }}</td><td>{{ $b->name }}</td>
                            <td><input type="date" name="feed[{{ $b->id }}]" class="form-control form-control-sm" value="{{ $b->erp_feed_from ? substr($b->erp_feed_from, 0, 10) : '' }}"/></td></tr>
                    @endforeach
                </table>
                <button type="submit" class="btn btn-secondary">Save dates</button>
            </form>

            <form method="POST" action="{{ route('company.erp-api.store', ['companySlug' => $company->slug]) }}" class="mb-6">
                @csrf
                <div class="mb-3" style="max-width: 320px">
                    <label class="form-label" for="erp_label">Key name (which ERP module uses it)</label>
                    <input type="text" name="erp_label" id="erp_label" class="form-control" maxlength="60" required placeholder="e.g. Cashier, ERP Receiving"/>
                </div>
                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" name="write" value="1" id="write">
                    <label class="form-check-label" for="write">Also allow sending receivings and prices (write) — otherwise read only</label>
                </div>
                <button type="submit" class="btn btn-primary disable-on-click">Create new key</button>
            </form>

            <table class="table">
                <thead><tr><th>Key</th><th>Name</th><th>Allowed</th><th>Created</th><th>Expires</th><th>Last used</th><th>Only from address (CL-044)</th><th></th></tr></thead>
                <tbody>
                @forelse ($keys as $key)
                    <tr>
                        <td>#{{ $key->id }}</td>
                        <td>{{-- CL-096 --}}
                            <form method="POST" action="{{ route('company.erp-api.label', ['companySlug' => $company->slug, 'key' => $key->id]) }}" class="d-flex gap-2">
                                @csrf
                                <input type="text" name="erp_label" class="form-control form-control-sm" style="min-width: 140px" maxlength="60" required placeholder="name this key" value="{{ $key->erp_label }}"/>
                                <button type="submit" class="btn btn-sm btn-light">Save name</button>
                            </form>
                        </td>
                        <td>{{ implode(', ', $key->abilities ?? []) }}</td>
                        <td>{{ $key->created_at }}</td>
                        <td>{{ $key->expires_at ?? 'never' }}</td>
                        <td>{{ $key->last_used_at ?? 'never' }}</td>
                        <td>
                            <form method="POST" action="{{ route('company.erp-api.addresses', ['companySlug' => $company->slug, 'key' => $key->id]) }}" class="d-flex gap-2">
                                @csrf
                                <input type="text" name="erp_allowed_ips" class="form-control form-control-sm" style="min-width: 180px" placeholder="any address" value="{{ $key->erp_allowed_ips }}"/>
                                <button type="submit" class="btn btn-sm btn-light">Save address</button>
                            </form>
                        </td>
                        <td>
                            <form method="POST" action="{{ route('company.erp-api.destroy', ['companySlug' => $company->slug, 'key' => $key->id]) }}" onsubmit="return confirm('Revoke this key? ERP will stop working until a new key is entered.');">
                                @csrf @method('DELETE')
                                <button type="submit" class="btn btn-sm btn-danger">Revoke</button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="8">No key yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
</x-default-layout>
