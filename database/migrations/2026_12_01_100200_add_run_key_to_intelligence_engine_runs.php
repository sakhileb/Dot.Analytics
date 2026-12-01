<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Audit Q-11: a queued engine run is retried up to three times. The job now carries a run key, so a retry finds its
 * own run row (unique per key) instead of starting a new one, skips work that already finished, and reuses the
 * model's answer kept in ai_candidates rather than paying for the same call again. ai_candidates is cleared when the
 * run finishes. Additive: older rows keep NULLs.
 */
return new class extends Migration
{
    private const INDEX = 'intelligence_engine_runs_run_key_unique';

    public function up(): void
    {
        if (Schema::hasColumn('intelligence_engine_runs', 'run_key')) {
            return;
        }

        Schema::table('intelligence_engine_runs', function (Blueprint $table) {
            $table->string('run_key', 64)->nullable()->after('engine');
            $table->json('ai_candidates')->nullable()->after('provenance');
            $table->unique('run_key', self::INDEX);
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('intelligence_engine_runs', 'run_key')) {
            return;
        }

        Schema::table('intelligence_engine_runs', function (Blueprint $table) {
            $table->dropUnique(self::INDEX);
            $table->dropColumn(['run_key', 'ai_candidates']);
        });
    }
};
