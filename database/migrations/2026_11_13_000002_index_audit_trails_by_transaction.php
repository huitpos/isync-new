<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// CL-078: the charge and SI logs look up each sale's void/return entries in the audit trail; this keeps that quick on years of data
return new class extends Migration
{
    protected $connection = 'transactional_db';

    public function up(): void
    {
        Schema::connection('transactional_db')->table('audit_trails', function (Blueprint $table) {
            $table->index(['branch_id', 'pos_machine_id', 'transaction_id'], 'audit_trails_branch_machine_tx');
        });
    }

    public function down(): void
    {
        Schema::connection('transactional_db')->table('audit_trails', function (Blueprint $table) {
            $table->dropIndex('audit_trails_branch_machine_tx');
        });
    }
};
