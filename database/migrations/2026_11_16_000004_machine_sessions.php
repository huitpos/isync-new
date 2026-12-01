<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// CL-126: one login at a time for store accounts (Hernando, Nov 16). roles.single_login marks the roles it applies to
// (Cashier, Front Desk, Supervisor); machine_sessions keeps who is logged in on which machine.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->boolean('single_login')->default(false);
        });
        Schema::create('machine_sessions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('pos_machine_id')->index();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->timestamp('logged_in_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('logged_out_at')->nullable();
            $table->string('ended_by', 30)->nullable();      // logout | override | replaced
            $table->string('override_by', 191)->nullable();  // supervisor who freed the account
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('machine_sessions');
        Schema::table('roles', fn (Blueprint $t) => $t->dropColumn('single_login'));
    }
};
