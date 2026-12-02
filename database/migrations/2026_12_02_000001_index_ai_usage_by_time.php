<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EA-4 (P-07): the platform-wide monthly AI budget check reads ai_model_usage by time alone, and the only index on the table
 * starts with team_id. A plain index on created_at serves that range read and the retention prune. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_model_usage', function (Blueprint $table) {
            $table->index('created_at', 'ai_model_usage_created_at_index');
        });
    }

    public function down(): void
    {
        Schema::table('ai_model_usage', function (Blueprint $table) {
            $table->dropIndex('ai_model_usage_created_at_index');
        });
    }
};
