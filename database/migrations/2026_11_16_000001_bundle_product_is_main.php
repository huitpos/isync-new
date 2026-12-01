<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// CL-110: the main piece of a set takes the remainder of the set cost on delivery (the other pieces keep their cost)
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bundle_product', function (Blueprint $table) {
            $table->boolean('is_main')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('bundle_product', fn (Blueprint $t) => $t->dropColumn('is_main'));
    }
};
