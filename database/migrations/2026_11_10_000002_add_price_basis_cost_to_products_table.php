<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

// [CL-014] The cost the current selling prices were based on. A delivery raises prices only when
// its cost is above this basis (then the basis moves up to that cost). Starts equal to products.cost.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->decimal('price_basis_cost', 15, 4)->nullable()->after('cost');
        });
        DB::table('products')->update(['price_basis_cost' => DB::raw('cost')]);
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('price_basis_cost');
        });
    }
};
