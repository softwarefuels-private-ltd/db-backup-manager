<?php

namespace Tests\Unit;

use App\Enums\AzureContainerAccessLevel;
use App\Enums\AzurePermissionPreset;
use App\Models\AzureStorageContainer;
use App\Services\AzureStorage\AzureStorageAdminService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AzureStorageAdminServiceTest extends TestCase
{
    use RefreshDatabase;

    protected string $validKey;

    protected AzureStorageAdminService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->validKey = base64_encode('unit-test-azure-storage-key-32bytes!!');

        Config::set('services.azure_storage', [
            'account_name' => 'mytestaccount',
            'account_key' => $this->validKey,
            'default_container' => 'helpsystem-container',
            'endpoint' => null,
            'api_version' => '2020-10-02',
            'simulate' => false,
        ]);

        $this->service = app(AzureStorageAdminService::class);
    }

    public function test_create_public_and_private_containers_sends_expected_azure_headers(): void
    {
        Http::fake([
            'https://mytestaccount.blob.core.windows.net/private-docs?restype=container' => function ($request) {
                $this->assertSame('PUT', $request->method());
                $this->assertEmpty($request->header('x-ms-blob-public-access'));
                $this->assertStringStartsWith('SharedKey mytestaccount:', $request->header('Authorization')[0]);

                return Http::response('', 201, ['ETag' => '"0x123"']);
            },
            'https://mytestaccount.blob.core.windows.net/public-media?restype=container' => function ($request) {
                $this->assertSame('PUT', $request->method());
                $this->assertSame('blob', $request->header('x-ms-blob-public-access')[0]);

                return Http::response('', 201, ['ETag' => '"0x456"']);
            },
        ]);

        $private = $this->service->createContainer('private-docs', AzureContainerAccessLevel::Private);
        $public = $this->service->createContainer('public-media', AzureContainerAccessLevel::Blob);

        $this->assertSame(AzureContainerAccessLevel::Private, $private->access_level);
        $this->assertSame(AzureContainerAccessLevel::Blob, $public->access_level);
        Http::assertSentCount(2);
    }

    public function test_update_container_access_preserves_existing_stored_access_policies(): void
    {
        $container = AzureStorageContainer::create([
            'name' => 'assets-container',
            'access_level' => AzureContainerAccessLevel::Private,
            'account_name' => 'mytestaccount',
            'is_simulated' => false,
        ]);

        $existingAclXml = <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<SignedIdentifiers>
  <SignedIdentifier>
    <Id>pol-existing123</Id>
    <AccessPolicy>
      <Start>2026-01-01T00:00:00Z</Start>
      <Expiry>2027-01-01T00:00:00Z</Expiry>
      <Permission>rl</Permission>
    </AccessPolicy>
  </SignedIdentifier>
</SignedIdentifiers>
XML;

        Http::fake([
            'https://mytestaccount.blob.core.windows.net/assets-container?restype=container&comp=acl' => Http::sequence()
                ->push($existingAclXml, 200)
                ->push('', 200),
        ]);

        $updated = $this->service->updateContainerAccess($container, AzureContainerAccessLevel::Container);

        $this->assertSame(AzureContainerAccessLevel::Container, $updated->access_level);

        Http::assertSent(function ($request): bool {
            return $request->method() === 'PUT'
                && ($request->header('x-ms-blob-public-access')[0] ?? null) === 'container'
                && str_contains($request->body(), 'pol-existing123');
        });
    }

    public function test_issue_container_scoped_sas_generates_canonical_permissions_and_signature(): void
    {
        $container = AzureStorageContainer::create([
            'name' => 'scoped-bucket',
            'access_level' => AzureContainerAccessLevel::Private,
            'account_name' => 'mytestaccount',
            'is_simulated' => true,
        ]);

        $readOnly = $this->service->issueCredential($container, [
            'name' => 'Reader Client',
            'permission_preset' => AzurePermissionPreset::ReadOnly,
            'expires_at' => now()->addHours(12),
            'protocol' => 'https',
            'allowed_ip' => '203.0.113.10',
        ]);

        $this->assertSame('rl', $readOnly->permissions);
        parse_str($readOnly->sas_token, $query);
        $this->assertSame('c', $query['sr']);
        $this->assertSame('rl', $query['sp']);
        $this->assertSame('https', $query['spr']);
        $this->assertSame('203.0.113.10', $query['sip']);
        $this->assertNotEmpty($query['sig']);
        $this->assertStringStartsWith('https://mytestaccount.blob.core.windows.net/scoped-bucket?', $readOnly->sas_url);
        $this->assertStringContainsString('SharedAccessSignature=', $readOnly->connection_string);

        $custom = $this->service->issueCredential($container, [
            'name' => 'Writer Uploader',
            'permission_preset' => AzurePermissionPreset::Custom,
            'permissions' => 'wca',
            'expires_at' => now()->addDay(),
        ]);

        // Normalized into canonical Azure order (a, c, w)
        $this->assertSame('acw', $custom->permissions);
    }

    public function test_policy_backed_credential_creates_and_revokes_azure_acl_policy(): void
    {
        $container = AzureStorageContainer::create([
            'name' => 'policy-container',
            'access_level' => AzureContainerAccessLevel::Private,
            'account_name' => 'mytestaccount',
            'is_simulated' => false,
        ]);

        $storedAclXml = '<SignedIdentifiers/>';

        Http::fake([
            'https://mytestaccount.blob.core.windows.net/policy-container?restype=container&comp=acl' => function ($request) use (&$storedAclXml) {
                if ($request->method() === 'GET') {
                    return Http::response($storedAclXml, 200);
                }

                $storedAclXml = $request->body();

                return Http::response('', 200);
            },
        ]);

        $credential = $this->service->issueCredential($container, [
            'name' => 'Revocable ReadWrite',
            'permission_preset' => AzurePermissionPreset::ReadWrite,
            'expires_at' => now()->addDays(7),
            'use_stored_policy' => true,
        ]);

        $this->assertSame('policy_sas', $credential->credential_type);
        $this->assertNotNull($credential->policy_id);
        $this->assertStringContainsString($credential->policy_id, $storedAclXml);
        parse_str($credential->sas_token, $query);
        $this->assertSame($credential->policy_id, $query['si']);
        $this->assertArrayNotHasKey('sp', $query);

        $revoked = $this->service->revokeCredential($credential);
        $this->assertNotNull($revoked->revoked_at);
        $this->assertSame('revoked', $revoked->status);
        $this->assertStringNotContainsString($credential->policy_id, $storedAclXml);
    }

    public function test_sandbox_mode_supports_placeholder_non_base64_keys(): void
    {
        Config::set('services.azure_storage.account_name', 'filesystem');
        Config::set('services.azure_storage.account_key', 'J8E5DigE4nSgnep5WZ5sXu+x/v');
        $this->service->setSimulated(true);

        $container = $this->service->createContainer('helpsystem-container', AzureContainerAccessLevel::Private);
        $credential = $this->service->issueCredential($container, [
            'name' => 'Sandbox ReadOnly',
            'permission_preset' => AzurePermissionPreset::ReadOnly,
            'expires_at' => now()->addHours(24),
        ]);

        $verification = $this->service->verifyCredential($credential);

        $this->assertTrue($container->is_simulated);
        $this->assertTrue($verification['valid']);
        $this->assertTrue($verification['simulated']);
    }

    public function test_never_expiring_credential_creates_policy_without_expiry_until_revoked(): void
    {
        $container = AzureStorageContainer::create([
            'name' => 'indefinite-container',
            'access_level' => AzureContainerAccessLevel::Private,
            'account_name' => 'mytestaccount',
            'is_simulated' => false,
        ]);

        $storedAclXml = '<SignedIdentifiers/>';

        Http::fake([
            'https://mytestaccount.blob.core.windows.net/indefinite-container?restype=container&comp=acl' => function ($request) use (&$storedAclXml) {
                if ($request->method() === 'GET') {
                    return Http::response($storedAclXml, 200);
                }

                $storedAclXml = $request->body();

                return Http::response('', 200);
            },
        ]);

        $credential = $this->service->issueCredential($container, [
            'name' => 'Indefinite Service Key',
            'permission_preset' => AzurePermissionPreset::ReadWrite,
            'never_expires' => true,
        ]);

        $this->assertNull($credential->expires_at);
        $this->assertSame('policy_sas', $credential->credential_type);
        $this->assertSame('active', $credential->status);
        $this->assertTrue($credential->isActive());
        $this->assertStringContainsString($credential->policy_id, $storedAclXml);
        $this->assertStringContainsString('<Expiry>9999-12-31T23:59:59Z</Expiry>', $storedAclXml);

        parse_str($credential->sas_token, $query);
        $this->assertSame($credential->policy_id, $query['si']);
        $this->assertArrayNotHasKey('se', $query);
    }

    public function test_refresh_container_stats_computes_file_count_space_and_azure_properties(): void
    {
        $container = AzureStorageContainer::create([
            'name' => 'telemetry-container',
            'access_level' => AzureContainerAccessLevel::Private,
            'account_name' => 'mytestaccount',
            'is_simulated' => false,
        ]);

        $page1Xml = <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<EnumerationResults>
  <Blobs>
    <Blob>
      <Name>reports/q1.pdf</Name>
      <Properties>
        <Content-Length>1024</Content-Length>
        <Content-Type>application/pdf</Content-Type>
        <BlobType>BlockBlob</BlobType>
        <AccessTier>Hot</AccessTier>
        <Last-Modified>Mon, 01 Dec 2026 10:00:00 GMT</Last-Modified>
      </Properties>
    </Blob>
    <Blob>
      <Name>archive/2025.zip</Name>
      <Properties>
        <Content-Length>4096</Content-Length>
        <Content-Type>application/zip</Content-Type>
        <BlobType>BlockBlob</BlobType>
        <AccessTier>Cool</AccessTier>
        <Last-Modified>Wed, 03 Dec 2026 15:30:00 GMT</Last-Modified>
      </Properties>
    </Blob>
  </Blobs>
  <NextMarker>page2</NextMarker>
</EnumerationResults>
XML;

        $page2Xml = <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<EnumerationResults>
  <Blobs>
    <Blob>
      <Name>logs/app.log</Name>
      <Properties>
        <Content-Length>512</Content-Length>
        <Content-Type>text/plain</Content-Type>
        <BlobType>AppendBlob</BlobType>
        <AccessTier>Hot</AccessTier>
        <Last-Modified>Thu, 04 Dec 2026 08:00:00 GMT</Last-Modified>
      </Properties>
    </Blob>
  </Blobs>
  <NextMarker />
</EnumerationResults>
XML;

        Http::fake([
            'https://mytestaccount.blob.core.windows.net/telemetry-container?restype=container' => Http::response('', 200, [
                'ETag' => '"0x999"',
                'Last-Modified' => 'Thu, 04 Dec 2026 08:00:00 GMT',
                'x-ms-blob-public-access' => 'blob',
                'x-ms-lease-status' => 'unlocked',
                'x-ms-lease-state' => 'available',
                'x-ms-has-immutability-policy' => 'true',
                'x-ms-has-legal-hold' => 'false',
                'x-ms-default-encryption-scope' => '$account-encryption-key',
                'x-ms-meta-department' => 'finance',
            ]),
            'https://mytestaccount.blob.core.windows.net/telemetry-container?restype=container&comp=list&maxresults=5000' => Http::response($page1Xml, 200),
            'https://mytestaccount.blob.core.windows.net/telemetry-container?restype=container&comp=list&maxresults=5000&marker=page2' => Http::response($page2Xml, 200),
        ]);

        $updated = $this->service->refreshContainerStats($container);

        $this->assertSame(3, $updated->blob_count);
        $this->assertSame(5632, $updated->total_size_bytes);
        $this->assertSame(AzureContainerAccessLevel::Blob, $updated->access_level);
        $this->assertSame('unlocked', $updated->lease_status);
        $this->assertSame('available', $updated->lease_state);
        $this->assertTrue($updated->has_immutability_policy);
        $this->assertFalse($updated->has_legal_hold);
        $this->assertSame('$account-encryption-key', $updated->default_encryption_scope);
        $this->assertSame(2, $updated->metadata['access_tiers']['Hot']['count']);
        $this->assertSame(1536, $updated->metadata['access_tiers']['Hot']['bytes']);
        $this->assertSame(1, $updated->metadata['access_tiers']['Cool']['count']);
        $this->assertSame('finance', $updated->metadata['azure_meta']['department']);
    }

    public function test_browse_container_parses_virtual_folders_files_and_next_marker(): void
    {
        $container = AzureStorageContainer::create([
            'name' => 'browse-container',
            'access_level' => AzureContainerAccessLevel::Private,
            'account_name' => 'mytestaccount',
            'is_simulated' => false,
        ]);

        $browseXml = <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<EnumerationResults>
  <Blobs>
    <BlobPrefix>
      <Name>backups/2026/</Name>
    </BlobPrefix>
    <Blob>
      <Name>backups/</Name>
      <Properties>
        <Content-Length>0</Content-Length>
      </Properties>
    </Blob>
    <Blob>
      <Name>backups/readme.txt</Name>
      <Properties>
        <Content-Length>256</Content-Length>
        <Content-Type>text/plain</Content-Type>
        <BlobType>BlockBlob</BlobType>
        <AccessTier>Hot</AccessTier>
        <Etag>"0x100"</Etag>
        <Last-Modified>Sun, 06 Dec 2026 12:00:00 GMT</Last-Modified>
      </Properties>
    </Blob>
  </Blobs>
  <NextMarker>marker-abc</NextMarker>
</EnumerationResults>
XML;

        Http::fake([
            'https://mytestaccount.blob.core.windows.net/browse-container?restype=container&comp=list&delimiter=%2F&maxresults=100&prefix=backups%2F' => Http::response($browseXml, 200),
        ]);

        $listing = $this->service->browseContainer($container, 'backups/');

        $this->assertFalse($listing['simulated']);
        $this->assertSame('backups/', $listing['prefix']);
        $this->assertSame('marker-abc', $listing['next_marker']);
        $this->assertCount(1, $listing['folders']);
        $this->assertSame('2026', $listing['folders'][0]['name']);
        $this->assertSame('backups/2026/', $listing['folders'][0]['prefix']);
        $this->assertCount(1, $listing['files']);
        $this->assertSame('readme.txt', $listing['files'][0]['name']);
        $this->assertSame('backups/readme.txt', $listing['files'][0]['path']);
        $this->assertSame(256, $listing['files'][0]['size']);
    }

    public function test_upload_download_properties_delete_and_blob_sas_work_against_azure(): void
    {
        $container = AzureStorageContainer::create([
            'name' => 'files-container',
            'access_level' => AzureContainerAccessLevel::Private,
            'account_name' => 'mytestaccount',
            'is_simulated' => false,
        ]);

        Http::fake([
            'https://mytestaccount.blob.core.windows.net/files-container/docs/hello%20world.txt' => function ($request) {
                return match ($request->method()) {
                    'PUT' => Http::response('', 201, ['ETag' => '"0xUPLOAD"']),
                    'GET' => Http::response('hello azure content', 200, ['Content-Type' => 'text/plain']),
                    'HEAD' => Http::response('', 200, [
                        'Content-Length' => '19',
                        'Content-Type' => 'text/plain',
                        'x-ms-blob-type' => 'BlockBlob',
                        'x-ms-access-tier' => 'Hot',
                        'x-ms-server-encrypted' => 'true',
                        'x-ms-meta-author' => 'admin',
                    ]),
                    'DELETE' => Http::response('', 202),
                    default => Http::response('', 404),
                };
            },
        ]);

        $uploaded = $this->service->uploadBlob($container, 'docs/hello world.txt', 'hello azure content', 'text/plain');
        $this->assertSame('docs/hello world.txt', $uploaded['path']);
        $this->assertSame(19, $uploaded['size']);

        $downloaded = $this->service->downloadBlob($container, 'docs/hello world.txt');
        $this->assertSame('hello azure content', $downloaded['content']);
        $this->assertSame('hello world.txt', $downloaded['filename']);

        $props = $this->service->getBlobProperties($container, 'docs/hello world.txt');
        $this->assertSame(19, $props['size']);
        $this->assertTrue($props['server_encrypted']);
        $this->assertSame('admin', $props['metadata']['author']);

        $sas = $this->service->buildBlobSas($container, 'docs/hello world.txt', 'r', 2);
        parse_str($sas['sas_token'], $query);
        $this->assertSame('b', $query['sr']);
        $this->assertSame('r', $query['sp']);
        $this->assertStringContainsString('/files-container/docs/hello%20world.txt?', $sas['sas_url']);

        $this->service->deleteBlob($container, 'docs/hello world.txt');
        Http::assertSentCount(4);
    }

    public function test_sas_signature_matches_azure_version_line_count_and_decoded_resource(): void
    {
        $container = AzureStorageContainer::create([
            'name' => 'sig-check-container',
            'access_level' => AzureContainerAccessLevel::Private,
            'account_name' => 'mytestaccount',
            'is_simulated' => true,
        ]);

        // 1. Default 2022-11-02 (16 lines including signedEncryptionScope)
        Config::set('services.azure_storage.api_version', '2022-11-02');
        $startsAt = now()->setTime(10, 0, 0)->utc();
        $expiresAt = $startsAt->copy()->addHours(2);

        $sasV2 = $this->service->buildContainerSas('sig-check-container', 'rl', $startsAt, $expiresAt, 'https');
        parse_str($sasV2['sas_token'], $q2);

        $expectedStringV2 = implode("\n", [
            'rl',
            $startsAt->format('Y-m-d\TH:i:s\Z'),
            $expiresAt->format('Y-m-d\TH:i:s\Z'),
            '/blob/mytestaccount/sig-check-container',
            '',
            '',
            'https',
            '2022-11-02',
            'c',
            '',
            '', // signedEncryptionScope (2020-12-06+)
            '',
            '',
            '',
            '',
            '',
        ]);
        $expectedSigV2 = base64_encode(hash_hmac('sha256', $expectedStringV2, base64_decode($this->validKey), true));
        $this->assertSame($expectedSigV2, $q2['sig']);

        // 2. Legacy 2020-10-02 (15 lines, omitting signedEncryptionScope)
        Config::set('services.azure_storage.api_version', '2020-10-02');
        $sasV1 = $this->service->buildContainerSas('sig-check-container', 'rl', $startsAt, $expiresAt, 'https');
        parse_str($sasV1['sas_token'], $q1);

        $expectedStringV1 = implode("\n", [
            'rl',
            $startsAt->format('Y-m-d\TH:i:s\Z'),
            $expiresAt->format('Y-m-d\TH:i:s\Z'),
            '/blob/mytestaccount/sig-check-container',
            '',
            '',
            'https',
            '2020-10-02',
            'c',
            '',
            '',
            '',
            '',
            '',
            '',
        ]);
        $expectedSigV1 = base64_encode(hash_hmac('sha256', $expectedStringV1, base64_decode($this->validKey), true));
        $this->assertSame($expectedSigV1, $q1['sig']);
    }

    public function test_verify_credential_fails_when_azure_returns_authentication_failed_403(): void
    {
        $container = AzureStorageContainer::create([
            'name' => 'write-only-container',
            'access_level' => AzureContainerAccessLevel::Private,
            'account_name' => 'mytestaccount',
            'is_simulated' => false,
        ]);

        $credential = $this->service->issueCredential($container, [
            'name' => 'Write Only Token',
            'permission_preset' => AzurePermissionPreset::WriteOnly,
            'expires_at' => now()->addHours(4),
        ]);

        $authFailedXml = '<?xml version="1.0" encoding="utf-8"?><Error><Code>AuthenticationFailed</Code><Message>Server failed to authenticate the request.</Message><AuthenticationErrorDetail>Signature did not match.</AuthenticationErrorDetail></Error>';

        Http::fake([
            'https://mytestaccount.blob.core.windows.net/write-only-container*' => Http::response($authFailedXml, 403),
        ]);

        $result = $this->service->verifyCredential($credential);

        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('AuthenticationFailed', $result['message']);
        $this->assertStringContainsString('Signature did not match.', $result['message']);
    }
}
