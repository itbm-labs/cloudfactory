<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Models\AgentJob;
use App\Models\AuditEntry;
use App\Models\Customer;
use App\Models\Server;
use App\Models\StorageBucket;
use App\Models\StorageInstance;
use App\Services\JobOutcome;
use App\Services\Storage\StorageObjects;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The bucket browser of the panel (docs/storage.md#the-bucket-browser): the objects of a bucket,
 * the presigned links, and the CORS origins of a bucket.
 */
class StorageObjectsTest extends TestCase
{
    private const GB = 1024 ** 3;

    private const LIST = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">
          <Name>acme-photos</Name><Prefix>photos/</Prefix><KeyCount>3</KeyCount><MaxKeys>1000</MaxKeys><Delimiter>/</Delimiter><IsTruncated>true</IsTruncated>
          <Contents><Key>photos/</Key><LastModified>2026-11-01T10:00:00.000Z</LastModified><ETag>"d41d8cd98f00b204e9800998ecf8427e"</ETag><Size>0</Size></Contents>
          <Contents><Key>photos/a b.jpg</Key><LastModified>2026-11-02T10:00:00.000Z</LastModified><ETag>"0cc175b9c0f1b6a831c399e269772661"</ETag><Size>1234</Size></Contents>
          <CommonPrefixes><Prefix>photos/2026/</Prefix></CommonPrefixes>
          <NextContinuationToken>token/2=</NextContinuationToken>
        </ListBucketResult>
        XML;

    /** A customer with a running storage instance and a ready bucket. */
    private function bucket(?Customer $customer = null, string $name = 'acme-photos', array $attributes = []): StorageBucket
    {
        $server = Server::where('name', 's3-1')->first()
            ?? $this->server(['name' => 's3-1', 'roles' => ['storage'], 'storage_hostname' => 's3.host.example', 'storage_status' => 'running', 'agent_features' => ['storage']]);
        $customer ??= $this->customer($this->plan(['features' => ['storage_buckets' => 3, 'storage_bytes' => 10 * self::GB]]));
        $instance = StorageInstance::firstOrCreate(['customer_id' => $customer->id, 'server_id' => $server->id], [
            'port' => 18000 + StorageInstance::count(), 'limits' => ['vcpus' => 1, 'memoryBytes' => 512 * 1024 ** 2, 'diskBytes' => 10 * self::GB], 'status' => 'running',
        ]);

        return StorageBucket::create($attributes + ['customer_id' => $customer->id, 'storage_instance_id' => $instance->id, 'name' => $name, 'status' => 'ready', 'cors_origins' => []]);
    }

    private function finish(string $jobId, JobState $state = JobState::Succeeded, ?int $step = null): void
    {
        app(JobOutcome::class)->finish(AgentJob::findOrFail($jobId), $state, $state === JobState::Failed ? 'failed' : null, [], $step);
    }

    public function test_the_panel_lists_the_objects_with_its_own_signed_request(): void
    {
        $bucket = $this->bucket();
        $instance = $bucket->storageInstance;
        $this->actingWith($this->user(Role::Owner, $bucket->customer), ['storage:read']);
        Http::fake(['https://s3.host.example/*' => Http::response(self::LIST, 200, ['Content-Type' => 'application/xml'])]);

        $this->getJson("/api/v1/storage-buckets/{$bucket->id}/objects?prefix=photos%2F&token=abc")->assertOk()->assertExactJson([
            // The empty object that marks the folder is not in the list.
            'data' => [['key' => 'photos/a b.jpg', 'size' => 1234, 'lastModified' => '2026-11-02T10:00:00.000Z', 'etag' => '0cc175b9c0f1b6a831c399e269772661']],
            'prefixes' => ['photos/2026/'],
            'nextToken' => 'token/2=',
        ]);
        Http::assertSent(function (HttpRequest $r) use ($instance) {
            return $r->method() === 'GET'
                && $r->url() === 'https://s3.host.example/acme-photos?continuation-token=abc&delimiter=%2F&list-type=2&max-keys=1000&prefix=photos%2F'
                && $r->header('Host') === ['s3.host.example']
                && str_starts_with($r->header('Authorization')[0], "AWS4-HMAC-SHA256 Credential={$instance->panel_access_key}/")
                && str_contains($r->header('Authorization')[0], 'SignedHeaders=host;x-amz-content-sha256;x-amz-date,');
        });

        // The panel key is not in an answer of the API.
        $this->assertStringNotContainsString($instance->panel_access_key, $this->getJson('/api/v1/storage-instances')->getContent());
        $this->assertStringNotContainsString($instance->panel_access_key, $this->getJson('/api/v1/storage-keys')->getContent());
    }

    public function test_an_error_of_seaweedfs_gives_502_with_the_s3_error_code(): void
    {
        $bucket = $this->bucket();
        $this->actingWith($this->user(Role::Owner, $bucket->customer));
        Http::fake(['https://s3.host.example/*' => Http::response('<?xml version="1.0"?><Error><Code>InvalidAccessKeyId</Code><Message>The access key does not exist.</Message></Error>', 403)]);
        $this->getJson("/api/v1/storage-buckets/{$bucket->id}/objects")->assertStatus(502)
            ->assertJsonPath('message', 'SeaweedFS refused the request: InvalidAccessKeyId. The access key does not exist.');
        $this->deleteJson("/api/v1/storage-buckets/{$bucket->id}/objects", ['key' => 'a.txt'])->assertStatus(502);

        Http::fake(['https://s3.host.example/*' => Http::failedConnection()]);
        $this->getJson("/api/v1/storage-buckets/{$bucket->id}/objects")->assertStatus(502)
            ->assertJsonPath('message', fn (string $m) => str_starts_with($m, 'The panel could not connect to the S3 endpoint s3.host.example'));
    }

    public function test_a_removal_sends_a_signed_delete_and_writes_the_audit_log(): void
    {
        $bucket = $this->bucket();
        $this->actingWith($this->user(Role::Owner, $bucket->customer));
        Http::fake(['https://s3.host.example/*' => Http::response('', 204)]);

        $this->deleteJson("/api/v1/storage-buckets/{$bucket->id}/objects", ['key' => 'photos/a b+c.jpg'])->assertNoContent();
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'DELETE' && $r->url() === 'https://s3.host.example/acme-photos/photos/a%20b%2Bc.jpg'
            && str_starts_with($r->header('Authorization')[0], 'AWS4-HMAC-SHA256 '));
        $this->assertSame('Acme Ltd acme-photos/photos/a b+c.jpg', AuditEntry::where('action', 'Removed storage object')->sole()->target);
    }

    // An S3 key can start or end with a space. The panel does not trim the keys and the
    // prefixes, so that it removes, signs and lists the object that the user selected.
    public function test_the_keys_and_the_prefixes_keep_their_spaces(): void
    {
        $bucket = $this->bucket();
        $this->actingWith($this->user(Role::Owner, $bucket->customer));
        Http::fake(['https://s3.host.example/*' => Http::sequence()->push('', 204)->push(self::LIST, 200, ['Content-Type' => 'application/xml'])]);

        $this->deleteJson("/api/v1/storage-buckets/{$bucket->id}/objects", ['key' => 'report.pdf '])->assertNoContent();
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'DELETE' && $r->url() === 'https://s3.host.example/acme-photos/report.pdf%20');
        $this->assertSame('Acme Ltd acme-photos/report.pdf ', AuditEntry::where('action', 'Removed storage object')->sole()->target);

        $link = $this->postJson("/api/v1/storage-buckets/{$bucket->id}/links", ['key' => ' notes.txt', 'method' => 'put'])->assertCreated()->json('url');
        $this->assertStringStartsWith('https://s3.host.example/acme-photos/%20notes.txt?', $link);

        $this->getJson("/api/v1/storage-buckets/{$bucket->id}/objects?prefix=%20docs%2F")->assertOk();
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'GET' && str_ends_with($r->url(), '&prefix=%20docs%2F'));
    }

    public function test_the_keys_of_objects_are_checked(): void
    {
        $bucket = $this->bucket();
        $this->actingWith($this->user(Role::Owner, $bucket->customer));
        Http::fake();
        foreach (['', '/a.txt', 'a//b.txt', 'a/./b.txt', 'a/../b.txt', '..', "a\x01b", "a\u{85}b", "\xff", str_repeat('a', 1025)] as $bad) {
            $this->deleteJson("/api/v1/storage-buckets/{$bucket->id}/objects", ['key' => $bad])->assertJsonValidationErrors('key');
            $this->postJson("/api/v1/storage-buckets/{$bucket->id}/links", ['key' => $bad, 'method' => 'get'])->assertJsonValidationErrors('key');
        }
        $this->getJson("/api/v1/storage-buckets/{$bucket->id}/objects?prefix=%2Fa")->assertJsonValidationErrors('prefix');
        Http::assertNothingSent();
        $this->assertTrue(StorageObjects::validKey(str_repeat('é', 512)));
        $this->assertTrue(StorageObjects::validKey('photos/2026/'));
        $this->assertTrue(StorageObjects::validKey('', true));
    }

    public function test_a_link_is_a_presigned_url_of_the_s3_endpoint(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 1)->setTime(9, 30));
        $bucket = $this->bucket();
        $instance = $bucket->storageInstance;
        $this->actingWith($this->user(Role::Owner, $bucket->customer));
        Http::fake();

        $link = $this->postJson("/api/v1/storage-buckets/{$bucket->id}/links", ['key' => 'photos/a b.jpg', 'method' => 'get'])->assertCreated()
            ->assertJsonPath('method', 'get')->assertJsonPath('expiresAt', '2026-12-01T09:45:00+00:00')->json('url');
        $this->assertStringStartsWith('https://s3.host.example/acme-photos/photos/a%20b.jpg?X-Amz-Algorithm=AWS4-HMAC-SHA256'
            ."&X-Amz-Credential={$instance->panel_access_key}%2F20261201%2Fus-east-1%2Fs3%2Faws4_request&X-Amz-Date=20261201T093000Z&X-Amz-Expires=900&X-Amz-SignedHeaders=host&X-Amz-Signature=", $link);
        $put = $this->postJson("/api/v1/storage-buckets/{$bucket->id}/links", ['key' => 'new.txt', 'method' => 'put', 'expiresIn' => 604800])->assertCreated()
            ->assertJsonPath('method', 'put')->assertJsonPath('expiresAt', '2026-12-08T09:30:00+00:00')->json('url');
        $this->assertStringContainsString('&X-Amz-Expires=604800&', $put);
        // The signing is offline: the panel sends no request.
        Http::assertNothingSent();
        $this->assertSame('Acme Ltd acme-photos/new.txt: upload, 604800 seconds', AuditEntry::where('action', 'Made storage link')->latest('id')->first()->target);

        foreach ([['expiresIn' => 59], ['expiresIn' => 604801], ['method' => 'post']] as $bad) {
            $this->postJson("/api/v1/storage-buckets/{$bucket->id}/links", $bad + ['key' => 'a.txt', 'method' => 'get'])->assertJsonValidationErrors(array_key_first($bad));
        }
    }

    public function test_the_objects_need_a_ready_bucket_a_storage_instance_that_operates_and_a_host_name(): void
    {
        $bucket = $this->bucket();
        $this->actingWith($this->user(Role::Owner, $bucket->customer));
        Http::fake();
        foreach (['creating' => 'Wait until it is ready', 'failed' => 'Make it again first', 'removing' => 'removes this bucket'] as $status => $message) {
            $bucket->update(['status' => $status]);
            $this->getJson("/api/v1/storage-buckets/{$bucket->id}/objects")->assertJsonValidationErrors(['storageBucket' => $message]);
        }
        $bucket->update(['status' => 'ready']);
        $bucket->storageInstance->update(['status' => 'failed']);
        $this->postJson("/api/v1/storage-buckets/{$bucket->id}/links", ['key' => 'a.txt', 'method' => 'get'])->assertJsonValidationErrors(['storageBucket' => 'could not make the storage instance']);
        $bucket->storageInstance->update(['status' => 'running']);
        $bucket->storageInstance->server->update(['storage_hostname' => null]);
        $this->deleteJson("/api/v1/storage-buckets/{$bucket->id}/objects", ['key' => 'a.txt'])->assertJsonValidationErrors(['storageBucket' => 'has no host name']);
        Http::assertNothingSent();
    }

    public function test_the_objects_have_the_access_rules_of_the_bucket(): void
    {
        $bucket = $this->bucket();
        Http::fake(['https://s3.host.example/*' => Http::response(self::LIST)]);
        $other = $this->customer($this->plan(), ['name' => 'Other', 'email' => 'o@example.com']);
        $this->actingWith($this->user(Role::Owner, $other));
        $this->getJson("/api/v1/storage-buckets/{$bucket->id}/objects")->assertNotFound();
        $this->postJson("/api/v1/storage-buckets/{$bucket->id}/links", ['key' => 'a.txt', 'method' => 'get'])->assertNotFound();
        $this->deleteJson("/api/v1/storage-buckets/{$bucket->id}/objects", ['key' => 'a.txt'])->assertNotFound();

        // The read scope lists the objects. A link and a removal need the write scope.
        $this->actingWith($this->user(Role::Owner, $bucket->customer), ['storage:read']);
        $this->getJson("/api/v1/storage-buckets/{$bucket->id}/objects")->assertOk();
        $this->postJson("/api/v1/storage-buckets/{$bucket->id}/links", ['key' => 'a.txt', 'method' => 'get'])->assertForbidden();
        $this->deleteJson("/api/v1/storage-buckets/{$bucket->id}/objects", ['key' => 'a.txt'])->assertForbidden();
        $this->actingWith($this->user());
        $this->getJson("/api/v1/storage-buckets/{$bucket->id}/objects")->assertOk();
    }

    public function test_a_bucket_gets_cors_origins_and_the_origin_of_the_panel(): void
    {
        $bucket = $this->bucket();
        $customer = $bucket->customer;
        $this->actingWith($this->user(Role::Owner, $customer));
        foreach ([['HTTPS://shop.example.com'], ['https://shop.example.com/path'], ['https://shop.example.com', 'https://shop.example.com'], array_fill(0, 21, '*')] as $bad) {
            $this->patchJson("/api/v1/storage-buckets/{$bucket->id}", ['corsOrigins' => $bad])->assertUnprocessable();
        }
        $many = array_map(fn (int $i) => "https://site{$i}.example.com", range(1, 20));
        $this->patchJson("/api/v1/storage-buckets/{$bucket->id}", ['corsOrigins' => $many])->assertJsonValidationErrors(['corsOrigins' => 'A bucket can have 19 CORS origins.']);
        $this->patchJson("/api/v1/storage-buckets/{$bucket->id}", [])->assertJsonValidationErrors('corsOrigins');

        $response = $this->patchJson("/api/v1/storage-buckets/{$bucket->id}", ['corsOrigins' => ['https://shop.example.com', 'https://*.example.net']])->assertOk()
            ->assertJsonPath('storageBucket.corsOrigins', ['https://shop.example.com', 'https://*.example.net'])
            ->assertJsonPath('storageBucket.websiteId', null)
            ->assertJsonPath('storageBucket.status', 'ready');
        $job = AgentJob::findOrFail($response->json('job.id'));
        $this->assertSame(AgentAction::SetStorageBucket, $job->action);
        $this->assertSame('Change bucket acme-photos', $job->title);
        $this->assertSame("storage-instance:{$bucket->storage_instance_id}", $job->ref);
        // The origin of the panel goes first. The job has the old origins for a failure.
        $this->assertSame(['https://panel.cloudfactory.io', 'https://shop.example.com', 'https://*.example.net'], $job->payload['corsOrigins']);
        $this->assertSame([], $job->payload['previousCorsOrigins']);
        $this->assertSame('Acme Ltd acme-photos: CORS origins', AuditEntry::where('action', 'Changed bucket')->sole()->target);

        // One change at a time. The same origins give no job.
        $this->patchJson("/api/v1/storage-buckets/{$bucket->id}", ['corsOrigins' => []])->assertJsonValidationErrors(['corsOrigins' => 'in progress']);
        $this->patchJson("/api/v1/storage-buckets/{$bucket->id}", ['corsOrigins' => ['https://shop.example.com', 'https://*.example.net']])->assertOk()->assertJsonPath('job', null);

        // A change that fails gives the bucket its old origins again. The bucket stays ready.
        $this->finish($job->id, JobState::Failed);
        $this->assertSame([], $bucket->fresh()->cors_origins);
        $this->assertSame('ready', $bucket->fresh()->status);
        $change = $this->patchJson("/api/v1/storage-buckets/{$bucket->id}", ['corsOrigins' => ['*']])->assertOk();
        $this->finish($change->json('job.id'));
        $this->getJson("/api/v1/storage-buckets/{$bucket->id}")->assertJsonPath('corsOrigins', ['*'])->assertJsonPath('status', 'ready');
        // A failure in "Configure bucket" (step 2) gives the old origins again. A failure in
        // "Configure edge proxy" (step 3) keeps the new origins: SeaweedFS has them.
        $change = $this->patchJson("/api/v1/storage-buckets/{$bucket->id}", ['corsOrigins' => ['https://a.example.com']])->assertOk();
        $this->finish($change->json('job.id'), JobState::Failed, 2);
        $this->assertSame(['*'], $bucket->fresh()->cors_origins);
        $change = $this->patchJson("/api/v1/storage-buckets/{$bucket->id}", ['corsOrigins' => ['https://a.example.com']])->assertOk();
        $this->finish($change->json('job.id'), JobState::Failed, 3);
        $this->assertSame(['https://a.example.com'], $bucket->fresh()->cors_origins);
        $this->assertSame('ready', $bucket->fresh()->status);

        // Only a ready bucket in a storage instance that operates.
        $bucket->update(['status' => 'failed']);
        $this->patchJson("/api/v1/storage-buckets/{$bucket->id}", ['corsOrigins' => []])->assertJsonValidationErrors(['corsOrigins' => 'status "ready"']);
        $bucket->update(['status' => 'ready']);
        $bucket->storageInstance->update(['status' => 'removing']);
        $this->patchJson("/api/v1/storage-buckets/{$bucket->id}", ['corsOrigins' => []])->assertJsonValidationErrors(['corsOrigins' => 'removes this storage instance']);
        $bucket->storageInstance->update(['status' => 'running']);
        $this->actingWith($this->user(Role::Owner, $customer), ['storage:read']);
        $this->patchJson("/api/v1/storage-buckets/{$bucket->id}", ['corsOrigins' => []])->assertForbidden();

        // A new bucket gets its origins with its first job. A retry and a new storage instance
        // send them again.
        $this->actingWith($this->user(Role::Owner, $customer));
        $new = $this->postJson('/api/v1/storage-buckets', ['name' => 'acme-assets', 'corsOrigins' => ['https://shop.example.com']])->assertAccepted()
            ->assertJsonPath('storageBucket.corsOrigins', ['https://shop.example.com']);
        $this->assertSame(['https://panel.cloudfactory.io', 'https://shop.example.com'], AgentJob::findOrFail($new->json('job.id'))->payload['corsOrigins']);
        $this->finish($new->json('job.id'), JobState::Failed);
        $this->assertSame('failed', StorageBucket::findOrFail($new->json('storageBucket.id'))->status);
        $retry = $this->postJson("/api/v1/storage-buckets/{$new->json('storageBucket.id')}/retry")->assertAccepted();
        $this->assertSame(['https://panel.cloudfactory.io', 'https://shop.example.com'], AgentJob::findOrFail($retry->json('job.id'))->payload['corsOrigins']);
        $this->postJson('/api/v1/storage-buckets', ['name' => 'acme-more', 'corsOrigins' => $many])->assertJsonValidationErrors(['corsOrigins' => 'A bucket can have 19 CORS origins.']);
    }

    public function test_the_customers_of_a_reseller_with_a_panel_domain_get_its_origin_too(): void
    {
        $reseller = $this->customer($this->plan(['features' => ['storage_buckets' => 5, 'storage_bytes' => 10 * self::GB]]), [
            'name' => 'Reseller', 'email' => 'r@example.com', 'role' => 'reseller', 'branding' => ['panelDomain' => 'panel.reseller.example'],
        ]);
        $client = $this->customer($this->plan(['features' => ['storage_buckets' => 5, 'storage_bytes' => 10 * self::GB]]), ['name' => 'Client', 'email' => 'c@example.com', 'reseller_id' => $reseller->id]);
        $bucket = $this->bucket($client, 'client-files');
        $this->actingWith($this->user(Role::Owner, $client));

        $response = $this->patchJson("/api/v1/storage-buckets/{$bucket->id}", ['corsOrigins' => ['https://client.example.com']])->assertOk();
        $this->assertSame(['https://panel.cloudfactory.io', 'https://panel.reseller.example', 'https://client.example.com'], AgentJob::findOrFail($response->json('job.id'))->payload['corsOrigins']);
    }
}
