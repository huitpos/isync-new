<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

// CL-036: create or revoke the ERP API key of a company (server side; the back office has the same).
class ErpApiKey extends Command
{
    protected $signature = 'erp:key {company_id} {--revoke : revoke all ERP keys of the company} {--write : allow commands (prices, DRs) as well as reading}';

    protected $description = 'Create (shown once) or revoke the ERP API key of a company';

    public function handle(): int
    {
        $user = self::integrationUser((int) $this->argument('company_id'));
        if ($this->option('revoke')) {
            $n = $user->tokens()->where('name', 'erp')->delete();
            $this->info("Revoked {$n} ERP key(s).");
            return self::SUCCESS;
        }
        $abilities = $this->option('write') ? ['erp:read', 'erp:write'] : ['erp:read'];
        $this->line($user->createToken('erp', $abilities)->plainTextToken);
        return self::SUCCESS;
    }

    // One inactive-for-login integration user per company carries the company's ERP keys.
    public static function integrationUser(int $companyId): User
    {
        return User::firstOrCreate(
            ['email' => "erp-api-company-{$companyId}@integration.invalid"],
            [
                'name' => 'ERP API (integration)',
                'username' => "erp-api-{$companyId}",
                'company_id' => $companyId,
                'password' => Hash::make(Str::random(64)), // nobody can log in with it
                'is_active' => 1,
            ]
        );
    }
}
