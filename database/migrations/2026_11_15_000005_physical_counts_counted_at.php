<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// CL-108: the POS count screen records when the goods were counted (count-time rule, same as ERP counts)
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_physical_counts', function (Blueprint $table) {
            $table->timestamp('counted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('product_physical_counts', fn (Blueprint $t) => $t->dropColumn('counted_at'));
    }
};
