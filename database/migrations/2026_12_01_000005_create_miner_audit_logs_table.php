<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the audit trail table.
     *
     * No foreign keys on purpose: audit rows must survive when a miner,
     * customer or admin is deleted.
     */
    public function up(): void
    {
        Schema::create('miner_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->string('action', 32)->index();
            // Who did it: actor_type is "admin" or "customer", actor_id the id in that table.
            $table->morphs('actor');
            $table->unsignedBigInteger('miner_id')->index();
            $table->json('old_values')->nullable();
            $table->json('new_values');
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    /**
     * Drop the miner_audit_logs table.
     */
    public function down(): void
    {
        Schema::dropIfExists('miner_audit_logs');
    }
};
