<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// CL-092: an audit entry listing several long item names (e.g. a discount on 2 items) is longer than 191 characters;
// the whole upload batch from the machine then failed (500) and the machine kept retrying. Text column fits any length.
return new class extends Migration
{
    protected $connection = 'transactional_db';

    public function up(): void
    {
        DB::connection('transactional_db')->statement('ALTER TABLE audit_trails MODIFY description TEXT NULL');
    }

    public function down(): void
    {
        DB::connection('transactional_db')->statement('ALTER TABLE audit_trails MODIFY description VARCHAR(191) NULL');
    }
};
