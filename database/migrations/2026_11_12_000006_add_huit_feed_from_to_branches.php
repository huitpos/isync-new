<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// CL-047: the Huit feed start date is set PER BRANCH (rollout is staggered: a branch still on the old POS stays
// closed). The company date (CL-039) is copied to its branches once and no longer used by the API.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->date('huit_feed_from')->nullable();
        });
        foreach (DB::table('companies')->whereNotNull('huit_feed_from')->get(['id', 'huit_feed_from']) as $c) {
            DB::table('branches')->where('company_id', $c->id)->whereNull('huit_feed_from')->update(['huit_feed_from' => $c->huit_feed_from]);
        }
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn('huit_feed_from');
        });
    }
};
