<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// CL-131: every reactivation the ERP asks for is kept with its approver and reason (ERP team, Nov 16)
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('erp_activations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->index();
            $table->unsignedBigInteger('product_id')->index();
            $table->string('approved_by', 191);
            $table->string('reason', 500);
            $table->string('result', 20); // activated | already_active
            $table->unsignedBigInteger('token_id')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('erp_activations');
    }
};
