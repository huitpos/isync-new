<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * [CL-015] The cashier app sometimes sends zero amounts in scientific notation (for example
 * service_charge "0E-8", from Java BigDecimal). The API's number rules reject that, so the whole
 * record was refused (an order-station order never reached the cashier). This turns such values
 * into plain decimals (4 places) before validation. Other values are left untouched.
 * [CL-017] Also rounds amounts sent with more than 4 decimals (e.g. VATable 11.60714285714, from the
 * cashier completing an order-station order) to 4 decimals, the precision the database keeps; the
 * API refused them, so the order stayed "pending" on the cashier list after it was paid. Each rounding
 * is written to the server log.
 */
class NormalizeScientificNumbers
{
    public function handle(Request $request, Closure $next)
    {
        $data = $request->all();
        $changed = false;

        $rounded = [];
        array_walk_recursive($data, function (&$value, $key) use (&$changed, &$rounded) {
            if (is_string($value) && preg_match('/^-?\d+(\.\d+)?[eE][-+]?\d+$/', $value)) {
                $value = number_format((float) $value, 4, '.', '');
                $changed = true;
            } elseif ((is_string($value) && preg_match('/^-?\d+\.\d{5,}$/', $value))
                || (is_float($value) && preg_match('/\.\d{5,}$/', (string) $value))) {
                $rounded[$key] = $value;
                $value = number_format(round((float) $value, 4), 4, '.', '');
                $changed = true;
            }
        });
        if ($rounded) {
            \Illuminate\Support\Facades\Log::info('API amounts rounded to 4 decimals', ['path' => $request->path(), 'values' => $rounded]);
        }

        if ($changed) {
            $request->replace($data);
            if ($request->isJson()) {
                $request->json()->replace($data);
            }
        }

        return $next($request);
    }
}
