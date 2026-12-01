<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// CL-106: physical counts approved in the ERP (opening, full, partial)
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('erp_counts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('erp_reference', 100);
            $table->string('count_type', 10);       // opening | full | partial
            $table->string('approved_by');
            $table->timestamp('counted_at')->nullable();
            $table->integer('lines')->default(0);
            $table->double('value_more', 15, 4)->default(0);  // stock found above the POS figure, at cost
            $table->double('value_less', 15, 4)->default(0);  // stock missing against the POS figure, at cost
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'erp_reference']);
        });
        Schema::create('erp_count_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('erp_count_id');
            $table->unsignedBigInteger('product_id');
            $table->timestamp('counted_at')->nullable();
            $table->double('pos_at_count', 15, 4);   // POS stock at the count time
            $table->double('counted_qty', 15, 4);
            $table->double('difference', 15, 4);     // counted - POS at count time
            $table->double('moves_after', 15, 4);    // moves that happened after the count time, kept on top
            $table->double('new_stock', 15, 4);
            $table->double('unit_cost', 15, 4)->default(0);
            $table->double('difference_value', 15, 4)->default(0);
            $table->string('note', 500)->nullable();
            $table->timestamps();
            $table->index('erp_count_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('erp_count_items');
        Schema::dropIfExists('erp_counts');
    }
};
