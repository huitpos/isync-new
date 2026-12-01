<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// CL-059: real-time stock. Sales completed (or charged) from this moment move stock one by one; Zs for business
// days before it keep deducting at the Z as before. Empty = the old way (stock moves at the Z only).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dateTime('stock_per_sale_from')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('stock_per_sale_from');
        });
    }
};
