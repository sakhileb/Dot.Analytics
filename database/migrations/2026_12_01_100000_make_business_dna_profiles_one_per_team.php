<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Audit P-11: a company has one Business DNA profile. The original create migration chained ->unique() after
 * ->constrained(), which only sets an option on the foreign key and never built an index, so nothing stopped a second
 * row. This keeps the newest profile per team (last computed, then last updated, then highest id), deletes the rest,
 * and adds the unique index. Works the same on SQLite and Postgres; each team's clean-up is its own short statement.
 */
return new class extends Migration
{
    private const INDEX = 'business_dna_profiles_team_id_unique';

    public function up(): void
    {
        if (! Schema::hasTable('business_dna_profiles') || Schema::hasIndex('business_dna_profiles', ['team_id'], 'unique')) {
            return;
        }

        $duplicated = DB::table('business_dna_profiles')
            ->select('team_id')
            ->groupBy('team_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('team_id');

        foreach ($duplicated as $teamId) {
            $keep = DB::table('business_dna_profiles')
                ->where('team_id', $teamId)
                ->orderByRaw('last_computed_at IS NULL')
                ->orderByDesc('last_computed_at')
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->value('id');

            DB::table('business_dna_profiles')->where('team_id', $teamId)->where('id', '!=', $keep)->delete();
        }

        Schema::table('business_dna_profiles', function (Blueprint $table) {
            $table->unique('team_id', self::INDEX);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('business_dna_profiles') && Schema::hasIndex('business_dna_profiles', self::INDEX)) {
            Schema::table('business_dna_profiles', function (Blueprint $table) {
                $table->dropUnique(self::INDEX);
            });
        }
    }
};
