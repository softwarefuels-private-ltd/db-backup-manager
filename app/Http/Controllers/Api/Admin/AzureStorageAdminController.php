<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\AzureContainerAccessLevel;
use App\Enums\AzurePermissionPreset;
use App\Http\Controllers\Controller;
use App\Models\AzureStorageContainer;
use App\Models\AzureStorageCredential;
use App\Services\AzureStorage\AzureStorageAdminService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use RuntimeException;

class AzureStorageAdminController extends Controller
{
    public function __construct(
        protected AzureStorageAdminService $service
    ) {}

    /**
     * Return account summary, stats, containers, and scoped credentials for the Azure admin panel.
     */
    public function overview(): JsonResponse
    {
        $containers = $this->service->listContainers(false);
        $credentials = AzureStorageCredential::with([
            'container:id,name,access_level',
            'creator:id,name,email',
        ])
            ->latest()
            ->get();

        $activeCount = $credentials->filter(fn (AzureStorageCredential $cred): bool => $cred->isActive())->count();
        $policyCount = $credentials->where('credential_type', 'policy_sas')->filter(fn (AzureStorageCredential $cred): bool => $cred->isActive())->count();

        return response()->json([
            'account' => $this->service->getAccountSummary(),
            'stats' => [
                'total_containers' => $containers->count(),
                'public_containers' => $containers->filter(
                    fn (AzureStorageContainer $container): bool => $container->access_level !== AzureContainerAccessLevel::Private
                )->count(),
                'private_containers' => $containers->filter(
                    fn (AzureStorageContainer $container): bool => $container->access_level === AzureContainerAccessLevel::Private
                )->count(),
                'total_blobs' => (int) $containers->sum('blob_count'),
                'total_storage_bytes' => (int) $containers->sum('total_size_bytes'),
                'active_credentials' => $activeCount,
                'policy_backed_credentials' => $policyCount,
                'inactive_credentials' => $credentials->count() - $activeCount,
            ],
            'containers' => $containers,
            'credentials' => $credentials,
        ]);
    }

    /**
     * Test connectivity against the configured Azure Storage account.
     */
    public function testConnection(): JsonResponse
    {
        try {
            $result = $this->service->testConnection();

            return response()->json($result, $result['success'] ? 200 : 422);
        } catch (RuntimeException $e) {
            return response()->json([
                'success' => false,
                'simulated' => $this->service->isSimulated(),
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Toggle Sandbox/Simulation mode for testing without real Azure credentials.
     */
    public function updateMode(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'simulate' => ['required', 'boolean'],
        ]);

        $simulate = (bool) $validated['simulate'];
        $this->service->setSimulated($simulate);

        return response()->json([
            'message' => $simulate
                ? 'Switched to Sandbox Mode. Container and SAS operations will be simulated locally.'
                : 'Switched to Live Azure Mode. Operations will target the configured Azure Storage endpoint.',
            'account' => $this->service->getAccountSummary(),
        ]);
    }

    /**
     * List Azure containers, optionally syncing live containers from Azure.
     */
    public function indexContainers(Request $request): JsonResponse
    {
        $sync = $request->boolean('sync');

        try {
            $containers = $this->service->listContainers($sync);

            return response()->json([
                'containers' => $containers,
                'synced' => $sync && ! $this->service->isSimulated(),
            ]);
        } catch (RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Create a new public or private Azure Storage container.
     */
    public function storeContainer(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'min:3',
                'max:63',
                'regex:/^[a-z0-9](?!.*--)[a-z0-9-]{1,61}[a-z0-9]$/',
            ],
            'access_level' => ['required', Rule::enum(AzureContainerAccessLevel::class)],
        ], [
            'name.regex' => 'Container name must contain only lowercase letters, numbers, and single hyphens, starting and ending with a letter or number.',
        ]);

        try {
            $container = $this->service->createContainer(
                $validated['name'],
                AzureContainerAccessLevel::from($validated['access_level'])
            );

            $container->loadCount(['credentials', 'activeCredentials']);

            return response()->json([
                'message' => "Container [{$container->name}] created with {$container->access_level->value} access.",
                'container' => $container,
            ], 201);
        } catch (InvalidArgumentException|RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Update a container's public or private access level.
     */
    public function updateContainerAccess(Request $request, AzureStorageContainer $container): JsonResponse
    {
        $validated = $request->validate([
            'access_level' => ['required', Rule::enum(AzureContainerAccessLevel::class)],
        ]);

        try {
            $updated = $this->service->updateContainerAccess(
                $container,
                AzureContainerAccessLevel::from($validated['access_level'])
            );

            $updated->loadCount(['credentials', 'activeCredentials']);

            return response()->json([
                'message' => "Updated [{$updated->name}] access level to {$updated->access_level->value}.",
                'container' => $updated,
            ]);
        } catch (RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Show details and summary counts for a single managed container.
     */
    public function showContainer(AzureStorageContainer $container): JsonResponse
    {
        $container->loadCount(['credentials', 'activeCredentials']);

        return response()->json([
            'account' => $this->service->getAccountSummary(),
            'container' => $container,
        ]);
    }

    /**
     * Browse a container's virtual folders and blobs via live Azure listing.
     */
    public function browseContainer(Request $request, AzureStorageContainer $container): JsonResponse
    {
        $prefix = (string) $request->query('prefix', '');
        $marker = $request->query('marker');
        $limit = (int) $request->query('limit', 100);

        try {
            $listing = $this->service->browseContainer(
                $container,
                $prefix,
                is_string($marker) ? $marker : null,
                $limit
            );

            return response()->json([
                'container' => $container->name,
                'listing' => $listing,
            ]);
        } catch (RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Upload a file into an Azure Storage container at an optional prefix path.
     */
    public function uploadContainerBlob(Request $request, AzureStorageContainer $container): JsonResponse
    {
        $validated = $request->validate([
            'file' => ['required', 'file', 'max:51200'],
            'prefix' => ['nullable', 'string', 'max:512'],
        ]);

        $file = $request->file('file');
        $prefix = trim((string) ($validated['prefix'] ?? ''), '/');
        $filename = $file->getClientOriginalName();
        $blobPath = $prefix !== '' ? "{$prefix}/{$filename}" : $filename;
        $contents = file_get_contents($file->getRealPath());

        if ($contents === false) {
            return response()->json([
                'message' => 'Failed to read uploaded file contents.',
            ], 422);
        }

        try {
            $blob = $this->service->uploadBlob(
                $container,
                $blobPath,
                $contents,
                $file->getMimeType() ?: 'application/octet-stream'
            );

            return response()->json([
                'message' => "Uploaded [{$blob['path']}] to [{$container->name}].",
                'blob' => $blob,
            ], 201);
        } catch (InvalidArgumentException|RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Create a virtual folder marker in an Azure Storage container.
     */
    public function createContainerFolder(Request $request, AzureStorageContainer $container): JsonResponse
    {
        $validated = $request->validate([
            'folder' => ['required', 'string', 'max:255'],
            'prefix' => ['nullable', 'string', 'max:512'],
        ]);

        $prefix = trim((string) ($validated['prefix'] ?? ''), '/');
        $folderName = trim($validated['folder'], '/');
        $fullFolder = $prefix !== '' ? "{$prefix}/{$folderName}" : $folderName;

        try {
            $folder = $this->service->createVirtualFolder($container, $fullFolder);

            return response()->json([
                'message' => "Created folder [{$folder['prefix']}] in [{$container->name}].",
                'folder' => $folder,
            ], 201);
        } catch (InvalidArgumentException|RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Inspect detailed Azure headers and custom metadata for a specific blob.
     */
    public function showBlobProperties(Request $request, AzureStorageContainer $container): JsonResponse
    {
        $validated = $request->validate([
            'path' => ['required', 'string', 'max:1024'],
        ]);

        try {
            $properties = $this->service->getBlobProperties($container, $validated['path']);

            return response()->json([
                'properties' => $properties,
            ]);
        } catch (InvalidArgumentException|RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Download a blob directly through the admin API.
     */
    public function downloadContainerBlob(Request $request, AzureStorageContainer $container): Response|JsonResponse
    {
        $validated = $request->validate([
            'path' => ['required', 'string', 'max:1024'],
        ]);

        try {
            $download = $this->service->downloadBlob($container, $validated['path']);
            $safeName = str_replace(['"', "\r", "\n"], '', $download['filename']);

            return response($download['content'], 200, [
                'Content-Type' => $download['content_type'],
                'Content-Length' => (string) $download['size'],
                'Content-Disposition' => "attachment; filename=\"{$safeName}\"",
            ]);
        } catch (InvalidArgumentException|RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Generate a short-lived SAS URL scoped strictly to a single blob.
     */
    public function issueBlobSasLink(Request $request, AzureStorageContainer $container): JsonResponse
    {
        $validated = $request->validate([
            'path' => ['required', 'string', 'max:1024'],
            'permissions' => ['nullable', 'string', 'max:8', 'regex:/^[racwd]+$/i'],
            'ttl_hours' => ['nullable', 'integer', 'min:1', 'max:168'],
        ]);

        try {
            $sas = $this->service->buildBlobSas(
                $container,
                $validated['path'],
                $validated['permissions'] ?? 'r',
                (int) ($validated['ttl_hours'] ?? 1)
            );

            return response()->json([
                'path' => ltrim($validated['path'], '/'),
                'sas' => $sas,
            ]);
        } catch (InvalidArgumentException|RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Delete a blob from an Azure Storage container.
     */
    public function deleteContainerBlob(Request $request, AzureStorageContainer $container): JsonResponse
    {
        $validated = $request->validate([
            'path' => ['required', 'string', 'max:1024'],
        ]);

        try {
            $this->service->deleteBlob($container, $validated['path']);

            return response()->json([
                'message' => "Deleted [{$validated['path']}] from [{$container->name}].",
            ]);
        } catch (InvalidArgumentException|RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Refresh a container's file count, total storage bytes, access tiers, and Azure properties.
     */
    public function refreshContainerStats(AzureStorageContainer $container): JsonResponse
    {
        try {
            $updated = $this->service->refreshContainerStats($container);
            $updated->loadCount(['credentials', 'activeCredentials']);

            return response()->json([
                'message' => "Refreshed storage metrics for [{$updated->name}].",
                'container' => $updated,
            ]);
        } catch (RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * List blobs inside a managed container.
     */
    public function listContainerBlobs(Request $request, AzureStorageContainer $container): JsonResponse
    {
        $prefix = (string) $request->query('prefix', '');
        $limit = (int) $request->query('limit', 50);

        try {
            $blobs = $this->service->listBlobs($container, $prefix, $limit);

            return response()->json([
                'container' => $container->name,
                'blobs' => $blobs,
            ]);
        } catch (RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Delete a managed container and its scoped credentials.
     */
    public function destroyContainer(AzureStorageContainer $container): JsonResponse
    {
        $name = $container->name;

        try {
            $this->service->deleteContainer($container);

            return response()->json([
                'message' => "Container [{$name}] deleted successfully.",
            ]);
        } catch (RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * List container-scoped SAS credentials.
     */
    public function indexCredentials(Request $request): JsonResponse
    {
        $query = AzureStorageCredential::with([
            'container:id,name,access_level',
            'creator:id,name,email',
        ])->latest();

        if ($request->filled('container_id')) {
            $query->where('azure_storage_container_id', (int) $request->query('container_id'));
        }

        $status = $request->query('status');
        if ($status === 'active') {
            $query->whereNull('revoked_at')->where(function ($subQuery): void {
                $subQuery->whereNull('expires_at')->orWhere('expires_at', '>', now());
            });
        } elseif ($status === 'revoked') {
            $query->whereNotNull('revoked_at');
        } elseif ($status === 'expired') {
            $query->whereNull('revoked_at')->whereNotNull('expires_at')->where('expires_at', '<=', now());
        }

        return response()->json([
            'credentials' => $query->get(),
        ]);
    }

    /**
     * Issue a new container-scoped SAS credential with specific permissions.
     */
    public function storeCredential(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'azure_storage_container_id' => ['required', 'integer', 'exists:azure_storage_containers,id'],
            'name' => ['required', 'string', 'max:255'],
            'permission_preset' => ['required', Rule::enum(AzurePermissionPreset::class)],
            'permissions' => ['nullable', 'string', 'max:16', 'regex:/^[racwdlRACWDL]+$/'],
            'starts_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date', 'after:now'],
            'ttl_hours' => ['nullable', 'integer', 'min:1', 'max:8760'],
            'never_expires' => ['nullable', 'boolean'],
            'protocol' => ['nullable', Rule::in(['https', 'https,http'])],
            'allowed_ip' => [
                'nullable',
                'string',
                'max:64',
                'regex:/^(\d{1,3}\.){3}\d{1,3}(-(\d{1,3}\.){3}\d{1,3})?$/',
            ],
            'use_stored_policy' => ['nullable', 'boolean'],
        ], [
            'permissions.regex' => 'Permissions may only contain Azure Blob flags: r (Read), a (Add), c (Create), w (Write), d (Delete), l (List).',
            'allowed_ip.regex' => 'Allowed IP must be a valid IPv4 address or IPv4 range (e.g. 203.0.113.10 or 203.0.113.1-203.0.113.50).',
        ]);

        if (
            $validated['permission_preset'] === AzurePermissionPreset::Custom->value
            && empty($validated['permissions'])
        ) {
            return response()->json([
                'message' => 'Custom permission preset requires at least one permission flag.',
            ], 422);
        }

        $container = AzureStorageContainer::findOrFail($validated['azure_storage_container_id']);

        $startsAt = ! empty($validated['starts_at'])
            ? Carbon::parse($validated['starts_at'])
            : now()->subMinutes(5);

        $neverExpires = (bool) ($validated['never_expires'] ?? false);
        $expiresAt = null;
        if (! $neverExpires) {
            $expiresAt = ! empty($validated['expires_at'])
                ? Carbon::parse($validated['expires_at'])
                : now()->addHours((int) ($validated['ttl_hours'] ?? 24));
        }

        try {
            $credential = $this->service->issueCredential($container, [
                'name' => $validated['name'],
                'permission_preset' => $validated['permission_preset'],
                'permissions' => $validated['permissions'] ?? null,
                'starts_at' => $startsAt,
                'expires_at' => $expiresAt,
                'never_expires' => $neverExpires,
                'protocol' => $validated['protocol'] ?? 'https',
                'allowed_ip' => $validated['allowed_ip'] ?? null,
                'use_stored_policy' => $neverExpires || (bool) ($validated['use_stored_policy'] ?? false),
            ], $request->user());

            $credential->load(['container:id,name,access_level', 'creator:id,name,email']);

            return response()->json([
                'message' => "Issued container-scoped credential [{$credential->name}] for [{$container->name}].",
                'credential' => $credential,
                'secrets' => $credential->revealSecrets(),
            ], 201);
        } catch (InvalidArgumentException|RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Reveal the unmasked SAS token, URL, and connection string for an issued credential.
     */
    public function revealCredentialSecret(AzureStorageCredential $credential): JsonResponse
    {
        return response()->json([
            'credential_id' => $credential->id,
            'secrets' => $credential->revealSecrets(),
        ]);
    }

    /**
     * Verify a credential's SAS token scope and validity.
     */
    public function verifyCredential(AzureStorageCredential $credential): JsonResponse
    {
        $result = $this->service->verifyCredential($credential);

        return response()->json($result, $result['valid'] ? 200 : 422);
    }

    /**
     * Revoke an issued credential (and remove its Azure Stored Access Policy if attached).
     */
    public function revokeCredential(AzureStorageCredential $credential): JsonResponse
    {
        try {
            $revoked = $this->service->revokeCredential($credential);

            return response()->json([
                'message' => "Credential [{$revoked->name}] has been revoked.",
                'credential' => $revoked,
            ]);
        } catch (RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Delete a credential record from the admin audit list.
     */
    public function destroyCredential(AzureStorageCredential $credential): JsonResponse
    {
        if ($credential->revoked_at === null && $credential->policy_id !== null) {
            try {
                $this->service->revokeCredential($credential);
            } catch (RuntimeException $e) {
                return response()->json([
                    'message' => "Could not remove Azure Stored Access Policy before deleting: {$e->getMessage()}",
                ], 422);
            }
        }

        $name = $credential->name;
        $credential->delete();

        return response()->json([
            'message' => "Credential [{$name}] removed.",
        ]);
    }
}
