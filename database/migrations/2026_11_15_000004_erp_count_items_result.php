<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// CL-106b: every count line comes back with a result (applied / unchanged / skipped + reason)
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('erp_count_items', function (Blueprint $table) {
            $table->string('result', 12)->default('applied');
            $table->string('reason', 191)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('erp_count_items', fn (Blueprint $t) => $t->dropColumn(['result', 'reason']));
    }
};
