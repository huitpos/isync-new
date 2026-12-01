<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// CL-073: each branch's charges get their own running number (0001, 0002 ...) for billing and collection
return new class extends Migration
{
    protected $connection = 'transactional_db';

    public function up(): void
    {
        Schema::connection('transactional_db')->table('transactions', function (Blueprint $table) {
            $table->unsignedInteger('charge_number')->nullable()->after('control_number');
            $table->index(['branch_id', 'charge_number']);
        });
    }

    public function down(): void
    {
        Schema::connection('transactional_db')->table('transactions', function (Blueprint $table) {
            $table->dropIndex(['branch_id', 'charge_number']);
            $table->dropColumn('charge_number');
        });
    }
};
