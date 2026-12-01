<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// [CL-008] Which terminal a stock change came from, so the same Z number from two terminals
// is not mistaken for one already applied. Index speeds up the "already applied" check.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_count_logs', function (Blueprint $table) {
            $table->unsignedBigInteger('pos_machine_id')->nullable()->after('object_type');
            $table->index(['branch_id', 'product_id', 'object_type', 'object_id'], 'pcl_guard_index');
        });
    }

    public function down(): void
    {
        Schema::table('product_count_logs', function (Blueprint $table) {
            $table->dropIndex('pcl_guard_index');
            $table->dropColumn('pos_machine_id');
        });
    }
};
