<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EA-2 E-04: each person chooses whether team briefings and critical alerts also reach them by email. The in-app copy
 * always exists. Both default to on, which is what everyone had before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('mail_briefings')->default(true);
            $table->boolean('mail_alerts')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['mail_briefings', 'mail_alerts']);
        });
    }
};
