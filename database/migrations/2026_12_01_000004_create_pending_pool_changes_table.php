<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the table of requested pool changes waiting for their emailed code.
     */
    public function up(): void
    {
        Schema::create('pending_pool_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('miner_id')->constrained()->cascadeOnDelete();
            $table->string('new_pool_url');
            $table->string('new_worker_name', 64);
            $table->string('code_hash'); // never the plain code
            $table->unsignedTinyInteger('attempts')->default(0); // wrong codes tried; cancelled at 5
            $table->timestamp('expires_at');
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Drop the pending_pool_changes table.
     */
    public function down(): void
    {
        Schema::dropIfExists('pending_pool_changes');
    }
};
