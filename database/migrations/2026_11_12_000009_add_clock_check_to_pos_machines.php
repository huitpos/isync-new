<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// CL-063: each machine's clock compared with the server's (seconds; + = machine behind) and when
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_machines', function (Blueprint $table) {
            $table->integer('clock_offset_seconds')->nullable();
            $table->dateTime('clock_checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pos_machines', function (Blueprint $table) {
            $table->dropColumn(['clock_offset_seconds', 'clock_checked_at']);
        });
    }
};
