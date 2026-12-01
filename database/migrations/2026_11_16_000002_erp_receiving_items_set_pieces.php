<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// CL-110b: a set line keeps how its cost was shared over the pieces, and flags a piece whose share is above its base cost
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('erp_receiving_items', function (Blueprint $table) {
            $table->json('set_pieces')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('erp_receiving_items', fn (Blueprint $t) => $t->dropColumn('set_pieces'));
    }
};
