<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the customers table: people who rent miners. Separate from admins,
     * with no link between the two.
     */
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('name')->index(); // admin prefix search (CustomerService::paginate)
            $table->string('email')->unique();
            $table->string('password');
            $table->timestamps();
        });
    }

    /**
     * Drop the customers table.
     */
    public function down(): void
    {
        Schema::dropIfExists('customers');
    }
};
