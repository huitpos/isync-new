<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// CL-097: the ERP sends the cost each current price was set on (base cost), once at go-live or when needed.
// Sets the base cost only; no selling price changes.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('erp_base_cost_loads', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('erp_reference', 100);
            $table->string('approved_by')->nullable();
            $table->integer('lines')->default(0);
            $table->integer('changed')->default(0);
            $table->timestamps();
            $table->unique(['company_id', 'erp_reference']);
        });
        Schema::create('erp_base_cost_load_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('erp_base_cost_load_id');
            $table->unsignedBigInteger('product_id');
            $table->double('old_base_cost', 15, 4)->nullable();
            $table->double('new_base_cost', 15, 4);
            $table->timestamps();
            $table->index('erp_base_cost_load_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('erp_base_cost_load_items');
        Schema::dropIfExists('erp_base_cost_loads');
    }
};
