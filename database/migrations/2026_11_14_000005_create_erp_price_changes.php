<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// CL-094: selling prices agreed in the ERP (Hernando Nov 14). Two kinds:
//  receiving  - agreed branch prices sent on the lines of an ERP receiving (option A: stock and prices together)
//  price      - price-only message (branch competitive request, or an announced increase with an effective time)
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('erp_price_changes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('kind', 12);                      // receiving | price
            $table->string('erp_reference', 100);
            $table->unsignedBigInteger('erp_receiving_id')->nullable();
            $table->string('approved_by')->nullable();
            $table->string('reason', 500)->nullable();
            $table->timestamp('effective_at')->nullable();    // null = at once
            $table->string('status', 12);                    // applied | scheduled
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'kind', 'erp_reference']);
            $table->index(['status', 'effective_at']);
        });
        Schema::create('erp_price_change_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('erp_price_change_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('branch_id');
            $table->decimal('price', 15, 4);                 // the agreed price
            $table->decimal('basis_cost', 15, 4)->nullable(); // cost per selling unit the price was agreed on
            $table->boolean('below_cost_ok')->default(false);
            $table->decimal('old_price', 15, 4)->nullable();        // before this change
            $table->decimal('calculated_price', 15, 4)->nullable(); // what the price rule gave (receiving kind)
            $table->decimal('applied_price', 15, 4)->nullable();
            $table->string('result', 20)->default('waiting');  // waiting | applied
            $table->timestamps();
            $table->index('erp_price_change_id');
            $table->index(['product_id', 'branch_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('erp_price_change_items');
        Schema::dropIfExists('erp_price_changes');
    }
};
