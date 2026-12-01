<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// CL-090: per machine, may it make charges (option C, Hernando Nov 14): with two cashier machines in one branch,
// only one takes charges, so the branch charge series can never be duplicated (even offline).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_machines', function (Blueprint $table) {
            $table->boolean('allow_charge')->default(true)->after('type');
        });
    }

    public function down(): void
    {
        Schema::table('pos_machines', function (Blueprint $table) {
            $table->dropColumn('allow_charge');
        });
    }
};
