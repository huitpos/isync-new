<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// CL-039: the Huit API never returns data dated before this business date (set to the day the fixed POS goes live),
// so history made by the old, buggy POS is never fed into Huit automatically. Empty = feed closed.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->date('huit_feed_from')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('huit_feed_from');
        });
    }
};
