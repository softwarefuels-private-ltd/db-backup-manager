<?php

namespace App\Enums;

enum AzureContainerAccessLevel: string
{
    case Private = 'private';
    case Blob = 'blob';
    case Container = 'container';

    /**
     * Get the Azure x-ms-blob-public-access header value, or null when private.
     */
    public function headerValue(): ?string
    {
        return match ($this) {
            self::Private => null,
            self::Blob => 'blob',
            self::Container => 'container',
        };
    }

    /**
     * Get human-readable label for the access level.
     */
    public function label(): string
    {
        return match ($this) {
            self::Private => 'Private (No anonymous access)',
            self::Blob => 'Blob (Anonymous read for blobs)',
            self::Container => 'Container (Anonymous read & list)',
        };
    }

    /**
     * Parse an Azure header string into an enum case.
     */
    public static function fromAzureHeader(?string $value): self
    {
        return match (strtolower((string) $value)) {
            'blob' => self::Blob,
            'container' => self::Container,
            default => self::Private,
        };
    }
}
