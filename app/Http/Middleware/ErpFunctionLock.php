<?php

namespace App\Http\Middleware;

use App\Support\ErpFunctions;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

// CL-103: blocks saving on a back-office screen whose function the company has set to "done in the ERP".
// Viewing and printing stay open.
class ErpFunctionLock
{
    public function handle(Request $request, Closure $next, string $function)
    {
        if (!in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            $company = $request->attributes->get('company');
            if (ErpFunctions::inErp($company, $function)) {
                Log::info('Back-office save refused: done in the ERP', ['company_id' => $company->id ?? null, 'function' => $function, 'path' => $request->path(), 'user_id' => auth()->id()]);
                return redirect()->back()->withInput()->with('error', ErpFunctions::message($function));
            }
        }
        return $next($request);
    }
}
