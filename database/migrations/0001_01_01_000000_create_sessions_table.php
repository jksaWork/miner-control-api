<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Laravel's session table (SESSION_DRIVER=database). The API itself uses
 * Sanctum tokens, not sessions; this only backs Laravel's web routes.
 */
return new class extends Migration
{
    /**
     * Create the sessions table.
     */
    public function up(): void
    {
        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    /**
     * Drop the sessions table.
     */
    public function down(): void
    {
        Schema::dropIfExists('sessions');
    }
};
