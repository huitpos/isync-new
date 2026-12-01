<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * [CL-018] Writes every refused API call (422 validation errors) to the server log with the reason
 * and the field values involved, so silent rejections (orders, department totals...) can be traced.
 */
class LogApiRejections
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);

        if ($response->getStatusCode() === 422) {
            $body = json_decode($response->getContent(), true);
            $errors = $body['data'] ?? $body['errors'] ?? $body;
            $fields = is_array($errors) ? array_keys($errors) : [];
            $input = $request->all();
            Log::warning('API call refused (422)', [
                'path' => $request->path(),
                'pos_machine_id' => $input['pos_machine_id'] ?? null,
                'errors' => $errors,
                'sent' => array_intersect_key($input, array_flip($fields)),
            ]);
        }

        // [CL-046] server errors were answered to the machine but never written to the server log
        if ($response->getStatusCode() >= 500 && str_starts_with($request->path(), 'api/')) {
            $body = json_decode($response->getContent(), true);
            Log::error('API call failed (' . $response->getStatusCode() . ')', [
                'path' => $request->path(),
                'pos_machine_id' => $request->input('pos_machine_id'),
                'message' => is_array($body) ? substr(json_encode($body['data'] ?? $body['message'] ?? $body), 0, 1000) : substr((string) $response->getContent(), 0, 300),
            ]);
        }

        // [CL-040] many save calls answer OK but list lines they did NOT save under data.failed_requests;
        // the app then marks them sent and they are lost. Log those too, so a silent drop is visible.
        if ($response->getStatusCode() === 200 && str_starts_with($request->path(), 'api/')) {
            $body = json_decode($response->getContent(), true);
            $failed = is_array($body) ? ($body['data']['failed_requests'] ?? null) : null;
            if (!empty($failed)) {
                Log::warning('API lines not saved (answered OK)', [
                    'path' => $request->path(),
                    'pos_machine_id' => $request->input('pos_machine_id') ?? ($failed[0]['pos_machine_id'] ?? null),
                    'count' => count($failed),
                    'first' => $failed[0] ?? null,
                ]);
            }
        }

        return $response;
    }
}
