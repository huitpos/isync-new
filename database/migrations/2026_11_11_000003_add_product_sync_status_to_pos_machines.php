<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// CL-022: each machine reports when it last downloaded products/prices, so Huit can see machines with old prices.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_machines', function (Blueprint $table) {
            $table->timestamp('last_product_sync_at')->nullable();          // server time (Manila) the report arrived
            $table->string('last_product_sync_device_at')->nullable();      // machine's own clock at download
            $table->unsignedInteger('last_product_sync_items')->nullable(); // items received in that download
            $table->string('last_product_sync_type', 20)->nullable();       // hourly | opening | manual
            $table->string('app_version', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pos_machines', function (Blueprint $table) {
            $table->dropColumn(['last_product_sync_at', 'last_product_sync_device_at', 'last_product_sync_items', 'last_product_sync_type', 'app_version']);
        });
    }
};
