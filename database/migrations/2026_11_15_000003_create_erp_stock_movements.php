<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// CL-107: stock movements approved in the ERP: transfers (dispatch + receipt), other stock out/in, repacks;
// consignment mark on ERP receivings
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('erp_transfers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('erp_reference', 100);
            $table->unsignedBigInteger('from_branch_id')->nullable();   // null = a branch not on the POS
            $table->unsignedBigInteger('to_branch_id')->nullable();
            $table->string('from_branch_name')->nullable();
            $table->string('to_branch_name')->nullable();
            $table->string('status', 12);                               // dispatched | received
            $table->timestamp('dispatched_at')->nullable();
            $table->string('dispatch_approved_by')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->string('receipt_approved_by')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'erp_reference']);
        });
        Schema::create('erp_transfer_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('erp_transfer_id');
            $table->unsignedBigInteger('product_id');
            $table->double('qty', 15, 4);
            $table->double('unit_cost', 15, 4)->default(0);
            $table->double('qty_received', 15, 4)->nullable();
            $table->double('qty_lost', 15, 4)->nullable();
            $table->timestamps();
            $table->index('erp_transfer_id');
        });
        Schema::create('erp_adjustments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('erp_reference', 100);
            $table->string('kind', 12);          // adjustment | repack
            $table->string('reason', 30)->nullable();
            $table->string('approved_by');
            $table->timestamp('happened_at')->nullable();
            $table->string('note', 500)->nullable();
            $table->string('dr_reference', 100)->nullable();
            $table->string('back_order_no', 100)->nullable();
            $table->double('value', 15, 4)->default(0);
            $table->timestamps();
            $table->unique(['company_id', 'erp_reference']);
        });
        Schema::create('erp_adjustment_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('erp_adjustment_id');
            $table->unsignedBigInteger('product_id');
            $table->double('qty', 15, 4);        // + in, - out
            $table->double('unit_cost', 15, 4)->default(0);
            $table->double('stock_before', 15, 4)->nullable();
            $table->double('stock_after', 15, 4)->nullable();
            $table->unsignedInteger('pair')->nullable(); // repack: out and in lines of one conversion
            $table->timestamps();
            $table->index('erp_adjustment_id');
        });
        Schema::table('erp_receivings', function (Blueprint $table) {
            $table->boolean('consignment')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('erp_receivings', fn (Blueprint $t) => $t->dropColumn('consignment'));
        Schema::dropIfExists('erp_adjustment_items');
        Schema::dropIfExists('erp_adjustments');
        Schema::dropIfExists('erp_transfer_items');
        Schema::dropIfExists('erp_transfers');
    }
};
