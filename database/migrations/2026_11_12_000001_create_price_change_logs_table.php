<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// CL-031: one row for every selling-price change (company SRP or a branch price), from receiving or head office.
// This is the feed Huit reads for its "price changed - please review" alert.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('price_change_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id')->index();
            $table->unsignedBigInteger('branch_id')->nullable()->index(); // null = company SRP
            $table->decimal('old_price', 15, 4)->nullable();
            $table->decimal('new_price', 15, 4)->nullable();
            $table->decimal('cost', 15, 4)->nullable();        // company cost at the time
            $table->decimal('basis_cost', 15, 4)->nullable();  // cost the new price is based on
            $table->string('source', 30);                       // receiving | head_office | huit_api
            $table->unsignedBigInteger('purchase_delivery_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('note')->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('price_change_logs');
    }
};
