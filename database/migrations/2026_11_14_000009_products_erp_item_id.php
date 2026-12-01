<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// CL-099: items created by the ERP keep the ERP's own item id (sending it again never creates a second item)
// and who approved them.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('erp_item_id', 100)->nullable();
            $table->string('erp_approved_by')->nullable();
            $table->unique(['company_id', 'erp_item_id'], 'products_company_erp_item_unique');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropUnique('products_company_erp_item_unique');
            $table->dropColumn(['erp_item_id', 'erp_approved_by']);
        });
    }
};
