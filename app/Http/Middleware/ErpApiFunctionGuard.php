<?php

namespace App\Http\Middleware;

use App\Models\Company;
use App\Support\ErpFunctions;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

// CL-155: one writer per function. When a company has a function set to "done in the POS" (switch OFF on the
// ERP API Key page), the ERP may still READ it, but its writes for that function are refused, so the same
// delivery, transfer, count, price or item can never be saved twice (once in the back office and once by the ERP).
// The mirror of ErpFunctionLock (CL-103), which blocks the back office when a function is done in the ERP.
class ErpApiFunctionGuard
{
    public function handle(Request $request, Closure $next, string $function)
    {
        if (!in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            $company = Company::find((int) $request->attributes->get('erp_company_id'));
            if ($company && !ErpFunctions::inErp($company, $function)) {
                Log::info('ERP write refused: done in the POS', ['company_id' => $company->id, 'function' => $function, 'path' => $request->path()]);
                return response()->json([
                    'success' => false,
                    'message' => ErpFunctions::LIST[$function] . ' are done in the POS back office for this company, so the ERP cannot save them. Nothing was changed. (POS: Settings → ERP API Key → Done in the ERP)',
                    'function' => $function,
                ], 409);
            }
        }
        return $next($request);
    }
}
