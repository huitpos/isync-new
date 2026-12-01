<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// CL-095: the paid unit cost the ERP agreed prices on (free goods make unit_cost an average)
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('erp_receiving_items', function (Blueprint $table) {
            $table->double('basis_cost', 15, 4)->nullable()->after('unit_cost');
        });
    }

    public function down(): void
    {
        Schema::table('erp_receiving_items', function (Blueprint $table) {
            $table->dropColumn('basis_cost');
        });
    }
};
