<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

// CL-036: a ERP key may only be used on /api/erp/*; it can never upload sales, Z readings etc.
class BlockErpTokensOutsideErpApi
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!$request->is('api/erp/*') && $request->bearerToken()) { // CL-052
            $token = PersonalAccessToken::findToken($request->bearerToken());
            if ($token && $token->name === 'erp') {
                return response()->json(['success' => false, 'message' => 'An ERP API key cannot be used here.'], 403);
            }
        }
        return $next($request);
    }
}
