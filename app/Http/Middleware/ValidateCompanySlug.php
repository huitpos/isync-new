<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

use App\Models\Company;
use App\Models\Branch;
use App\Models\Permission;
class ValidateCompanySlug
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $companySlug = $request->route('companySlug');
        $branchSlug = $request->route('branchSlug');

        $route = $request->route()->getName();
        $sitePermissions = Permission::whereNot('route', null)->pluck('route')->toArray();

        /** @var \App\Models\User */
        $user = auth()->user();

        $roles = $user->roles;

        $permissions = collect();
        foreach ($roles as $role) {
            $permissions = $permissions->merge($role->permissions);
        }

        $permissions = $permissions->unique('id');

        $companyUserPermissions = $permissions->where('level', 'company_user');
        $branchUserPermissions = $permissions->where('level', 'branch_user');

        $companyFirstRoute = $permissions->where('route', '!=', null)->where('level', 'company_user')->pluck('route')->first();
        $branchFirstRoute = $permissions->where('route', '!=', null)->where('level', 'branch_user')->pluck('route')->first();

        $permissionNames = $permissions->pluck('name')->toArray();
        $permissionRoutes = $permissions->pluck('route')->toArray();
        $request->attributes->add(['permissionNames' => $permissionNames]);
        $request->attributes->add(['companyPermissionCount' => $companyUserPermissions->count()]);
        $request->attributes->add(['branchPermissionCount' => $branchUserPermissions->count()]);
        $request->attributes->add(['companyFirstRoute' => $companyFirstRoute]);

        $branches = $user->activeBranches->pluck('id')->toArray();

        if ( in_array($route, $sitePermissions) && !in_array($route, $permissionRoutes)) {
            // explode $route. get first part if "branch" or "company"
            $routeParts = explode('.', $route);
            if (in_array($routeParts[0], ['branch'])) {
                if ($branchFirstRoute) {
                    return redirect()->route($branchFirstRoute, [
                        'companySlug' => $companySlug,
                        'branchSlug' => $branchSlug
                    ]);
                }
            }
            
            abort(403, 'Unauthorized action.');
        }

        if ($companySlug) {
            // Check if the company with this slug exists
            $company = Company::where('slug', $companySlug)
                ->where('id', $user->company_id)
                ->first();

            if (!$company) {
                return abort(404, 'Company not found');
            }

            if ($company->status !== 'active') {
                return abort(403, 'Access denied! You no longer have access to your account. For further assistance, please contact iSync support.');
            }

            // Pass the company data to the request for later use if needed
            $request->attributes->add(['company' => $company]);

            // CL-080: a branch / machine / product picked in the address or a form must be a plain number
            // and belong to THIS company - otherwise a user could read another branch's or company's data.
            if ($bad = self::foreignId($request, $company)) {
                abort(404, $bad . ' not found');
            }

            $branchSlug = $request->route('branchSlug');

            if ($branchSlug) {
                $branch  = Branch::where([
                    'slug' => $branchSlug
                ])
                ->whereIn('id', $branches)
                ->first();

                if (!$branch) {
                    return abort(404, 'Branch not found');
                }

                $request->attributes->add(['branch' => $branch]);

                return $next($request);
            }
        }

        return $next($request);
    }

    // CL-080: returns the name of the first field that is not a number or not this company's, else null
    private static function foreignId(Request $request, Company $company): ?string
    {
        $checks = [
            'branch_id' => fn ($ids) => \Illuminate\Support\Facades\DB::table('branches')->where('company_id', $company->id)->whereIn('id', $ids)->count(),
            'machine_id' => fn ($ids) => \Illuminate\Support\Facades\DB::table('pos_machines')->join('branches', 'branches.id', '=', 'pos_machines.branch_id')
                ->where('branches.company_id', $company->id)->whereIn('pos_machines.id', $ids)->count(),
            'pos_machine_id' => fn ($ids) => \Illuminate\Support\Facades\DB::table('pos_machines')->join('branches', 'branches.id', '=', 'pos_machines.branch_id')
                ->where('branches.company_id', $company->id)->whereIn('pos_machines.id', $ids)->count(),
            'product_id' => fn ($ids) => \Illuminate\Support\Facades\DB::table('products')->where('company_id', $company->id)->whereIn('id', $ids)->count(),
        ];
        foreach ($checks as $field => $count) {
            if (!$request->has($field)) continue;
            $values = collect((array) $request->input($field))->filter(fn ($v) => $v !== null && $v !== '');
            if ($values->isEmpty()) continue;
            if ($values->contains(fn ($v) => !is_scalar($v) || !ctype_digit((string) $v))) return $field;
            $ids = $values->map(fn ($v) => (int) $v)->unique()->values()->all();
            if ($count($ids) !== count($ids)) return $field;
        }
        return null;
    }
}