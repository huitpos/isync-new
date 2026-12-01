<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// CL-060: charge account limits. Every limit change is kept (who, old, new); an account found over its limit
// is flagged with the time it was first seen over.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('charge_account_limit_changes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('charge_account_id')->index();
            $table->decimal('old_limit', 15, 2)->nullable();
            $table->decimal('new_limit', 15, 2);
            $table->string('old_status')->nullable();
            $table->string('new_status')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('user_name')->nullable();
            $table->timestamps();
        });
        Schema::table('charge_accounts', function (Blueprint $table) {
            $table->dateTime('over_limit_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('charge_account_limit_changes');
        Schema::table('charge_accounts', function (Blueprint $table) {
            $table->dropColumn('over_limit_at');
        });
    }
};
