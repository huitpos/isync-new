<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

// CL-036: the ERP API door. Only a ERP key (token named "erp") gets in; it must have the ability
// the route needs (erp:read or erp:write); the company comes from the key, never from the request.
// Every call is logged in erp_api_logs.
class ErpApiAuth
{
    public function handle(Request $request, Closure $next, string $ability = 'read'): Response
    {
        $start = microtime(true);
        $token = $request->bearerToken() ? PersonalAccessToken::findToken($request->bearerToken()) : null;
        $valid = $token
            && $token->name === 'erp'
            && (!$token->expires_at || $token->expires_at->isFuture())
            && $token->can('erp:' . $ability)
            && $token->tokenable instanceof User
            && $token->tokenable->is_active;

        if (!$valid) {
            $response = response()->json(['success' => false, 'message' => 'Not authorised for the ERP API.'], 401);
            $this->log($request, $token, null, $response, $start, 'refused');
            return $response;
        }

        // CL-044: no browser calls (a browser always sends Origin on a cross-site call; a Mac program does not)
        if ($request->headers->has('Origin')) {
            $response = response()->json(['success' => false, 'message' => 'Browser calls are not allowed on the ERP API.'], 403);
            $this->log($request, $token, null, $response, $start, 'browser refused');
            return $response;
        }
        // CL-044: key limited to given internet addresses, if set on the ERP API Key page
        $allowed = array_filter(array_map('trim', explode(',', (string) ($token->erp_allowed_ips ?? ''))));
        if ($allowed && !\Symfony\Component\HttpFoundation\IpUtils::checkIp((string) $request->ip(), $allowed)) {
            $response = response()->json(['success' => false, 'message' => 'This key is not allowed from this internet address.'], 403);
            $this->log($request, $token, null, $response, $start, 'address refused');
            return $response;
        }

        $companyId = (int) $token->tokenable->company_id;
        $request->attributes->set('erp_company_id', $companyId);
        $request->attributes->set('erp_token_id', $token->id);
        $token->forceFill(['last_used_at' => now()])->saveQuietly();

        $response = $next($request);
        $this->log($request, $token, $companyId, $response, $start);
        return $response;
    }

    private function log(Request $request, $token, $companyId, $response, float $start, ?string $note = null): void
    {
        $records = null;
        $data = json_decode($response->getContent() ?: 'null', true);
        if (is_array($data) && isset($data['count'])) {
            $records = (int) $data['count'];
        }
        DB::table('erp_api_logs')->insert([
            'token_id' => $token?->id,
            'company_id' => $companyId,
            'method' => $request->method(),
            'path' => substr($request->path(), 0, 191),
            'status' => $response->getStatusCode(),
            'ip' => $request->ip(),
            'duration_ms' => (int) round((microtime(true) - $start) * 1000),
            'records' => $records,
            'note' => $note,
            'created_at' => now(),
        ]);
    }
}
