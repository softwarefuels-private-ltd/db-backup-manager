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
        Schema::table('azure_storage_containers', function (Blueprint $table) {
            $table->unsignedBigInteger('blob_count')->default(0)->after('account_name');
            $table->unsignedBigInteger('total_size_bytes')->default(0)->after('blob_count');
            $table->string('lease_status')->nullable()->after('total_size_bytes');
            $table->string('lease_state')->nullable()->after('lease_status');
            $table->boolean('has_immutability_policy')->default(false)->after('lease_state');
            $table->boolean('has_legal_hold')->default(false)->after('has_immutability_policy');
            $table->string('default_encryption_scope')->nullable()->after('has_legal_hold');
            $table->timestamp('last_blob_modified_at')->nullable()->after('last_modified_at');
            $table->timestamp('stats_synced_at')->nullable()->after('last_synced_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('azure_storage_containers', function (Blueprint $table) {
            $table->dropColumn([
                'blob_count',
                'total_size_bytes',
                'lease_status',
                'lease_state',
                'has_immutability_policy',
                'has_legal_hold',
                'default_encryption_scope',
                'last_blob_modified_at',
                'stats_synced_at',
            ]);
        });
    }
};
