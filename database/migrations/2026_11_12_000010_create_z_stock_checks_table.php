<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// CL-064: with real-time stock, each Z made after the switch is compared with what its sales moved one by one
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('z_stock_checks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('end_of_day_row_id')->unique();
            $table->unsignedBigInteger('branch_id')->index();
            $table->unsignedBigInteger('pos_machine_id');
            $table->unsignedBigInteger('end_of_day_id');
            $table->boolean('matched');
            $table->unsignedInteger('items_checked')->default(0);
            $table->json('differences')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('z_stock_checks');
    }
};
