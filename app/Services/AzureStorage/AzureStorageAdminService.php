<?php

namespace App\Services\AzureStorage;

use App\Enums\AzureContainerAccessLevel;
use App\Enums\AzurePermissionPreset;
use App\Models\AzureStorageContainer;
use App\Models\AzureStorageCredential;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use SimpleXMLElement;
use Throwable;

class AzureStorageAdminService
{
    public const SIMULATE_CACHE_KEY = 'azure_storage_admin.simulate';

    /**
     * Get the configured Azure storage account name.
     */
    public function accountName(): string
    {
        return (string) config('services.azure_storage.account_name', '');
    }

    /**
     * Get the configured Azure storage account key.
     */
    public function accountKey(): string
    {
        return (string) config('services.azure_storage.account_key', '');
    }

    /**
     * Get the configured default container name from environment.
     */
    public function defaultContainer(): ?string
    {
        $container = config('services.azure_storage.default_container');

        return is_string($container) && trim($container) !== '' ? trim($container) : null;
    }

    /**
     * Get the Azure Blob API version used for SharedKey and SAS signing.
     */
    public function apiVersion(): string
    {
        return (string) config('services.azure_storage.api_version', '2022-11-02');
    }

    /**
     * Get the base endpoint URL for the storage account.
     */
    public function baseUrl(): string
    {
        $endpoint = config('services.azure_storage.endpoint');
        if (is_string($endpoint) && trim($endpoint) !== '') {
            return rtrim(trim($endpoint), '/');
        }

        $account = $this->accountName();

        return "https://{$account}.blob.core.windows.net";
    }

    /**
     * Determine whether Sandbox/Simulation mode is active.
     */
    public function isSimulated(): bool
    {
        $cached = Cache::get(self::SIMULATE_CACHE_KEY);
        if ($cached !== null) {
            return (bool) $cached;
        }

        return (bool) config('services.azure_storage.simulate', false);
    }

    /**
     * Persist runtime Sandbox/Simulation mode preference.
     */
    public function setSimulated(bool $simulate): void
    {
        Cache::forever(self::SIMULATE_CACHE_KEY, $simulate);
    }

    /**
     * Return redacted configuration summary for the admin UI.
     *
     * @return array{
     *     account_name: string,
     *     has_account_key: bool,
     *     masked_key: ?string,
     *     key_is_valid_base64: bool,
     *     default_container: ?string,
     *     base_url: string,
     *     api_version: string,
     *     simulate: bool
     * }
     */
    public function getAccountSummary(): array
    {
        $key = $this->accountKey();
        $decoded = $key !== '' ? base64_decode($key, true) : false;

        return [
            'account_name' => $this->accountName(),
            'has_account_key' => $key !== '',
            'masked_key' => $this->maskSecret($key),
            'key_is_valid_base64' => $decoded !== false && $decoded !== '',
            'default_container' => $this->defaultContainer(),
            'base_url' => $this->baseUrl(),
            'api_version' => $this->apiVersion(),
            'simulate' => $this->isSimulated(),
        ];
    }

    /**
     * Test connectivity and SharedKey authentication against Azure Blob Storage.
     *
     * @return array{success: bool, simulated: bool, message: string, container_count?: int}
     */
    public function testConnection(): array
    {
        $this->ensureConfigured();

        if ($this->isSimulated()) {
            return [
                'success' => true,
                'simulated' => true,
                'message' => "Sandbox Mode active for account [{$this->accountName()}]. Container and SAS operations are simulated locally.",
                'container_count' => AzureStorageContainer::count(),
            ];
        }

        try {
            $response = $this->send('GET', '/', [], ['comp' => 'list', 'maxresults' => '1']);

            if (! $response->successful()) {
                return [
                    'success' => false,
                    'simulated' => false,
                    'message' => $this->formatAzureError($response, 'Azure connection test failed'),
                ];
            }

            $xml = @simplexml_load_string($response->body());
            $count = $xml instanceof SimpleXMLElement && isset($xml->Containers->Container)
                ? count($xml->Containers->Container)
                : 0;

            return [
                'success' => true,
                'simulated' => false,
                'message' => "Successfully authenticated with Azure Storage account [{$this->accountName()}].",
                'container_count' => $count,
            ];
        } catch (Throwable $e) {
            return [
                'success' => false,
                'simulated' => false,
                'message' => "Azure connection failed: {$e->getMessage()}",
            ];
        }
    }

    /**
     * List containers from local registry, optionally syncing live state from Azure.
     *
     * @return Collection<int, AzureStorageContainer>
     */
    public function listContainers(bool $syncFromAzure = false): Collection
    {
        if ($syncFromAzure && ! $this->isSimulated()) {
            $this->syncContainersFromAzure();
        }

        return AzureStorageContainer::withCount(['credentials', 'activeCredentials'])
            ->orderBy('name')
            ->get();
    }

    /**
     * Pull all containers and their public access levels from Azure Blob Storage.
     *
     * @return Collection<int, AzureStorageContainer>
     */
    public function syncContainersFromAzure(): Collection
    {
        $this->ensureConfigured();

        if ($this->isSimulated()) {
            return $this->listContainers(false);
        }

        $response = $this->send('GET', '/', [], ['comp' => 'list']);
        if (! $response->successful()) {
            throw new RuntimeException($this->formatAzureError($response, 'Failed to list Azure containers'));
        }

        $xml = @simplexml_load_string($response->body());
        if (! $xml instanceof SimpleXMLElement) {
            throw new RuntimeException('Azure returned an invalid XML container listing.');
        }

        $syncedNames = [];
        if (isset($xml->Containers->Container)) {
            foreach ($xml->Containers->Container as $item) {
                $name = (string) $item->Name;
                $props = $item->Properties;
                $publicAccess = isset($props->PublicAccess) ? (string) $props->PublicAccess : null;
                $etag = isset($props->Etag) ? (string) $props->Etag : null;
                $lastModified = isset($props->{'Last-Modified'})
                    ? Carbon::parse((string) $props->{'Last-Modified'})
                    : null;

                AzureStorageContainer::updateOrCreate(
                    ['name' => $name],
                    [
                        'access_level' => AzureContainerAccessLevel::fromAzureHeader($publicAccess),
                        'account_name' => $this->accountName(),
                        'etag' => $etag,
                        'lease_status' => isset($props->LeaseStatus) ? (string) $props->LeaseStatus : null,
                        'lease_state' => isset($props->LeaseState) ? (string) $props->LeaseState : null,
                        'has_immutability_policy' => isset($props->HasImmutabilityPolicy)
                            ? strtolower((string) $props->HasImmutabilityPolicy) === 'true'
                            : false,
                        'has_legal_hold' => isset($props->HasLegalHold)
                            ? strtolower((string) $props->HasLegalHold) === 'true'
                            : false,
                        'default_encryption_scope' => isset($props->DefaultEncryptionScope)
                            ? (string) $props->DefaultEncryptionScope
                            : null,
                        'last_modified_at' => $lastModified,
                        'last_synced_at' => now(),
                        'is_simulated' => false,
                    ]
                );

                $syncedNames[] = $name;
            }
        }

        // Remove stale non-simulated containers that no longer exist in Azure
        AzureStorageContainer::where('account_name', $this->accountName())
            ->where('is_simulated', false)
            ->when(count($syncedNames) > 0, fn ($q) => $q->whereNotIn('name', $syncedNames))
            ->when(count($syncedNames) === 0, fn ($q) => $q)
            ->delete();

        return $this->listContainers(false);
    }

    /**
     * Create a new Azure Blob Storage container with public or private access.
     */
    public function createContainer(string $name, AzureContainerAccessLevel $accessLevel): AzureStorageContainer
    {
        $this->ensureConfigured();
        $normalizedName = $this->validateContainerName($name);

        if (AzureStorageContainer::where('name', $normalizedName)->exists()) {
            throw new InvalidArgumentException("Container [{$normalizedName}] already exists in the admin registry.");
        }

        $etag = null;
        $lastModified = now();
        $simulated = $this->isSimulated();

        if (! $simulated) {
            $headers = [];
            if ($accessLevel->headerValue() !== null) {
                $headers['x-ms-blob-public-access'] = $accessLevel->headerValue();
            }

            $response = $this->send('PUT', "/{$normalizedName}", $headers, ['restype' => 'container']);

            if ($response->status() === 409) {
                throw new RuntimeException("Container [{$normalizedName}] already exists on Azure Storage. Use Sync to import it.");
            }

            if (! in_array($response->status(), [201, 200], true)) {
                throw new RuntimeException($this->formatAzureError($response, "Failed to create container [{$normalizedName}]"));
            }

            $etag = $response->header('ETag') ?: null;
            if ($response->header('Last-Modified')) {
                $lastModified = Carbon::parse($response->header('Last-Modified'));
            }
        } else {
            $etag = '"0x'.strtoupper(substr(md5($normalizedName.now()->timestamp), 0, 15)).'"';
        }

        return AzureStorageContainer::create([
            'name' => $normalizedName,
            'access_level' => $accessLevel,
            'account_name' => $this->accountName(),
            'blob_count' => 0,
            'total_size_bytes' => 0,
            'lease_status' => 'unlocked',
            'lease_state' => 'available',
            'has_immutability_policy' => false,
            'has_legal_hold' => false,
            'default_encryption_scope' => '$account-encryption-key',
            'etag' => $etag,
            'last_modified_at' => $lastModified,
            'last_synced_at' => now(),
            'stats_synced_at' => now(),
            'is_simulated' => $simulated,
        ]);
    }

    /**
     * Update a container's public/private access level while preserving Stored Access Policies.
     */
    public function updateContainerAccess(
        AzureStorageContainer $container,
        AzureContainerAccessLevel $accessLevel
    ): AzureStorageContainer {
        $this->ensureConfigured();

        if (! $this->isSimulated() && ! $container->is_simulated) {
            $acl = $this->getContainerAcl($container->name);
            $this->putContainerAcl($container->name, $accessLevel, $acl['policies']);
        }

        $container->update([
            'access_level' => $accessLevel,
            'last_modified_at' => now(),
            'last_synced_at' => now(),
        ]);

        return $container->fresh(['credentials', 'activeCredentials']) ?? $container;
    }

    /**
     * Delete an Azure Blob Storage container and cascade its local scoped credentials.
     */
    public function deleteContainer(AzureStorageContainer $container): void
    {
        $this->ensureConfigured();

        if (! $this->isSimulated() && ! $container->is_simulated) {
            $response = $this->send('DELETE', "/{$container->name}", [], ['restype' => 'container']);

            if (! in_array($response->status(), [200, 202, 404], true)) {
                throw new RuntimeException($this->formatAzureError($response, "Failed to delete container [{$container->name}]"));
            }
        }

        $container->delete();
    }

    /**
     * Refresh file count, total storage bytes, access tiers, and Azure container properties.
     */
    public function refreshContainerStats(AzureStorageContainer $container, int $maxPages = 20): AzureStorageContainer
    {
        $this->ensureConfigured();

        if ($this->isSimulated() || $container->is_simulated) {
            $blobs = is_array($container->metadata['simulated_blobs'] ?? null)
                ? $container->metadata['simulated_blobs']
                : [];
            $summary = $this->summarizeBlobEntries($blobs);

            $metadata = $container->metadata ?? [];
            $metadata['access_tiers'] = $summary['access_tiers'];
            $metadata['blob_types'] = $summary['blob_types'];
            $metadata['stats_truncated'] = false;

            $container->update([
                'blob_count' => $summary['blob_count'],
                'total_size_bytes' => $summary['total_size_bytes'],
                'lease_status' => $container->lease_status ?? 'unlocked',
                'lease_state' => $container->lease_state ?? 'available',
                'default_encryption_scope' => $container->default_encryption_scope ?? '$account-encryption-key',
                'last_blob_modified_at' => $summary['last_blob_modified_at'],
                'stats_synced_at' => now(),
                'last_synced_at' => now(),
                'metadata' => $metadata,
            ]);

            return $container->fresh(['credentials', 'activeCredentials']) ?? $container;
        }

        // 1. Read container-level properties (access level, lease, immutability, legal hold, encryption, custom metadata)
        $propsResponse = $this->send('GET', "/{$container->name}", [], ['restype' => 'container']);
        if (! $propsResponse->successful()) {
            throw new RuntimeException($this->formatAzureError($propsResponse, "Failed to read properties for [{$container->name}]"));
        }

        $customMetadata = [];
        foreach ($propsResponse->headers() as $headerName => $values) {
            $lower = strtolower($headerName);
            if (str_starts_with($lower, 'x-ms-meta-')) {
                $metaKey = substr($lower, strlen('x-ms-meta-'));
                $customMetadata[$metaKey] = $values[0] ?? '';
            }
        }

        // 2. Paginate blobs to compute exact file count, total bytes, and tier/type breakdowns
        $allBlobs = [];
        $marker = null;
        $truncated = false;

        for ($page = 0; $page < $maxPages; $page++) {
            $query = [
                'restype' => 'container',
                'comp' => 'list',
                'maxresults' => '5000',
            ];
            if ($marker !== null && $marker !== '') {
                $query['marker'] = $marker;
            }

            $listResponse = $this->send('GET', "/{$container->name}", [], $query);
            if (! $listResponse->successful()) {
                throw new RuntimeException($this->formatAzureError($listResponse, "Failed to list blobs for [{$container->name}]"));
            }

            $xml = @simplexml_load_string($listResponse->body());
            if (! $xml instanceof SimpleXMLElement) {
                break;
            }

            if (isset($xml->Blobs->Blob)) {
                foreach ($xml->Blobs->Blob as $blob) {
                    $allBlobs[] = $this->parseBlobXmlElement($blob);
                }
            }

            $nextMarker = isset($xml->NextMarker) ? trim((string) $xml->NextMarker) : '';
            if ($nextMarker === '') {
                $marker = null;
                break;
            }

            $marker = $nextMarker;
            if ($page === $maxPages - 1) {
                $truncated = true;
            }
        }

        $summary = $this->summarizeBlobEntries($allBlobs);
        $metadata = $container->metadata ?? [];
        $metadata['access_tiers'] = $summary['access_tiers'];
        $metadata['blob_types'] = $summary['blob_types'];
        $metadata['stats_truncated'] = $truncated;
        $metadata['azure_meta'] = $customMetadata;

        $container->update([
            'access_level' => AzureContainerAccessLevel::fromAzureHeader($propsResponse->header('x-ms-blob-public-access')),
            'etag' => $propsResponse->header('ETag') ?: $container->etag,
            'last_modified_at' => $propsResponse->header('Last-Modified')
                ? Carbon::parse($propsResponse->header('Last-Modified'))
                : $container->last_modified_at,
            'lease_status' => $propsResponse->header('x-ms-lease-status') ?: null,
            'lease_state' => $propsResponse->header('x-ms-lease-state') ?: null,
            'has_immutability_policy' => strtolower((string) $propsResponse->header('x-ms-has-immutability-policy')) === 'true',
            'has_legal_hold' => strtolower((string) $propsResponse->header('x-ms-has-legal-hold')) === 'true',
            'default_encryption_scope' => $propsResponse->header('x-ms-default-encryption-scope') ?: null,
            'blob_count' => $summary['blob_count'],
            'total_size_bytes' => $summary['total_size_bytes'],
            'last_blob_modified_at' => $summary['last_blob_modified_at'],
            'stats_synced_at' => now(),
            'last_synced_at' => now(),
            'metadata' => $metadata,
        ]);

        return $container->fresh(['credentials', 'activeCredentials']) ?? $container;
    }

    /**
     * List blobs inside a container for quick admin inspection.
     *
     * @return list<array{
     *     name: string,
     *     size: int,
     *     content_type: ?string,
     *     blob_type: ?string,
     *     access_tier: ?string,
     *     etag: ?string,
     *     last_modified: ?string
     * }>
     */
    public function listBlobs(AzureStorageContainer $container, string $prefix = '', int $maxResults = 50): array
    {
        $this->ensureConfigured();

        if ($this->isSimulated() || $container->is_simulated) {
            $blobs = is_array($container->metadata['simulated_blobs'] ?? null)
                ? $container->metadata['simulated_blobs']
                : [];

            if ($prefix !== '') {
                $blobs = array_values(array_filter(
                    $blobs,
                    fn (array $blob): bool => str_starts_with((string) ($blob['name'] ?? ''), $prefix)
                ));
            }

            return array_slice($blobs, 0, max(1, min($maxResults, 500)));
        }

        $query = [
            'restype' => 'container',
            'comp' => 'list',
            'maxresults' => (string) max(1, min($maxResults, 500)),
        ];

        if ($prefix !== '') {
            $query['prefix'] = $prefix;
        }

        $response = $this->send('GET', "/{$container->name}", [], $query);
        if (! $response->successful()) {
            throw new RuntimeException($this->formatAzureError($response, "Failed to list blobs in [{$container->name}]"));
        }

        $xml = @simplexml_load_string($response->body());
        if (! $xml instanceof SimpleXMLElement || ! isset($xml->Blobs->Blob)) {
            return [];
        }

        $blobs = [];
        foreach ($xml->Blobs->Blob as $blob) {
            $blobs[] = $this->parseBlobXmlElement($blob);
        }

        return $blobs;
    }

    /**
     * Browse a container hierarchically using Azure Blob virtual folders (delimiter=/).
     *
     * @return array{
     *     prefix: string,
     *     folders: list<array{name: string, prefix: string}>,
     *     files: list<array{
     *         name: string,
     *         path: string,
     *         size: int,
     *         content_type: ?string,
     *         blob_type: ?string,
     *         access_tier: ?string,
     *         etag: ?string,
     *         last_modified: ?string
     *     }>,
     *     next_marker: ?string,
     *     simulated: bool
     * }
     */
    public function browseContainer(
        AzureStorageContainer $container,
        string $prefix = '',
        ?string $marker = null,
        int $maxResults = 100
    ): array {
        $this->ensureConfigured();
        $normalizedPrefix = ltrim($prefix, '/');

        if ($this->isSimulated() || $container->is_simulated) {
            return $this->browseSimulatedBlobs($container, $normalizedPrefix);
        }

        $query = [
            'restype' => 'container',
            'comp' => 'list',
            'delimiter' => '/',
            'maxresults' => (string) max(1, min($maxResults, 500)),
        ];

        if ($normalizedPrefix !== '') {
            $query['prefix'] = $normalizedPrefix;
        }
        if ($marker !== null && trim($marker) !== '') {
            $query['marker'] = trim($marker);
        }

        $response = $this->send('GET', "/{$container->name}", [], $query);
        if (! $response->successful()) {
            throw new RuntimeException($this->formatAzureError($response, "Failed to browse container [{$container->name}]"));
        }

        $xml = @simplexml_load_string($response->body());
        if (! $xml instanceof SimpleXMLElement) {
            throw new RuntimeException('Azure returned an invalid XML listing.');
        }

        $folders = [];
        if (isset($xml->Blobs->BlobPrefix)) {
            foreach ($xml->Blobs->BlobPrefix as $folder) {
                $fullPrefix = (string) $folder->Name;
                $relative = str_starts_with($fullPrefix, $normalizedPrefix)
                    ? substr($fullPrefix, strlen($normalizedPrefix))
                    : $fullPrefix;

                $folders[] = [
                    'name' => trim($relative, '/'),
                    'prefix' => $fullPrefix,
                ];
            }
        }

        $files = [];
        if (isset($xml->Blobs->Blob)) {
            foreach ($xml->Blobs->Blob as $blob) {
                $parsed = $this->parseBlobXmlElement($blob);
                $fullPath = $parsed['name'];
                if ($fullPath === $normalizedPrefix) {
                    continue;
                }

                $displayName = str_starts_with($fullPath, $normalizedPrefix)
                    ? substr($fullPath, strlen($normalizedPrefix))
                    : $fullPath;

                $files[] = [
                    'name' => $displayName,
                    'path' => $fullPath,
                    'size' => $parsed['size'],
                    'content_type' => $parsed['content_type'],
                    'blob_type' => $parsed['blob_type'],
                    'access_tier' => $parsed['access_tier'],
                    'etag' => $parsed['etag'],
                    'last_modified' => $parsed['last_modified'],
                ];
            }
        }

        $nextMarker = isset($xml->NextMarker) ? trim((string) $xml->NextMarker) : '';

        return [
            'prefix' => $normalizedPrefix,
            'folders' => $folders,
            'files' => $files,
            'next_marker' => $nextMarker !== '' ? $nextMarker : null,
            'simulated' => false,
        ];
    }

    /**
     * Upload a block blob directly into an Azure Storage container.
     *
     * @return array{path: string, name: string, size: int, content_type: string, etag: ?string}
     */
    public function uploadBlob(
        AzureStorageContainer $container,
        string $blobPath,
        string $contents,
        string $contentType = 'application/octet-stream'
    ): array {
        $this->ensureConfigured();
        $cleanPath = ltrim(trim($blobPath), '/');

        if ($cleanPath === '') {
            throw new InvalidArgumentException('Blob path cannot be empty.');
        }

        if ($this->isSimulated() || $container->is_simulated) {
            throw new RuntimeException('Live blob upload requires Live Azure Mode.');
        }

        $response = $this->send(
            'PUT',
            "/{$container->name}/{$cleanPath}",
            [
                'x-ms-blob-type' => 'BlockBlob',
                'Content-Type' => $contentType !== '' ? $contentType : 'application/octet-stream',
            ],
            [],
            $contents
        );

        if (! in_array($response->status(), [200, 201], true)) {
            throw new RuntimeException($this->formatAzureError($response, "Failed to upload [{$cleanPath}]"));
        }

        return [
            'path' => $cleanPath,
            'name' => basename($cleanPath),
            'size' => strlen($contents),
            'content_type' => $contentType,
            'etag' => $response->header('ETag') ?: null,
        ];
    }

    /**
     * Create a virtual folder in Azure Blob Storage by writing a 0-byte .keep placeholder blob.
     *
     * @return array{prefix: string, path: string}
     */
    public function createVirtualFolder(AzureStorageContainer $container, string $folderPath): array
    {
        $cleanFolder = trim(trim($folderPath), '/');
        if ($cleanFolder === '') {
            throw new InvalidArgumentException('Folder name cannot be empty.');
        }

        $placeholderPath = "{$cleanFolder}/.keep";
        $this->uploadBlob($container, $placeholderPath, '', 'application/x-directory');

        return [
            'prefix' => "{$cleanFolder}/",
            'path' => $placeholderPath,
        ];
    }

    /**
     * Download a blob's contents and headers from Azure Blob Storage.
     *
     * @return array{content: string, content_type: string, filename: string, size: int}
     */
    public function downloadBlob(AzureStorageContainer $container, string $blobPath): array
    {
        $this->ensureConfigured();
        $cleanPath = ltrim(trim($blobPath), '/');

        if ($cleanPath === '') {
            throw new InvalidArgumentException('Blob path cannot be empty.');
        }

        if ($this->isSimulated() || $container->is_simulated) {
            throw new RuntimeException('Live blob download requires Live Azure Mode.');
        }

        $response = $this->send('GET', "/{$container->name}/{$cleanPath}");
        if (! $response->successful()) {
            throw new RuntimeException($this->formatAzureError($response, "Failed to download [{$cleanPath}]"));
        }

        $body = $response->body();

        return [
            'content' => $body,
            'content_type' => $response->header('Content-Type') ?: 'application/octet-stream',
            'filename' => basename($cleanPath) ?: 'download',
            'size' => strlen($body),
        ];
    }

    /**
     * Inspect detailed Azure properties and custom metadata for a specific blob.
     *
     * @return array{
     *     path: string,
     *     name: string,
     *     size: int,
     *     content_type: ?string,
     *     blob_type: ?string,
     *     access_tier: ?string,
     *     etag: ?string,
     *     last_modified: ?string,
     *     lease_status: ?string,
     *     server_encrypted: bool,
     *     metadata: array<string, string>
     * }
     */
    public function getBlobProperties(AzureStorageContainer $container, string $blobPath): array
    {
        $this->ensureConfigured();
        $cleanPath = ltrim(trim($blobPath), '/');

        if ($cleanPath === '') {
            throw new InvalidArgumentException('Blob path cannot be empty.');
        }

        if ($this->isSimulated() || $container->is_simulated) {
            throw new RuntimeException('Live blob property inspection requires Live Azure Mode.');
        }

        $response = $this->send('HEAD', "/{$container->name}/{$cleanPath}");
        if (! $response->successful()) {
            throw new RuntimeException($this->formatAzureError($response, "Failed to inspect [{$cleanPath}]"));
        }

        $customMeta = [];
        foreach ($response->headers() as $headerName => $values) {
            $lower = strtolower($headerName);
            if (str_starts_with($lower, 'x-ms-meta-')) {
                $customMeta[substr($lower, strlen('x-ms-meta-'))] = $values[0] ?? '';
            }
        }

        return [
            'path' => $cleanPath,
            'name' => basename($cleanPath),
            'size' => (int) ($response->header('Content-Length') ?: 0),
            'content_type' => $response->header('Content-Type') ?: null,
            'blob_type' => $response->header('x-ms-blob-type') ?: null,
            'access_tier' => $response->header('x-ms-access-tier') ?: null,
            'etag' => $response->header('ETag') ?: null,
            'last_modified' => $response->header('Last-Modified') ?: null,
            'lease_status' => $response->header('x-ms-lease-status') ?: null,
            'server_encrypted' => strtolower((string) $response->header('x-ms-server-encrypted')) === 'true',
            'metadata' => $customMeta,
        ];
    }

    /**
     * Delete a blob from an Azure Storage container.
     */
    public function deleteBlob(AzureStorageContainer $container, string $blobPath): void
    {
        $this->ensureConfigured();
        $cleanPath = ltrim(trim($blobPath), '/');

        if ($cleanPath === '') {
            throw new InvalidArgumentException('Blob path cannot be empty.');
        }

        if ($this->isSimulated() || $container->is_simulated) {
            throw new RuntimeException('Live blob deletion requires Live Azure Mode.');
        }

        $response = $this->send('DELETE', "/{$container->name}/{$cleanPath}");
        if (! in_array($response->status(), [200, 202, 404], true)) {
            throw new RuntimeException($this->formatAzureError($response, "Failed to delete [{$cleanPath}]"));
        }
    }

    /**
     * Generate a short-lived SAS URL scoped strictly to a single blob (sr=b).
     *
     * @return array{sas_token: string, sas_url: string, expires_at: string, permissions: string}
     */
    public function buildBlobSas(
        AzureStorageContainer $container,
        string $blobPath,
        string $permissions = 'r',
        int $ttlHours = 1
    ): array {
        $this->ensureConfigured();
        $cleanPath = ltrim(trim($blobPath), '/');

        if ($cleanPath === '') {
            throw new InvalidArgumentException('Blob path cannot be empty.');
        }

        $normalizedPermissions = AzurePermissionPreset::normalizePermissions($permissions);
        if ($normalizedPermissions === '') {
            $normalizedPermissions = 'r';
        }

        $accountName = $this->accountName();
        $apiVersion = $this->apiVersion();
        $baseUrl = $this->baseUrl();
        $simulated = $this->isSimulated() || $container->is_simulated;
        $signingKey = $this->resolveBinaryAccountKey($simulated);

        $startsAt = now()->subMinutes(5)->utc();
        $expiresAt = now()->addHours(max(1, min($ttlHours, 168)))->utc();
        $startIso = $startsAt->format('Y-m-d\TH:i:s\Z');
        $expiryIso = $expiresAt->format('Y-m-d\TH:i:s\Z');
        $encodedPath = $this->encodeUriPath("{$container->name}/{$cleanPath}");
        $canonicalizedResource = "/blob/{$accountName}/{$container->name}/{$cleanPath}";

        $stringToSign = $this->buildServiceSasStringToSign(
            permissions: $normalizedPermissions,
            startIso: $startIso,
            expiryIso: $expiryIso,
            canonicalizedResource: $canonicalizedResource,
            policyId: '',
            allowedIp: '',
            protocol: 'https',
            apiVersion: $apiVersion,
            signedResource: 'b'
        );

        $signature = base64_encode(hash_hmac('sha256', $stringToSign, $signingKey, true));
        $sasToken = http_build_query([
            'sv' => $apiVersion,
            'sr' => 'b',
            'st' => $startIso,
            'se' => $expiryIso,
            'sp' => $normalizedPermissions,
            'spr' => 'https',
            'sig' => $signature,
        ], '', '&', PHP_QUERY_RFC3986);

        return [
            'sas_token' => $sasToken,
            'sas_url' => "{$baseUrl}/{$encodedPath}?{$sasToken}",
            'expires_at' => $expiryIso,
            'permissions' => $normalizedPermissions,
        ];
    }

    /**
     * Build virtual folder/file listing from simulated metadata when in Sandbox Mode.
     *
     * @return array{
     *     prefix: string,
     *     folders: list<array{name: string, prefix: string}>,
     *     files: list<array{
     *         name: string,
     *         path: string,
     *         size: int,
     *         content_type: ?string,
     *         blob_type: ?string,
     *         access_tier: ?string,
     *         etag: ?string,
     *         last_modified: ?string
     *     }>,
     *     next_marker: ?string,
     *     simulated: bool
     * }
     */
    protected function browseSimulatedBlobs(AzureStorageContainer $container, string $prefix): array
    {
        $blobs = is_array($container->metadata['simulated_blobs'] ?? null)
            ? $container->metadata['simulated_blobs']
            : [];

        $foldersMap = [];
        $files = [];

        foreach ($blobs as $blob) {
            $fullPath = ltrim((string) ($blob['name'] ?? ''), '/');
            if ($fullPath === '' || ($prefix !== '' && ! str_starts_with($fullPath, $prefix))) {
                continue;
            }

            $remainder = substr($fullPath, strlen($prefix));
            $slashPos = strpos($remainder, '/');

            if ($slashPos !== false) {
                $folderName = substr($remainder, 0, $slashPos);
                $folderPrefix = "{$prefix}{$folderName}/";
                $foldersMap[$folderPrefix] = [
                    'name' => $folderName,
                    'prefix' => $folderPrefix,
                ];
            } else {
                $files[] = [
                    'name' => $remainder,
                    'path' => $fullPath,
                    'size' => (int) ($blob['size'] ?? 0),
                    'content_type' => $blob['content_type'] ?? null,
                    'blob_type' => $blob['blob_type'] ?? 'BlockBlob',
                    'access_tier' => $blob['access_tier'] ?? 'Hot',
                    'etag' => $blob['etag'] ?? null,
                    'last_modified' => $blob['last_modified'] ?? null,
                ];
            }
        }

        return [
            'prefix' => $prefix,
            'folders' => array_values($foldersMap),
            'files' => $files,
            'next_marker' => null,
            'simulated' => true,
        ];
    }

    /**
     * Parse a single <Blob> XML element into a normalized array.
     *
     * @return array{
     *     name: string,
     *     size: int,
     *     content_type: ?string,
     *     blob_type: ?string,
     *     access_tier: ?string,
     *     etag: ?string,
     *     last_modified: ?string
     * }
     */
    protected function parseBlobXmlElement(SimpleXMLElement $blob): array
    {
        $props = $blob->Properties;

        return [
            'name' => (string) $blob->Name,
            'size' => isset($props->{'Content-Length'}) ? (int) $props->{'Content-Length'} : 0,
            'content_type' => isset($props->{'Content-Type'}) ? (string) $props->{'Content-Type'} : null,
            'blob_type' => isset($props->BlobType) ? (string) $props->BlobType : null,
            'access_tier' => isset($props->AccessTier) ? (string) $props->AccessTier : null,
            'etag' => isset($props->Etag) ? (string) $props->Etag : null,
            'last_modified' => isset($props->{'Last-Modified'}) ? (string) $props->{'Last-Modified'} : null,
        ];
    }

    /**
     * Summarize blob count, total size, access tiers, blob types, and latest modified timestamp.
     *
     * @param  list<array<string, mixed>>  $blobs
     * @return array{
     *     blob_count: int,
     *     total_size_bytes: int,
     *     last_blob_modified_at: ?Carbon,
     *     access_tiers: array<string, array{count: int, bytes: int}>,
     *     blob_types: array<string, int>
     * }
     */
    protected function summarizeBlobEntries(array $blobs): array
    {
        $totalBytes = 0;
        $lastModified = null;
        $accessTiers = [];
        $blobTypes = [];

        foreach ($blobs as $blob) {
            $size = (int) ($blob['size'] ?? 0);
            $totalBytes += $size;

            $tier = (string) ($blob['access_tier'] ?? 'Unknown');
            if ($tier === '') {
                $tier = 'Unknown';
            }
            if (! isset($accessTiers[$tier])) {
                $accessTiers[$tier] = ['count' => 0, 'bytes' => 0];
            }
            $accessTiers[$tier]['count']++;
            $accessTiers[$tier]['bytes'] += $size;

            $type = (string) ($blob['blob_type'] ?? 'BlockBlob');
            if ($type === '') {
                $type = 'BlockBlob';
            }
            $blobTypes[$type] = ($blobTypes[$type] ?? 0) + 1;

            if (! empty($blob['last_modified'])) {
                $parsed = Carbon::parse((string) $blob['last_modified']);
                if ($lastModified === null || $parsed->greaterThan($lastModified)) {
                    $lastModified = $parsed;
                }
            }
        }

        return [
            'blob_count' => count($blobs),
            'total_size_bytes' => $totalBytes,
            'last_blob_modified_at' => $lastModified,
            'access_tiers' => $accessTiers,
            'blob_types' => $blobTypes,
        ];
    }

    /**
     * Issue a container-scoped Service SAS credential (optionally backed by an Azure Stored Access Policy).
     *
     * @param  array{
     *     name: string,
     *     permission_preset: string|AzurePermissionPreset,
     *     permissions?: ?string,
     *     starts_at?: ?CarbonInterface,
     *     expires_at?: ?CarbonInterface,
     *     never_expires?: bool,
     *     protocol?: string,
     *     allowed_ip?: ?string,
     *     use_stored_policy?: bool
     * }  $input
     */
    public function issueCredential(
        AzureStorageContainer $container,
        array $input,
        ?User $creator = null
    ): AzureStorageCredential {
        $this->ensureConfigured();

        $preset = $input['permission_preset'] instanceof AzurePermissionPreset
            ? $input['permission_preset']
            : AzurePermissionPreset::from((string) $input['permission_preset']);

        $rawPermissions = $preset === AzurePermissionPreset::Custom
            ? (string) ($input['permissions'] ?? '')
            : $preset->defaultPermissions();

        $permissions = AzurePermissionPreset::normalizePermissions($rawPermissions);
        if ($permissions === '') {
            throw new InvalidArgumentException('At least one valid Azure permission flag (r, a, c, w, d, l) must be selected.');
        }

        $startsAt = isset($input['starts_at'])
            ? Carbon::instance($input['starts_at'])->utc()
            : now()->subMinutes(5)->utc();

        $neverExpires = (bool) ($input['never_expires'] ?? false) || ! isset($input['expires_at']);
        $expiresAt = $neverExpires ? null : Carbon::instance($input['expires_at'])->utc();

        if ($expiresAt !== null && $expiresAt->lessThanOrEqualTo($startsAt)) {
            throw new InvalidArgumentException('Credential expiration time must be after the start time.');
        }

        $protocol = ($input['protocol'] ?? 'https') === 'https,http' ? 'https,http' : 'https';
        $allowedIp = isset($input['allowed_ip']) && trim((string) $input['allowed_ip']) !== ''
            ? trim((string) $input['allowed_ip'])
            : null;
        // Azure Blob Storage requires a Stored Access Policy (si) for SAS credentials with no expiry (until revoked).
        $usePolicy = $neverExpires || (bool) ($input['use_stored_policy'] ?? false);
        $simulated = $this->isSimulated() || $container->is_simulated;

        $policyId = null;
        if ($usePolicy) {
            $policyId = 'pol-'.Str::lower(Str::random(12));

            if (! $simulated) {
                $acl = $this->getContainerAcl($container->name);
                $policies = $acl['policies'];

                if (count($policies) >= 5) {
                    throw new RuntimeException("Container [{$container->name}] already has the Azure maximum of 5 Stored Access Policies. Revoke an existing policy-backed credential or issue an ad-hoc SAS with an expiry.");
                }

                $policies[] = [
                    'id' => $policyId,
                    'start' => $startsAt->format('Y-m-d\TH:i:s\Z'),
                    // Azure requires an Expiry in either the SAS URI (se) or the Stored Access Policy;
                    // use DateTime max UTC so the token remains valid until the policy is revoked.
                    'expiry' => $expiresAt !== null
                        ? $expiresAt->format('Y-m-d\TH:i:s\Z')
                        : '9999-12-31T23:59:59Z',
                    'permission' => $permissions,
                ];

                $this->putContainerAcl($container->name, $acl['access_level'], $policies);
            }
        }

        $sas = $this->buildContainerSas(
            containerName: $container->name,
            permissions: $permissions,
            startsAt: $startsAt,
            expiresAt: $expiresAt,
            protocol: $protocol,
            allowedIp: $allowedIp,
            policyId: $policyId,
            allowFallbackKey: $simulated
        );

        return AzureStorageCredential::create([
            'azure_storage_container_id' => $container->id,
            'name' => trim($input['name']),
            'credential_type' => $usePolicy ? 'policy_sas' : 'sas',
            'policy_id' => $policyId,
            'permission_preset' => $preset,
            'permissions' => $permissions,
            'starts_at' => $startsAt,
            'expires_at' => $expiresAt,
            'protocol' => $protocol,
            'allowed_ip' => $allowedIp,
            'sas_token' => $sas['sas_token'],
            'sas_url' => $sas['sas_url'],
            'connection_string' => $sas['connection_string'],
            'is_simulated' => $simulated,
            'created_by' => $creator?->id,
        ]);
    }

    /**
     * Revoke a credential, removing its Stored Access Policy from Azure if attached.
     */
    public function revokeCredential(AzureStorageCredential $credential): AzureStorageCredential
    {
        if ($credential->revoked_at !== null) {
            return $credential;
        }

        $credential->loadMissing('container');
        $container = $credential->container;

        if ($credential->policy_id !== null && $container !== null && ! $this->isSimulated() && ! $credential->is_simulated && ! $container->is_simulated) {
            $acl = $this->getContainerAcl($container->name);
            $remaining = array_values(array_filter(
                $acl['policies'],
                fn (array $policy): bool => $policy['id'] !== $credential->policy_id
            ));

            $this->putContainerAcl($container->name, $acl['access_level'], $remaining);
        }

        $credential->update([
            'revoked_at' => now(),
        ]);

        return $credential->fresh(['container', 'creator']) ?? $credential;
    }

    /**
     * Verify a container-scoped credential against Azure (or Sandbox signature check).
     *
     * @return array{
     *     valid: bool,
     *     simulated: bool,
     *     status: string,
     *     scope: string,
     *     permissions: list<string>,
     *     message: string
     * }
     */
    public function verifyCredential(AzureStorageCredential $credential): array
    {
        $credential->loadMissing('container');
        $container = $credential->container;
        $labels = AzurePermissionPreset::describePermissions((string) $credential->permissions);

        if ($credential->revoked_at !== null) {
            return [
                'valid' => false,
                'simulated' => $credential->is_simulated || $this->isSimulated(),
                'status' => 'revoked',
                'scope' => $container?->name ?? '',
                'permissions' => $labels,
                'message' => 'Credential has been revoked.',
            ];
        }

        if ($credential->expires_at !== null && $credential->expires_at->isPast()) {
            return [
                'valid' => false,
                'simulated' => $credential->is_simulated || $this->isSimulated(),
                'status' => 'expired',
                'scope' => $container?->name ?? '',
                'permissions' => $labels,
                'message' => 'Credential has expired.',
            ];
        }

        if ($this->isSimulated() || $credential->is_simulated || ($container?->is_simulated ?? false)) {
            $expected = $this->buildContainerSas(
                containerName: (string) $container?->name,
                permissions: (string) $credential->permissions,
                startsAt: $credential->starts_at->utc(),
                expiresAt: $credential->expires_at?->utc(),
                protocol: (string) $credential->protocol,
                allowedIp: $credential->allowed_ip,
                policyId: $credential->policy_id,
                allowFallbackKey: true
            );

            $signatureMatches = hash_equals($expected['sas_token'], (string) $credential->sas_token);

            return [
                'valid' => $signatureMatches,
                'simulated' => true,
                'status' => $signatureMatches ? 'active' : 'invalid_signature',
                'scope' => $container?->name ?? '',
                'permissions' => $labels,
                'message' => $signatureMatches
                    ? "Sandbox check passed: HMAC-SHA256 SAS signature valid for container [{$container?->name}] with [".implode(', ', $labels).'] permissions.'
                    : 'SAS signature does not match current account key.',
            ];
        }

        $hasList = str_contains((string) $credential->permissions, 'l');
        $probeUrl = "{$this->baseUrl()}/{$container->name}?restype=container&comp=list&maxresults=1&{$credential->sas_token}";

        try {
            $response = Http::connectTimeout(5)->timeout(10)->get($probeUrl);

            if ($hasList && $response->successful()) {
                return [
                    'valid' => true,
                    'simulated' => false,
                    'status' => 'active',
                    'scope' => $container->name,
                    'permissions' => $labels,
                    'message' => "Verified live Azure SAS access on container [{$container->name}] (List check returned 200 OK).",
                ];
            }

            if (! $hasList && $response->status() === 403 && $this->extractAzureErrorCode($response) === 'AuthorizationPermissionMismatch') {
                return [
                    'valid' => true,
                    'simulated' => false,
                    'status' => 'active',
                    'scope' => $container->name,
                    'permissions' => $labels,
                    'message' => "Verified container [{$container->name}] scope: List operation is properly denied (403) because 'l' is not granted.",
                ];
            }

            return [
                'valid' => false,
                'simulated' => false,
                'status' => 'error',
                'scope' => $container->name,
                'permissions' => $labels,
                'message' => $this->formatAzureError($response, 'SAS verification failed'),
            ];
        } catch (Throwable $e) {
            return [
                'valid' => false,
                'simulated' => false,
                'status' => 'error',
                'scope' => $container->name,
                'permissions' => $labels,
                'message' => "SAS verification request failed: {$e->getMessage()}",
            ];
        }
    }

    /**
     * Build a cryptographically signed Azure Blob Container Service SAS token.
     *
     * @return array{sas_token: string, sas_url: string, connection_string: string}
     */
    public function buildContainerSas(
        string $containerName,
        string $permissions,
        CarbonInterface $startsAt,
        ?CarbonInterface $expiresAt = null,
        string $protocol = 'https',
        ?string $allowedIp = null,
        ?string $policyId = null,
        bool $allowFallbackKey = false
    ): array {
        $accountName = $this->accountName();
        $apiVersion = $this->apiVersion();
        $baseUrl = $this->baseUrl();
        $signingKey = $this->resolveBinaryAccountKey($allowFallbackKey);

        $startIso = $startsAt->copy()->utc()->format('Y-m-d\TH:i:s\Z');
        $expiryIso = $expiresAt !== null ? $expiresAt->copy()->utc()->format('Y-m-d\TH:i:s\Z') : '';
        $canonicalizedResource = "/blob/{$accountName}/{$containerName}";
        $usePolicy = $policyId !== null && $policyId !== '';

        if (! $usePolicy && $expiryIso === '') {
            throw new InvalidArgumentException('An expiration timestamp is required when issuing an ad-hoc SAS without a Stored Access Policy.');
        }

        $stringToSign = $this->buildServiceSasStringToSign(
            permissions: $usePolicy ? '' : $permissions,
            startIso: $usePolicy ? '' : $startIso,
            expiryIso: $usePolicy ? '' : $expiryIso,
            canonicalizedResource: $canonicalizedResource,
            policyId: $policyId ?? '',
            allowedIp: $allowedIp ?? '',
            protocol: $protocol,
            apiVersion: $apiVersion,
            signedResource: 'c'
        );

        $signature = base64_encode(hash_hmac('sha256', $stringToSign, $signingKey, true));

        $queryParams = [
            'sv' => $apiVersion,
            'sr' => 'c',
        ];

        if ($usePolicy) {
            $queryParams['si'] = $policyId;
        } else {
            $queryParams['st'] = $startIso;
            $queryParams['se'] = $expiryIso;
            $queryParams['sp'] = $permissions;
        }

        if ($allowedIp !== null && $allowedIp !== '') {
            $queryParams['sip'] = $allowedIp;
        }

        $queryParams['spr'] = $protocol;
        $queryParams['sig'] = $signature;

        $sasToken = http_build_query($queryParams, '', '&', PHP_QUERY_RFC3986);

        return [
            'sas_token' => $sasToken,
            'sas_url' => "{$baseUrl}/{$containerName}?{$sasToken}",
            'connection_string' => "BlobEndpoint={$baseUrl};SharedAccessSignature={$sasToken}",
        ];
    }

    /**
     * Validate an Azure Blob Storage container name according to Azure naming rules.
     */
    public function validateContainerName(string $name): string
    {
        $trimmed = trim($name);

        if (! preg_match('/^[a-z0-9](?!.*--)[a-z0-9-]{1,61}[a-z0-9]$/', $trimmed)) {
            throw new InvalidArgumentException(
                'Container name must be 3–63 characters, contain only lowercase letters, numbers, and single hyphens, and start/end with a letter or number.'
            );
        }

        return $trimmed;
    }

    /**
     * Fetch current Container ACL (public access level + Stored Access Policies) from Azure.
     *
     * @return array{
     *     access_level: AzureContainerAccessLevel,
     *     policies: list<array{id: string, start: string, expiry: string, permission: string}>
     * }
     */
    protected function getContainerAcl(string $containerName): array
    {
        $response = $this->send('GET', "/{$containerName}", [], [
            'restype' => 'container',
            'comp' => 'acl',
        ]);

        if (! $response->successful()) {
            throw new RuntimeException($this->formatAzureError($response, "Failed to read ACL for [{$containerName}]"));
        }

        $accessLevel = AzureContainerAccessLevel::fromAzureHeader($response->header('x-ms-blob-public-access'));
        $policies = [];

        $body = trim($response->body());
        if ($body !== '') {
            $xml = @simplexml_load_string($body);
            if ($xml instanceof SimpleXMLElement && isset($xml->SignedIdentifier)) {
                foreach ($xml->SignedIdentifier as $identifier) {
                    $policies[] = [
                        'id' => (string) $identifier->Id,
                        'start' => (string) ($identifier->AccessPolicy->Start ?? ''),
                        'expiry' => (string) ($identifier->AccessPolicy->Expiry ?? ''),
                        'permission' => (string) ($identifier->AccessPolicy->Permission ?? ''),
                    ];
                }
            }
        }

        return [
            'access_level' => $accessLevel,
            'policies' => $policies,
        ];
    }

    /**
     * Write Container ACL (public access level + Stored Access Policies) to Azure.
     *
     * @param  list<array{id: string, start: string, expiry: string, permission: string}>  $policies
     */
    protected function putContainerAcl(
        string $containerName,
        AzureContainerAccessLevel $accessLevel,
        array $policies
    ): void {
        $headers = [
            'Content-Type' => 'application/xml',
        ];

        if ($accessLevel->headerValue() !== null) {
            $headers['x-ms-blob-public-access'] = $accessLevel->headerValue();
        }

        $xml = new SimpleXMLElement('<?xml version="1.0" encoding="utf-8"?><SignedIdentifiers/>');
        foreach ($policies as $policy) {
            $identifier = $xml->addChild('SignedIdentifier');
            $identifier->addChild('Id', $policy['id']);
            $accessPolicy = $identifier->addChild('AccessPolicy');
            if ($policy['start'] !== '') {
                $accessPolicy->addChild('Start', $policy['start']);
            }
            if ($policy['expiry'] !== '') {
                $accessPolicy->addChild('Expiry', $policy['expiry']);
            }
            if ($policy['permission'] !== '') {
                $accessPolicy->addChild('Permission', $policy['permission']);
            }
        }

        $body = $xml->asXML();
        if (! is_string($body)) {
            throw new RuntimeException('Failed to serialize Azure Stored Access Policy XML.');
        }

        $response = $this->send(
            'PUT',
            "/{$containerName}",
            $headers,
            ['restype' => 'container', 'comp' => 'acl'],
            $body
        );

        if (! $response->successful()) {
            throw new RuntimeException($this->formatAzureError($response, "Failed to update ACL for [{$containerName}]"));
        }
    }

    /**
     * Send a SharedKey-signed HTTP request to Azure Blob Storage REST API.
     *
     * @param  array<string, string>  $headers
     * @param  array<string, string>  $queryParams
     */
    protected function send(
        string $method,
        string $path,
        array $headers = [],
        array $queryParams = [],
        ?string $body = null
    ): Response {
        $signedHeaders = $this->signRequest($method, $path, $headers, $queryParams, $body);
        $encodedPath = $this->encodeUriPath($path);
        $url = $encodedPath === '' ? "{$this->baseUrl()}/" : "{$this->baseUrl()}/{$encodedPath}";

        if ($queryParams !== []) {
            $url .= '?'.http_build_query($queryParams);
        }

        $request = Http::connectTimeout(5)
            ->timeout(10)
            ->withHeaders($signedHeaders);

        if ($body !== null) {
            $request = $request->withBody($body, $signedHeaders['Content-Type'] ?? 'application/xml');
        }

        try {
            return match (strtoupper($method)) {
                'GET' => $request->get($url),
                'PUT' => $request->put($url),
                'HEAD' => $request->head($url),
                'DELETE' => $request->delete($url),
                default => throw new InvalidArgumentException("Unsupported HTTP method [{$method}]"),
            };
        } catch (ConnectionException $e) {
            throw new RuntimeException(
                "Could not reach Azure Storage endpoint [{$this->baseUrl()}]: {$e->getMessage()}",
                0,
                $e
            );
        }
    }

    /**
     * Sign an HTTP request using Azure Storage SharedKey authorization.
     *
     * @param  array<string, string>  $headers
     * @param  array<string, string>  $queryParams
     * @return array<string, string>
     */
    protected function signRequest(
        string $method,
        string $path,
        array $headers = [],
        array $queryParams = [],
        ?string $body = null
    ): array {
        $headers['x-ms-date'] = gmdate('D, d M Y H:i:s \G\M\T');
        $headers['x-ms-version'] = $this->apiVersion();

        $msHeaders = [];
        foreach ($headers as $key => $value) {
            $lower = strtolower($key);
            if (str_starts_with($lower, 'x-ms-')) {
                $msHeaders[$lower] = trim((string) $value);
            }
        }
        ksort($msHeaders);

        $canonicalizedHeaders = '';
        foreach ($msHeaders as $key => $value) {
            $canonicalizedHeaders .= "{$key}:{$value}\n";
        }

        $encodedPath = $this->encodeUriPath($path);
        $canonicalizedResource = "/{$this->accountName()}/{$encodedPath}";

        if ($queryParams !== []) {
            $lowerQuery = [];
            foreach ($queryParams as $key => $value) {
                $lowerQuery[strtolower((string) $key)] = (string) $value;
            }
            ksort($lowerQuery);

            foreach ($lowerQuery as $key => $value) {
                $canonicalizedResource .= "\n{$key}:{$value}";
            }
        }

        $contentLength = '';
        if ($body !== null && $body !== '') {
            $contentLength = (string) strlen($body);
        }

        $stringToSign = implode("\n", [
            strtoupper($method),
            $headers['Content-Encoding'] ?? '',
            $headers['Content-Language'] ?? '',
            $contentLength,
            $headers['Content-MD5'] ?? '',
            $headers['Content-Type'] ?? '',
            '', // Date
            '', // If-Modified-Since
            '', // If-Match
            '', // If-None-Match
            '', // If-Unmodified-Since
            '', // Range
            $canonicalizedHeaders.$canonicalizedResource,
        ]);

        $signingKey = $this->resolveBinaryAccountKey(false);
        $signature = base64_encode(hash_hmac('sha256', $stringToSign, $signingKey, true));
        $headers['Authorization'] = "SharedKey {$this->accountName()}:{$signature}";

        return $headers;
    }

    /**
     * Build version-accurate Azure Blob Service SAS StringToSign.
     */
    protected function buildServiceSasStringToSign(
        string $permissions,
        string $startIso,
        string $expiryIso,
        string $canonicalizedResource,
        string $policyId,
        string $allowedIp,
        string $protocol,
        string $apiVersion,
        string $signedResource
    ): string {
        $lines = [
            $permissions,
            $startIso,
            $expiryIso,
            $canonicalizedResource,
            $policyId,
            $allowedIp,
            $protocol,
            $apiVersion,
            $signedResource,
            '', // signedSnapshotTime (2018-11-09+)
        ];

        // signedEncryptionScope was introduced in storage service version 2020-12-06
        if (strcmp($apiVersion, '2020-12-06') >= 0) {
            $lines[] = '';
        }

        array_push($lines, '', '', '', '', ''); // rscc, rscd, rsce, rscl, rsct

        return implode("\n", $lines);
    }

    /**
     * Extract the Azure error <Code> string from an XML error response.
     */
    protected function extractAzureErrorCode(Response $response): ?string
    {
        $xml = @simplexml_load_string($response->body());
        if ($xml instanceof SimpleXMLElement && isset($xml->Code)) {
            return trim((string) $xml->Code);
        }

        return null;
    }

    /**
     * Percent-encode each segment of an Azure Blob URI path for both HTTP URLs and SharedKey signing.
     */
    protected function encodeUriPath(string $path): string
    {
        $clean = trim($path, '/');
        if ($clean === '') {
            return '';
        }

        $segments = array_filter(explode('/', $clean), fn (string $segment): bool => $segment !== '');

        return implode('/', array_map('rawurlencode', $segments));
    }

    /**
     * Resolve the binary storage account key for HMAC-SHA256 signing.
     */
    protected function resolveBinaryAccountKey(bool $allowFallbackKey): string
    {
        $key = $this->accountKey();
        if ($key === '') {
            throw new RuntimeException('AZURE_STORAGE_KEY is not configured.');
        }

        $decoded = base64_decode($key, true);
        if ($decoded !== false && $decoded !== '') {
            return $decoded;
        }

        if ($allowFallbackKey) {
            return hash('sha256', $key, true);
        }

        throw new RuntimeException(
            'AZURE_STORAGE_KEY is not valid base64. Real Azure SharedKey / SAS signing requires a valid base64 key, or enable Sandbox Mode for local testing with placeholder keys.'
        );
    }

    /**
     * Ensure account name and key are present before making requests.
     */
    protected function ensureConfigured(): void
    {
        if ($this->accountName() === '' || $this->accountKey() === '') {
            throw new RuntimeException('AZURE_STORAGE_NAME and AZURE_STORAGE_KEY must be configured in your environment.');
        }
    }

    /**
     * Format an Azure REST error response into a concise message.
     */
    protected function formatAzureError(Response $response, string $prefix): string
    {
        $xml = @simplexml_load_string($response->body());
        if ($xml instanceof SimpleXMLElement && isset($xml->Message)) {
            $code = isset($xml->Code) ? (string) $xml->Code : (string) $response->status();
            $message = trim(strtok((string) $xml->Message, "\n") ?: (string) $xml->Message);
            $detail = isset($xml->AuthenticationErrorDetail)
                ? ' Detail: '.trim((string) $xml->AuthenticationErrorDetail)
                : '';

            return "{$prefix} ({$code}): {$message}{$detail}";
        }

        return "{$prefix} (HTTP {$response->status()}).";
    }

    /**
     * Mask a secret key for safe display in the admin UI.
     */
    protected function maskSecret(string $secret): ?string
    {
        if ($secret === '') {
            return null;
        }

        $len = strlen($secret);
        if ($len <= 8) {
            return str_repeat('•', $len);
        }

        return substr($secret, 0, 4).'••••'.substr($secret, -4);
    }
}
