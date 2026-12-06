<?php

namespace App\Models;

use App\Enums\AzurePermissionPreset;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'azure_storage_container_id',
    'name',
    'credential_type',
    'policy_id',
    'permission_preset',
    'permissions',
    'starts_at',
    'expires_at',
    'protocol',
    'allowed_ip',
    'sas_token',
    'sas_url',
    'connection_string',
    'is_simulated',
    'revoked_at',
    'created_by',
])]
#[Hidden([
    'sas_token',
    'sas_url',
    'connection_string',
])]
class AzureStorageCredential extends Model
{
    /**
     * The accessors to append to the model's array form.
     *
     * @var list<string>
     */
    protected $appends = [
        'status',
        'permission_labels',
        'token_preview',
    ];

    /**
     * Get the container this credential is scoped to.
     *
     * @return BelongsTo<AzureStorageContainer, $this>
     */
    public function container(): BelongsTo
    {
        return $this->belongsTo(AzureStorageContainer::class, 'azure_storage_container_id');
    }

    /**
     * Get the admin user who issued this credential.
     *
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Determine whether this credential is currently active.
     */
    public function isActive(): bool
    {
        return $this->revoked_at === null
            && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    /**
     * Compute lifecycle status for API serialization.
     */
    public function getStatusAttribute(): string
    {
        if ($this->revoked_at !== null) {
            return 'revoked';
        }

        if ($this->expires_at !== null && $this->expires_at->isPast()) {
            return 'expired';
        }

        return 'active';
    }

    /**
     * Expand canonical SAS flags into readable labels.
     *
     * @return list<string>
     */
    public function getPermissionLabelsAttribute(): array
    {
        return AzurePermissionPreset::describePermissions((string) $this->permissions);
    }

    /**
     * Build a redacted preview of the SAS token without exposing the signature.
     */
    public function getTokenPreviewAttribute(): string
    {
        $token = (string) $this->sas_token;
        if ($token === '') {
            return '';
        }

        $masked = preg_replace('/(sig=)[^&]+/', '$1••••••••', $token);

        return is_string($masked) ? $masked : '••••••••';
    }

    /**
     * Reveal the unmasked secrets for creation or explicit admin reveal.
     *
     * @return array{sas_token: string, sas_url: string, connection_string: string}
     */
    public function revealSecrets(): array
    {
        return [
            'sas_token' => (string) $this->sas_token,
            'sas_url' => (string) $this->sas_url,
            'connection_string' => (string) $this->connection_string,
        ];
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'permission_preset' => AzurePermissionPreset::class,
            'starts_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'is_simulated' => 'boolean',
            'sas_token' => 'encrypted',
            'sas_url' => 'encrypted',
            'connection_string' => 'encrypted',
        ];
    }
}
