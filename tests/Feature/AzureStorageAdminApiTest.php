<?php

namespace Tests\Feature;

use App\Enums\AzureContainerAccessLevel;
use App\Models\AzureStorageContainer;
use App\Models\AzureStorageCredential;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AzureStorageAdminApiTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected string $validKey;

    protected function setUp(): void
    {
        parent::setUp();

        $this->validKey = base64_encode('feature-test-azure-storage-key-32bytes');

        Config::set('services.azure_storage', [
            'account_name' => 'filesystem',
            'account_key' => $this->validKey,
            'default_container' => 'helpsystem-container',
            'endpoint' => null,
            'api_version' => '2020-10-02',
            'simulate' => false,
        ]);

        $this->user = User::factory()->create();
    }

    public function test_admin_azure_endpoints_require_authentication(): void
    {
        $this->getJson('/api/v1/admin/azure-storage/overview')
            ->assertStatus(401);

        $this->postJson('/api/v1/admin/azure-storage/containers', [
            'name' => 'test-container',
            'access_level' => 'private',
        ])->assertStatus(401);
    }

    public function test_overview_returns_redacted_account_config_and_stats(): void
    {
        Sanctum::actingAs($this->user);

        $response = $this->getJson('/api/v1/admin/azure-storage/overview');

        $response->assertOk()
            ->assertJsonPath('account.account_name', 'filesystem')
            ->assertJsonPath('account.default_container', 'helpsystem-container')
            ->assertJsonPath('account.has_account_key', true)
            ->assertJsonMissing(['account_key' => $this->validKey]);
    }

    public function test_can_create_update_and_delete_containers_via_api(): void
    {
        Sanctum::actingAs($this->user);

        Http::fake([
            'https://filesystem.blob.core.windows.net/app-public-assets?restype=container' => function ($request) {
                return match ($request->method()) {
                    'PUT' => Http::response('', 201, ['ETag' => '"0xABC"']),
                    'DELETE' => Http::response('', 202),
                    default => Http::response('', 200),
                };
            },
            'https://filesystem.blob.core.windows.net/app-public-assets?restype=container&comp=acl' => Http::sequence()
                ->push('<SignedIdentifiers/>', 200)
                ->push('', 200),
        ]);

        // Validation failure on invalid Azure container name
        $this->postJson('/api/v1/admin/azure-storage/containers', [
            'name' => 'Invalid_Name',
            'access_level' => 'private',
        ])->assertStatus(422)->assertJsonValidationErrors(['name']);

        // Create public blob container
        $createRes = $this->postJson('/api/v1/admin/azure-storage/containers', [
            'name' => 'app-public-assets',
            'access_level' => 'blob',
        ]);

        $createRes->assertStatus(201)
            ->assertJsonPath('container.name', 'app-public-assets')
            ->assertJsonPath('container.access_level', 'blob');

        $containerId = $createRes->json('container.id');

        // Change container to private
        $this->patchJson("/api/v1/admin/azure-storage/containers/{$containerId}/access", [
            'access_level' => 'private',
        ])->assertOk()
            ->assertJsonPath('container.access_level', 'private');

        // Delete container
        $this->deleteJson("/api/v1/admin/azure-storage/containers/{$containerId}")
            ->assertOk();

        $this->assertDatabaseMissing('azure_storage_containers', ['id' => $containerId]);
    }

    public function test_can_issue_reveal_verify_revoke_and_delete_container_scoped_credentials(): void
    {
        Sanctum::actingAs($this->user);

        // Switch to Sandbox Mode via API
        $this->postJson('/api/v1/admin/azure-storage/mode', ['simulate' => true])
            ->assertOk()
            ->assertJsonPath('account.simulate', true);

        $container = AzureStorageContainer::create([
            'name' => 'helpsystem-container',
            'access_level' => AzureContainerAccessLevel::Private,
            'account_name' => 'filesystem',
            'is_simulated' => true,
        ]);

        // Issue Read-Only credential scoped strictly to helpsystem-container
        $issueRes = $this->postJson('/api/v1/admin/azure-storage/credentials', [
            'azure_storage_container_id' => $container->id,
            'name' => 'Reporting ReadOnly Token',
            'permission_preset' => 'read_only',
            'ttl_hours' => 48,
            'protocol' => 'https',
            'allowed_ip' => '198.51.100.25',
            'use_stored_policy' => true,
        ]);

        $issueRes->assertStatus(201)
            ->assertJsonPath('credential.permissions', 'rl')
            ->assertJsonPath('credential.credential_type', 'policy_sas')
            ->assertJsonStructure([
                'secrets' => ['sas_token', 'sas_url', 'connection_string'],
            ]);

        $credentialId = $issueRes->json('credential.id');

        // List endpoint should mask secrets and never expose raw sas_token
        $listRes = $this->getJson('/api/v1/admin/azure-storage/credentials');
        $listRes->assertOk()
            ->assertJsonPath('credentials.0.id', $credentialId)
            ->assertJsonMissingPath('credentials.0.sas_token');

        // Explicit reveal endpoint returns full secrets
        $this->getJson("/api/v1/admin/azure-storage/credentials/{$credentialId}/secret")
            ->assertOk()
            ->assertJsonStructure([
                'secrets' => ['sas_token', 'sas_url', 'connection_string'],
            ]);

        // Verify credential
        $this->postJson("/api/v1/admin/azure-storage/credentials/{$credentialId}/verify")
            ->assertOk()
            ->assertJsonPath('valid', true);

        // Revoke credential
        $this->postJson("/api/v1/admin/azure-storage/credentials/{$credentialId}/revoke")
            ->assertOk()
            ->assertJsonPath('credential.status', 'revoked');

        // Verify after revoke returns 422
        $this->postJson("/api/v1/admin/azure-storage/credentials/{$credentialId}/verify")
            ->assertStatus(422)
            ->assertJsonPath('valid', false)
            ->assertJsonPath('status', 'revoked');

        // Delete credential audit entry
        $this->deleteJson("/api/v1/admin/azure-storage/credentials/{$credentialId}")
            ->assertOk();

        $this->assertDatabaseMissing('azure_storage_credentials', ['id' => $credentialId]);
    }

    public function test_live_verification_uses_only_sas_token_without_shared_key(): void
    {
        Sanctum::actingAs($this->user);

        $container = AzureStorageContainer::create([
            'name' => 'live-verify-container',
            'access_level' => AzureContainerAccessLevel::Private,
            'account_name' => 'filesystem',
            'is_simulated' => false,
        ]);

        $issueRes = $this->postJson('/api/v1/admin/azure-storage/credentials', [
            'azure_storage_container_id' => $container->id,
            'name' => 'Live ReadOnly Check',
            'permission_preset' => 'read_only',
            'ttl_hours' => 24,
        ]);

        $issueRes->assertStatus(201);
        $credentialId = $issueRes->json('credential.id');
        $credential = AzureStorageCredential::findOrFail($credentialId);

        Http::fake([
            'https://filesystem.blob.core.windows.net/live-verify-container*' => function ($request) {
                $this->assertEmpty($request->header('Authorization'));
                $this->assertStringContainsString('comp=list', $request->url());
                $this->assertStringContainsString('sp=rl', $request->url());

                return Http::response('<EnumerationResults><Blobs/></EnumerationResults>', 200);
            },
        ]);

        $this->postJson("/api/v1/admin/azure-storage/credentials/{$credential->id}/verify")
            ->assertOk()
            ->assertJsonPath('valid', true)
            ->assertJsonPath('simulated', false);
    }

    public function test_can_issue_never_expiring_credential_until_revoked(): void
    {
        Sanctum::actingAs($this->user);

        $this->postJson('/api/v1/admin/azure-storage/mode', ['simulate' => true])
            ->assertOk();

        $container = AzureStorageContainer::create([
            'name' => 'indefinite-api-container',
            'access_level' => AzureContainerAccessLevel::Private,
            'account_name' => 'filesystem',
            'is_simulated' => true,
        ]);

        $issueRes = $this->postJson('/api/v1/admin/azure-storage/credentials', [
            'azure_storage_container_id' => $container->id,
            'name' => 'Permanent Worker Key',
            'permission_preset' => 'write_only',
            'never_expires' => true,
        ]);

        $issueRes->assertStatus(201)
            ->assertJsonPath('credential.expires_at', null)
            ->assertJsonPath('credential.credential_type', 'policy_sas')
            ->assertJsonPath('credential.status', 'active');

        $credentialId = $issueRes->json('credential.id');

        $this->getJson('/api/v1/admin/azure-storage/credentials?status=active')
            ->assertOk()
            ->assertJsonFragment(['id' => $credentialId]);

        $this->postJson("/api/v1/admin/azure-storage/credentials/{$credentialId}/verify")
            ->assertOk()
            ->assertJsonPath('valid', true);

        $this->postJson("/api/v1/admin/azure-storage/credentials/{$credentialId}/revoke")
            ->assertOk()
            ->assertJsonPath('credential.status', 'revoked');
    }

    public function test_refresh_container_stats_endpoint_updates_overview_totals(): void
    {
        Sanctum::actingAs($this->user);

        $container = AzureStorageContainer::create([
            'name' => 'stats-api-container',
            'access_level' => AzureContainerAccessLevel::Private,
            'account_name' => 'filesystem',
            'is_simulated' => true,
            'metadata' => [
                'simulated_blobs' => [
                    [
                        'name' => 'backup.sql.gz',
                        'size' => 2048,
                        'content_type' => 'application/gzip',
                        'blob_type' => 'BlockBlob',
                        'access_tier' => 'Hot',
                        'last_modified' => '2026-12-06T12:00:00Z',
                    ],
                    [
                        'name' => 'manifest.json',
                        'size' => 512,
                        'content_type' => 'application/json',
                        'blob_type' => 'BlockBlob',
                        'access_tier' => 'Cool',
                        'last_modified' => '2026-12-06T12:05:00Z',
                    ],
                ],
            ],
        ]);

        $this->postJson("/api/v1/admin/azure-storage/containers/{$container->id}/refresh-stats")
            ->assertOk()
            ->assertJsonPath('container.blob_count', 2)
            ->assertJsonPath('container.total_size_bytes', 2560);

        $this->getJson('/api/v1/admin/azure-storage/overview')
            ->assertOk()
            ->assertJsonPath('stats.total_blobs', 2)
            ->assertJsonPath('stats.total_storage_bytes', 2560);
    }

    public function test_connection_timeout_returns_clean_422_error(): void
    {
        Sanctum::actingAs($this->user);

        $container = AzureStorageContainer::create([
            'name' => 'unreachable-container',
            'access_level' => AzureContainerAccessLevel::Private,
            'account_name' => 'filesystem',
            'is_simulated' => false,
        ]);

        Http::fake([
            'https://filesystem.blob.core.windows.net/*' => function () {
                throw new ConnectionException('cURL error 28: Connection timed out after 5000 milliseconds');
            },
        ]);

        $this->postJson("/api/v1/admin/azure-storage/containers/{$container->id}/refresh-stats")
            ->assertStatus(422)
            ->assertJsonFragment([
                'message' => 'Could not reach Azure Storage endpoint [https://filesystem.blob.core.windows.net]: cURL error 28: Connection timed out after 5000 milliseconds',
            ]);
    }

    public function test_container_file_manager_endpoints_browse_upload_download_sas_and_delete(): void
    {
        Sanctum::actingAs($this->user);

        $container = AzureStorageContainer::create([
            'name' => 'fm-container',
            'access_level' => AzureContainerAccessLevel::Private,
            'account_name' => 'filesystem',
            'is_simulated' => false,
        ]);

        $browseXml = <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<EnumerationResults>
  <Blobs>
    <BlobPrefix><Name>uploads/</Name></BlobPrefix>
    <Blob>
      <Name>notes.txt</Name>
      <Properties>
        <Content-Length>11</Content-Length>
        <Content-Type>text/plain</Content-Type>
        <BlobType>BlockBlob</BlobType>
        <AccessTier>Hot</AccessTier>
      </Properties>
    </Blob>
  </Blobs>
</EnumerationResults>
XML;

        Http::fake([
            'https://filesystem.blob.core.windows.net/fm-container?restype=container&comp=list&delimiter=%2F&maxresults=100' => Http::response($browseXml, 200),
            'https://filesystem.blob.core.windows.net/fm-container/uploads/report.txt' => function ($request) {
                return match ($request->method()) {
                    'PUT' => Http::response('', 201, ['ETag' => '"0x1"']),
                    'GET' => Http::response('report body', 200, ['Content-Type' => 'text/plain']),
                    'HEAD' => Http::response('', 200, ['Content-Length' => '11', 'Content-Type' => 'text/plain']),
                    'DELETE' => Http::response('', 202),
                    default => Http::response('', 404),
                };
            },
            'https://filesystem.blob.core.windows.net/fm-container/uploads/sub/.keep' => Http::response('', 201),
        ]);

        // Show container
        $this->getJson("/api/v1/admin/azure-storage/containers/{$container->id}")
            ->assertOk()
            ->assertJsonPath('container.name', 'fm-container');

        // Browse root
        $this->getJson("/api/v1/admin/azure-storage/containers/{$container->id}/browse")
            ->assertOk()
            ->assertJsonPath('listing.folders.0.name', 'uploads')
            ->assertJsonPath('listing.files.0.name', 'notes.txt');

        // Upload file
        $file = UploadedFile::fake()->createWithContent('report.txt', 'report body');
        $this->post("/api/v1/admin/azure-storage/containers/{$container->id}/blobs/upload", [
            'file' => $file,
            'prefix' => 'uploads',
        ])->assertStatus(201)
            ->assertJsonPath('blob.path', 'uploads/report.txt');

        // Create folder
        $this->postJson("/api/v1/admin/azure-storage/containers/{$container->id}/blobs/folder", [
            'folder' => 'sub',
            'prefix' => 'uploads',
        ])->assertStatus(201)
            ->assertJsonPath('folder.prefix', 'uploads/sub/');

        // Properties
        $this->getJson("/api/v1/admin/azure-storage/containers/{$container->id}/blobs/properties?path=uploads/report.txt")
            ->assertOk()
            ->assertJsonPath('properties.size', 11);

        // Download
        $download = $this->get("/api/v1/admin/azure-storage/containers/{$container->id}/blobs/download?path=uploads/report.txt");
        $download->assertOk();
        $this->assertSame('report body', $download->getContent());

        // Blob SAS link
        $this->postJson("/api/v1/admin/azure-storage/containers/{$container->id}/blobs/sas", [
            'path' => 'uploads/report.txt',
            'ttl_hours' => 6,
        ])->assertOk()
            ->assertJsonPath('sas.permissions', 'r');

        // Delete blob
        $this->deleteJson("/api/v1/admin/azure-storage/containers/{$container->id}/blobs", [
            'path' => 'uploads/report.txt',
        ])->assertOk();
    }
}
