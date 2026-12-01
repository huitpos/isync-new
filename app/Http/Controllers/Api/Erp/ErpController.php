<?php

namespace App\Http\Controllers\Api\Erp;

use App\Http\Controllers\Controller;
use App\Models\Company;
use Illuminate\Http\Request;

// CL-036: ERP API, version 1. Answers are JSON: {success, data, count?, server_time}.
class ErpController extends Controller
{
    public const API_VERSION = '1.0';

    protected function companyId(Request $request): int
    {
        return (int) $request->attributes->get('erp_company_id');
    }

    // CL-047: feed start date PER BRANCH: [branch_id => 'Y-m-d']; a branch without a date is closed (sends nothing)
    protected function branchFeedFrom(Request $request): array
    {
        return \Illuminate\Support\Facades\DB::table('branches')->where('company_id', $this->companyId($request))
            ->whereNotNull('erp_feed_from')->pluck('erp_feed_from', 'id')
            ->map(fn ($d) => substr((string) $d, 0, 10))->all();
    }

    protected function ok($data, ?int $count = null, array $extra = [])
    {
        return response()->json(array_merge([
            'success' => true,
            'api_version' => self::API_VERSION,
            'server_time' => now()->format('Y-m-d H:i:s'), // Manila time
            'count' => $count,
            'data' => $data,
        ], $extra));
    }

    // GET /api/erp/v1/ping  - checks the key and shows which company it belongs to
    public function ping(Request $request)
    {
        $company = Company::find($this->companyId($request));
        $token = \Laravel\Sanctum\PersonalAccessToken::find($request->attributes->get('erp_token_id'));
        $exp = $token?->expires_at;
        return $this->ok([
            'company' => ['id' => $company?->id, 'name' => $company?->company_name, 'trade_name' => $company?->trade_name],
            // CL-047: each branch's feed start date (null = closed: none of its data is sent)
            'branches' => $company ? $company->branches()->get(['id', 'name', 'code', 'erp_feed_from'])
                ->map(fn ($b) => ['id' => $b->id, 'name' => $b->name, 'code' => $b->code,
                    'feed_from' => $b->erp_feed_from ? substr((string) $b->erp_feed_from, 0, 10) : null])->values()->toArray() : [],
            // CL-047: this key's expiry and a warning from 30 days before
            'key_expires_at' => $exp ? $exp->format('Y-m-d H:i:s') : null,
            'key_name' => $token?->erp_label, // CL-096
            'key_warning' => ($exp && $exp->lte(now()->addDays(30))) ? 'This key expires on ' . $exp->format('Y-m-d') . '. Create a new key on the ERP API Key page and replace it in your ERP.' : null,
        ]);
    }
}
