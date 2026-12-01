<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EA-1 D-03: the weekly visitor salt is random and lives only as long as the week's hashes. It used to be derived from
 * APP_KEY, so anyone holding the key could rebuild any week's salt and test guesses against stored hashes.
 */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('intelligence.connection');
    }

    public function up(): void
    {
        Schema::connection($this->getConnection())->create('visitor_salts', function (Blueprint $table) {
            $table->string('week', 10)->primary();
            $table->char('salt', 64);
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists('visitor_salts');
    }
};
