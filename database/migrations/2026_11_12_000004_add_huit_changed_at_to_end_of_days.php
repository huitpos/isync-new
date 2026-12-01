<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// CL-042: last time a Z or any of its parts (X readings, payments, discounts, items, departments) changed on the
// server. The Huit API orders and resends Zs by this, so a Z sent before its parts arrived comes again, same key.
return new class extends Migration
{
    protected $connection = 'transactional_db';

    public function up(): void
    {
        Schema::connection('transactional_db')->table('end_of_days', function (Blueprint $table) {
            $table->dateTime('huit_changed_at')->nullable();
            $table->index(['branch_id', 'huit_changed_at'], 'eod_huit_changed_idx');
        });
    }

    public function down(): void
    {
        Schema::connection('transactional_db')->table('end_of_days', function (Blueprint $table) {
            $table->dropIndex('eod_huit_changed_idx');
            $table->dropColumn('huit_changed_at');
        });
    }
};
