<?php

namespace App\Models;

use App\Enums\AzureContainerAccessLevel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'name',
    'access_level',
    'account_name',
    'blob_count',
    'total_size_bytes',
    'lease_status',
    'lease_state',
    'has_immutability_policy',
    'has_legal_hold',
    'default_encryption_scope',
    'etag',
    'last_modified_at',
    'last_blob_modified_at',
    'last_synced_at',
    'stats_synced_at',
    'is_simulated',
    'metadata',
])]
class AzureStorageContainer extends Model
{
    /**
     * The accessors to append to the model's array form.
     *
     * @var list<string>
     */
    protected $appends = [
        'container_url',
    ];

    /**
     * Get all credentials scoped to this container.
     *
     * @return HasMany<AzureStorageCredential, $this>
     */
    public function credentials(): HasMany
    {
        return $this->hasMany(AzureStorageCredential::class);
    }

    /**
     * Get active (non-revoked, non-expired) credentials scoped to this container.
     *
     * @return HasMany<AzureStorageCredential, $this>
     */
    public function activeCredentials(): HasMany
    {
        return $this->hasMany(AzureStorageCredential::class)
            ->whereNull('revoked_at')
            ->where(function ($query): void {
                $query->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            });
    }

    /**
     * Build the canonical Azure Blob container URL.
     */
    public function getContainerUrlAttribute(): string
    {
        $endpoint = config('services.azure_storage.endpoint');
        $baseUrl = is_string($endpoint) && trim($endpoint) !== ''
            ? rtrim(trim($endpoint), '/')
            : "https://{$this->account_name}.blob.core.windows.net";

        return "{$baseUrl}/{$this->name}";
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'access_level' => AzureContainerAccessLevel::class,
            'blob_count' => 'integer',
            'total_size_bytes' => 'integer',
            'has_immutability_policy' => 'boolean',
            'has_legal_hold' => 'boolean',
            'last_modified_at' => 'datetime',
            'last_blob_modified_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'stats_synced_at' => 'datetime',
            'is_simulated' => 'boolean',
            'metadata' => 'array',
        ];
    }
}
