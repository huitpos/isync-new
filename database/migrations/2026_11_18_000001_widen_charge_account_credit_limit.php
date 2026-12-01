<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// CL-135: credit_limit was double(8,2) (max 999,999.99); Huit has accounts with 3,000,000 and 4,000,000 limits.
// Same type as charge_account_limit_changes.old_limit/new_limit.
return new class extends Migration {
    public function up(): void
    {
        DB::statement('ALTER TABLE charge_accounts MODIFY credit_limit DECIMAL(15,2) NOT NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE charge_accounts MODIFY credit_limit DOUBLE(8,2) NOT NULL');
    }
};
