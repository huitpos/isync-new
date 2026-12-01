{{ $errors }}

<form action="{{ route('company.products.import', ['companySlug' => $company->slug]) }}" method="post" enctype="multipart/form-data">
    @csrf
    <input type="file" name="file">
    <button type="submit">Upload & Import</button>
</form>
{{-- CL-116: what happened to the rows of recent imports (newest first) --}}
@php($importResults = \Illuminate\Support\Facades\DB::table('product_import_results')->where('company_id', $company->id)->orderByDesc('id')->limit(200)->get())
@if ($importResults->isNotEmpty())
    <h3 style="margin-top:24px">Recent import results (last 200 rows)</h3>
    <p>Rows that are skipped were not imported: fix them in the file or use the existing item.</p>
    <table border="1" cellpadding="4" cellspacing="0">
        <tr><th>Time</th><th>Item name</th><th>Result</th><th>Reason</th></tr>
        @foreach ($importResults as $r)
            <tr><td>{{ $r->created_at }}</td><td>{{ $r->name }}</td><td>{{ $r->result }}</td><td>{{ $r->reason }}</td></tr>
        @endforeach
    </table>
@endif
