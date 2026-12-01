<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Audit P-05: every engine run used to insert fresh insight rows, so the same pattern piled up and a critical one
 * notified the team again every six hours. An insight now carries a dedupe key (a hash of team, engine, insight type
 * and normalised title, see CrossPlatformIntelligenceService::dedupeKey); a repeat inside seven days updates the
 * existing row instead of inserting one. Additive: older rows keep a NULL key and are never matched.
 */
return new class extends Migration
{
    private const INDEX = 'cross_platform_insights_team_dedupe';

    public function up(): void
    {
        if (Schema::hasColumn('cross_platform_insights', 'dedupe_key')) {
            return;
        }

        Schema::table('cross_platform_insights', function (Blueprint $table) {
            $table->string('dedupe_key', 64)->nullable()->after('provenance');
            $table->index(['team_id', 'dedupe_key'], self::INDEX);
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('cross_platform_insights', 'dedupe_key')) {
            return;
        }

        Schema::table('cross_platform_insights', function (Blueprint $table) {
            $table->dropIndex(self::INDEX);
            $table->dropColumn('dedupe_key');
        });
    }
};
