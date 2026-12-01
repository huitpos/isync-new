<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// CL-093: the ERP keeps the POS product code beside its items, so a code must belong to one product only.
// Codes are given as last + 1; two people saving at the same moment could get the same number. This lock refuses the second.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->unique(['company_id', 'code'], 'products_company_code_unique');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropUnique('products_company_code_unique');
        });
    }
};
