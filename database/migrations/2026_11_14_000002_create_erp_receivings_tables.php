<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// CL-091: receivings approved in the ERP and sent to the POS (Hernando Nov 14: requisition, PO and receiving live in
// the ERP; Huit employees check and approve; the POS only books them). Kept apart from the POS's own purchase
// deliveries, which always belong to a POS purchase order.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('erp_receivings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('erp_reference', 100);          // the ERP's own receiving number; sending it again does nothing
            $table->string('rr_number', 40);               // POS number ERR<branch><yyyymmdd><nnnn>
            $table->string('supplier_name')->nullable();
            $table->string('supplier_invoice')->nullable(); // supplier's SI / DR number
            $table->string('delivery_number')->nullable();
            $table->date('received_on')->nullable();
            $table->string('approved_by')->nullable();      // the Huit employee who approved it in the ERP
            $table->string('remarks', 500)->nullable();
            $table->double('total_qty', 15, 4)->default(0);
            $table->decimal('total_amount', 15, 4)->default(0);
            $table->integer('lines_posted')->default(0);
            $table->integer('lines_skipped')->default(0);
            $table->timestamps();
            $table->unique(['company_id', 'erp_reference']);
            $table->index(['branch_id', 'created_at']);
        });
        Schema::create('erp_receiving_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('erp_receiving_id');
            $table->integer('line');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('uom_id');
            $table->double('qty', 15, 4);
            $table->double('unit_cost', 15, 4);             // per the unit received, as on the supplier's invoice
            $table->string('result', 20);                   // posted | already_posted | no_unit_conversion
            $table->double('cost_per_base_unit', 15, 4)->nullable();
            $table->double('old_branch_cost', 15, 4)->nullable();
            $table->double('new_branch_cost', 15, 4)->nullable();
            $table->boolean('prices_raised')->default(false);
            $table->timestamps();
            $table->index('erp_receiving_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('erp_receiving_items');
        Schema::dropIfExists('erp_receivings');
    }
};
