<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the miners table.
     */
    public function up(): void
    {
        Schema::create('miners', function (Blueprint $table) {
            $table->id();
            // null = installed in the facility but not assigned to a customer yet.
            // restrictOnDelete: the DB itself refuses to delete a customer who still owns miners.
            $table->foreignId('customer_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('ip', 45); // 45 = longest IPv6 text form
            $table->unsignedSmallInteger('port');
            $table->string('pool_url')->nullable();
            $table->string('worker_name', 64)->nullable();
            $table->string('status', 20)->default('offline')->index();
            $table->timestamps();

            // One record per physical device: the same ip:port can't be registered
            // twice (and then given to two customers), even on a double-submit.
            $table->unique(['ip', 'port']);
        });
    }

    /**
     * Drop the miners table.
     */
    public function down(): void
    {
        Schema::dropIfExists('miners');
    }
};
