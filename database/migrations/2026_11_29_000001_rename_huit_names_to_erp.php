<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Standard product naming: the ERP connection carries no client name. Renames the tables, columns, key names
// and key permissions created as "huit" (Nov 2026) to "erp". Existing keys keep working (same secret, renamed).
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('huit_api_logs') && !Schema::hasTable('erp_api_logs')) DB::statement('RENAME TABLE huit_api_logs TO erp_api_logs');
        if (Schema::hasColumn('companies', 'huit_feed_from')) DB::statement('ALTER TABLE companies RENAME COLUMN huit_feed_from TO erp_feed_from');
        if (Schema::hasColumn('branches', 'huit_feed_from')) DB::statement('ALTER TABLE branches RENAME COLUMN huit_feed_from TO erp_feed_from');
        if (Schema::hasColumn('end_of_days', 'huit_changed_at')) {
            DB::statement('ALTER TABLE end_of_days RENAME COLUMN huit_changed_at TO erp_changed_at');
            DB::statement('ALTER TABLE end_of_days RENAME INDEX eod_huit_changed_idx TO eod_erp_changed_idx');
        }
        if (Schema::hasColumn('personal_access_tokens', 'huit_allowed_ips')) DB::statement('ALTER TABLE personal_access_tokens RENAME COLUMN huit_allowed_ips TO erp_allowed_ips');
        if (Schema::hasColumn('personal_access_tokens', 'huit_label')) DB::statement('ALTER TABLE personal_access_tokens RENAME COLUMN huit_label TO erp_label');
        DB::table('personal_access_tokens')->where('name', 'huit')->update([
            'name' => 'erp',
            'abilities' => DB::raw("REPLACE(abilities, 'huit:', 'erp:')"),
        ]);
        DB::table('users')->where('email', 'like', 'huit-api-company-%@integration.invalid')->update([
            'name' => 'ERP API (integration)',
            'email' => DB::raw("REPLACE(email, 'huit-api-company-', 'erp-api-company-')"),
            'username' => DB::raw("REPLACE(username, 'huit-api-', 'erp-api-')"),
        ]);
        if (Schema::hasTable('price_change_logs')) DB::table('price_change_logs')->where('source', 'huit_api')->update(['source' => 'erp_api']);
    }

    public function down(): void
    {
        if (Schema::hasTable('erp_api_logs') && !Schema::hasTable('huit_api_logs')) DB::statement('RENAME TABLE erp_api_logs TO huit_api_logs');
        if (Schema::hasColumn('companies', 'erp_feed_from')) DB::statement('ALTER TABLE companies RENAME COLUMN erp_feed_from TO huit_feed_from');
        if (Schema::hasColumn('branches', 'erp_feed_from')) DB::statement('ALTER TABLE branches RENAME COLUMN erp_feed_from TO huit_feed_from');
        if (Schema::hasColumn('end_of_days', 'erp_changed_at')) {
            DB::statement('ALTER TABLE end_of_days RENAME COLUMN erp_changed_at TO huit_changed_at');
            DB::statement('ALTER TABLE end_of_days RENAME INDEX eod_erp_changed_idx TO eod_huit_changed_idx');
        }
        if (Schema::hasColumn('personal_access_tokens', 'erp_allowed_ips')) DB::statement('ALTER TABLE personal_access_tokens RENAME COLUMN erp_allowed_ips TO huit_allowed_ips');
        if (Schema::hasColumn('personal_access_tokens', 'erp_label')) DB::statement('ALTER TABLE personal_access_tokens RENAME COLUMN erp_label TO huit_label');
        DB::table('personal_access_tokens')->where('name', 'erp')->update(['name' => 'huit', 'abilities' => DB::raw("REPLACE(abilities, 'erp:', 'huit:')")]);
        DB::table('users')->where('email', 'like', 'erp-api-company-%@integration.invalid')->update([
            'name' => 'Huit API (integration)',
            'email' => DB::raw("REPLACE(email, 'erp-api-company-', 'huit-api-company-')"),
            'username' => DB::raw("REPLACE(username, 'erp-api-', 'huit-api-')"),
        ]);
    }
};
