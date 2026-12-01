<?php

namespace App\Http\Controllers\Company;

use App\Console\Commands\ErpApiKey;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// CL-036: company admin creates / revokes the company's ERP API key. A new key is shown ONCE.
class ErpApiController extends Controller
{
    private function authorise(): void
    {
        $user = auth()->user();
        abort_unless($user && ($user->hasRole('company_admin') || $user->hasRole('super_admin')), 403);
    }

    public function index(Request $request)
    {
        $this->authorise();
        $company = $request->attributes->get('company');
        $user = ErpApiKey::integrationUser($company->id);
        $keys = $user->tokens()->where('name', 'erp')->orderByDesc('id')->get();
        $branches = DB::table('branches')->where('company_id', $company->id)->whereNull('deleted_at')->orderBy('code')->get(['id', 'code', 'name', 'erp_feed_from']); // CL-047
        $myAddress = $request->ip(); // CL-044: shown so the admin can copy the head-office address
        return view('company.erpApi.index', compact('company', 'keys', 'branches', 'myAddress'));
    }

    // CL-044: limit a key to given internet addresses (empty = any)
    public function addresses(Request $request, $companySlug, $key)
    {
        $this->authorise();
        $company = $request->attributes->get('company');
        $request->validate(['erp_allowed_ips' => ['nullable', 'string', 'max:255']]);
        $ips = array_values(array_filter(array_map('trim', explode(',', (string) $request->input('erp_allowed_ips')))));
        foreach ($ips as $ip) {
            $plain = explode('/', $ip)[0];
            if (!filter_var($plain, FILTER_VALIDATE_IP)) {
                return back()->withErrors(['erp_allowed_ips' => "Not an internet address: $ip"]);
            }
        }
        $userIds = \App\Models\User::where('company_id', $company->id)->pluck('id');
        $updated = DB::table('personal_access_tokens')->where('id', (int) $key)->where('name', 'erp')
            ->where('tokenable_type', \App\Models\User::class)->whereIn('tokenable_id', $userIds)
            ->update(['erp_allowed_ips' => $ips ? implode(', ', $ips) : null]);
        abort_unless($updated !== false, 404);
        Log::info('ERP API key addresses set', ['company_id' => $company->id, 'key_id' => (int) $key, 'ips' => $ips, 'by' => auth()->id()]);
        return redirect()->route('company.erp-api.index', ['companySlug' => $company->slug])->with('success', 'Allowed addresses saved.');
    }

    // CL-103: which back-office functions are done in the ERP
    public function functions(Request $request, $companySlug)
    {
        $this->authorise();
        $company = $request->attributes->get('company');
        $set = [];
        foreach (array_keys(\App\Support\ErpFunctions::LIST) as $k) $set[$k] = $request->boolean("erp_fn.$k");
        $before = \App\Support\ErpFunctions::all($company);
        DB::table('companies')->where('id', $company->id)->update(['erp_functions' => json_encode($set), 'updated_at' => now()]);
        Log::info('ERP functions changed', ['company_id' => $company->id, 'before' => $before, 'after' => $set, 'by' => auth()->id()]);
        return redirect()->route('company.erp-api.index', ['companySlug' => $company->slug])->with('success', 'Saved: which functions are done in the ERP.');
    }

    // CL-096: rename a key
    public function label(Request $request, $companySlug, $key)
    {
        $this->authorise();
        $company = $request->attributes->get('company');
        $request->validate(['erp_label' => ['required', 'string', 'max:60']]);
        ErpApiKey::integrationUser($company->id)->tokens()->where('name', 'erp')->where('id', (int) $key)
            ->update(['erp_label' => trim($request->input('erp_label'))]);
        Log::info('ERP API key named', ['company_id' => $company->id, 'key_id' => (int) $key, 'label' => $request->input('erp_label'), 'by' => auth()->id()]);
        return redirect()->route('company.erp-api.index', ['companySlug' => $company->slug])->with('success', 'Key name saved.');
    }

    // CL-047: set each branch's feed start date (empty = that branch is closed)
    public function feedFrom(Request $request)
    {
        $this->authorise();
        $company = $request->attributes->get('company');
        $request->validate(['feed' => ['array'], 'feed.*' => ['nullable', 'date']]);
        foreach ((array) $request->input('feed', []) as $branchId => $date) {
            DB::table('branches')->where('company_id', $company->id)->where('id', (int) $branchId)->update(['erp_feed_from' => $date ?: null]);
        }
        Log::info('ERP feed start dates set', ['company_id' => $company->id, 'feed' => $request->input('feed'), 'by' => auth()->id()]);
        return redirect()->route('company.erp-api.index', ['companySlug' => $company->slug])->with('success', 'Feed start dates saved.');
    }

    public function store(Request $request)
    {
        $this->authorise();
        $company = $request->attributes->get('company');
        $request->validate(['erp_label' => ['required', 'string', 'max:60']]); // CL-096: which module uses this key
        $abilities = $request->boolean('write') ? ['erp:read', 'erp:write'] : ['erp:read'];
        $newToken = ErpApiKey::integrationUser($company->id)->createToken('erp', $abilities);
        $newToken->accessToken->forceFill(['expires_at' => now()->addYear(), 'erp_label' => trim($request->input('erp_label'))])->save(); // CL-047: keys expire after a year
        $plain = $newToken->plainTextToken;
        Log::info('ERP API key created', ['company_id' => $company->id, 'by' => auth()->id(), 'abilities' => $abilities, 'label' => $request->input('erp_label')]);
        return redirect()->route('company.erp-api.index', ['companySlug' => $company->slug])->with('erp_new_key', $plain);
    }

    public function destroy(Request $request, string $companySlug, string $keyId)
    {
        $this->authorise();
        $company = $request->attributes->get('company');
        ErpApiKey::integrationUser($company->id)->tokens()->where('name', 'erp')->where('id', $keyId)->delete();
        Log::info('ERP API key revoked', ['company_id' => $company->id, 'key_id' => $keyId, 'by' => auth()->id()]);
        return redirect()->route('company.erp-api.index', ['companySlug' => $company->slug])->with('success', 'Key revoked. ERP can no longer use it.');
    }
}
