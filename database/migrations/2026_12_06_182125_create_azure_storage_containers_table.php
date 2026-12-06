<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('azure_storage_containers', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('access_level')->default('private');
            $table->string('account_name');
            $table->string('etag')->nullable();
            $table->timestamp('last_modified_at')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->boolean('is_simulated')->default(false);
            $table->json('metadata')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('azure_storage_containers');
    }
};
