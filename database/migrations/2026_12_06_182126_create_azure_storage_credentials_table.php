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
        Schema::create('azure_storage_credentials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('azure_storage_container_id')
                ->constrained('azure_storage_containers')
                ->cascadeOnDelete();
            $table->string('name');
            $table->string('credential_type')->default('sas');
            $table->string('policy_id', 64)->nullable();
            $table->string('permission_preset')->default('read_only');
            $table->string('permissions', 16);
            $table->timestamp('starts_at');
            $table->timestamp('expires_at');
            $table->string('protocol')->default('https');
            $table->string('allowed_ip')->nullable();
            $table->text('sas_token');
            $table->text('sas_url');
            $table->text('connection_string');
            $table->boolean('is_simulated')->default(false);
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamps();

            $table->index(['azure_storage_container_id', 'revoked_at'], 'azure_cred_container_revoked_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('azure_storage_credentials');
    }
};
