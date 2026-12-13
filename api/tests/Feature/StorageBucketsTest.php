<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Models\AgentJob;
use App\Models\Customer;
use App\Models\Plan;
use App\Models\Server;
use App\Models\StorageBucket;
use App\Models\StorageInstance;
use App\Models\StorageKey;
use App\Services\JobOutcome;
use App\Services\Storage\StorageKeys;
use Tests\TestCase;

/**
 * The S3 buckets and keys of the customers (docs/storage.md#buckets): the plan limits, the
 * storage instance of the first bucket, the grants of the keys, and the keys version that
 * keeps the newest keys on the server.
 */
class StorageBucketsTest extends TestCase
{
    private const GB = 1024 ** 3;

    private function storageServer(string $name = 's3-1', string $hostname = 's3.host.example'): Server
    {
        return $this->server(['name' => $name, 'roles' => ['storage'], 'storage_hostname' => $hostname, 'storage_status' => 'running', 'agent_features' => ['storage']]);
    }

    private function storagePlan(int $buckets = 3, int $bytes = 10 * self::GB, array $attributes = []): Plan
    {
        return $this->plan($attributes + ['features' => ['storage_buckets' => $buckets, 'storage_bytes' => $bytes]]);
    }

    /** Finishes a job. A job that failed failed in the step $step. */
    /** @param  array<string, mixed>  $result */
    private function finish(string $jobId, JobState $state = JobState::Succeeded, int $step = 0, array $result = []): AgentJob
    {
        $job = AgentJob::findOrFail($jobId);
        $job->update(['step' => $step]);
        app(JobOutcome::class)->finish($job, $state, $state === JobState::Failed ? 'failed' : null, $result);

        return $job->fresh();
    }

    /** A customer with a running storage instance and a ready bucket. */
    private function withBucket(?Customer $customer = null, string $name = 'acme-photos'): StorageBucket
    {
        $server = Server::where('name', 's3-1')->first() ?? $this->storageServer();
        $customer ??= $this->customer($this->storagePlan());
        $instance = StorageInstance::firstOrCreate(['customer_id' => $customer->id, 'server_id' => $server->id], [
            'port' => 18000 + StorageInstance::count(), 'limits' => ['vcpus' => 1, 'memoryBytes' => 512 * 1024 ** 2, 'diskBytes' => 10 * self::GB], 'status' => 'running',
        ]);

        return StorageBucket::create(['customer_id' => $customer->id, 'storage_instance_id' => $instance->id, 'name' => $name, 'status' => 'ready']);
    }

    public function test_the_first_bucket_makes_the_storage_instance_of_the_customer(): void
    {
        $customer = $this->customer($this->storagePlan(2, 20 * self::GB));
        $this->actingWith($this->user(Role::Owner, $customer));
        $this->postJson('/api/v1/storage-buckets', ['name' => 'acme-photos'])->assertJsonValidationErrors(['name' => 'No storage server can get a storage instance']);
        $server = $this->storageServer();
        foreach (['Acme', 'ab', 'acme.photos', 'acme_photos', '-acme', 'xn--acme'] as $bad) {
            $this->postJson('/api/v1/storage-buckets', ['name' => $bad])->assertJsonValidationErrors('name');
        }

        $response = $this->postJson('/api/v1/storage-buckets', ['name' => 'acme-photos'])->assertAccepted()
            ->assertJsonPath('storageBucket.name', 'acme-photos')
            ->assertJsonPath('storageBucket.status', 'creating')
            ->assertJsonPath('storageBucket.url', 'https://s3.host.example/acme-photos')
            ->assertJsonPath('storageInstance.serverId', $server->id)
            // The storage instance gets the S3 storage of the plan.
            ->assertJsonPath('storageInstance.limits.diskBytes', 20 * self::GB);
        $instanceJob = AgentJob::findOrFail($response->json('instanceJob.id'));
        $job = AgentJob::findOrFail($response->json('job.id'));
        $instance = StorageInstance::sole();
        // The job that makes the bucket and a removal could run in the wrong order.
        $this->deleteJson("/api/v1/storage-buckets/{$response->json('storageBucket.id')}")->assertJsonValidationErrors(['storageBucket' => 'Wait until the bucket is ready']);
        $this->assertSame(AgentAction::SetStorageInstance, $instanceJob->action);
        $this->assertTrue($instanceJob->payload['create']);
        $this->assertSame(AgentAction::SetStorageBucket, $job->action);
        $this->assertSame(['Start SeaweedFS', 'Create bucket', 'Configure bucket', 'Configure edge proxy'], $job->steps);
        $this->assertSame("storage-instance:{$instance->id}", $job->ref);
        $this->assertSame($customer->id, $job->customer_id);
        // The job has the storage instance: it makes the storage instance when it runs first.
        // The bucket browser of the panel can upload from the origin of the panel (CORS).
        $this->assertEquals(['storageInstance' => $instance->forAgent(), 'bucket' => 'acme-photos', 'storageBucket' => $response->json('storageBucket.id'), 'corsOrigins' => ['https://panel.cloudfactory.io']], $job->payload);
        // A new storage instance has no keys. A third job writes its keys: the panel key.
        $keysJob = AgentJob::where('action', AgentAction::SetStorageKeys->value)->sole();
        $this->assertSame("Write the keys of the storage instance of {$customer->name}", $keysJob->title);
        $this->assertSame("storage-instance:{$instance->id}", $keysJob->ref);
        $this->assertSame([], StorageKeys::forAgent($keysJob)['storageKeys']['keys']);
        $this->assertMatchesRegularExpression('/^CP[A-Z0-9]{18}$/', StorageKeys::forAgent($keysJob)['storageKeys']['panel']['accessKey']);
        $this->assertTrue($instanceJob->id < $job->id && $job->id < $keysJob->id);

        // The job of the storage instance fails, and the job of the bucket then starts the
        // storage instance. The panel sends the job of the storage instance again.
        $this->finish($instanceJob->id, JobState::Failed);
        $this->assertSame('failed', $instance->fresh()->status);
        $this->finish($job->id);
        $this->assertSame('starting', $instance->fresh()->status);
        $again = AgentJob::where('action', AgentAction::SetStorageInstance)->whereKeyNot($instanceJob->id)->sole();
        $this->assertEquals(['storageInstance' => $instance->forAgent(), 'create' => true], $again->payload);
        $this->finish($again->id);
        $this->assertSame('running', $instance->fresh()->status);
        $this->getJson('/api/v1/storage-buckets')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'ready');

        // The second bucket goes in the same storage instance.
        $second = $this->postJson('/api/v1/storage-buckets', ['name' => 'acme-backups'])->assertAccepted()
            ->assertJsonPath('storageBucket.storageInstanceId', $instance->id)->assertJsonPath('storageInstance', null)->assertJsonPath('instanceJob', null);
        $this->assertSame(1, StorageInstance::count());
        // A failed bucket has the status "failed", and the user makes it again.
        $this->postJson("/api/v1/storage-buckets/{$second->json('storageBucket.id')}/retry")->assertJsonValidationErrors('storageBucket');
        $this->finish($second->json('job.id'), JobState::Failed);
        $this->assertSame('failed', StorageBucket::findOrFail($second->json('storageBucket.id'))->status);
        $retry = $this->postJson("/api/v1/storage-buckets/{$second->json('storageBucket.id')}/retry")->assertAccepted()->assertJsonPath('storageBucket.status', 'creating');
        $this->finish($retry->json('job.id'));

        // The plan allows 2 buckets.
        $this->postJson('/api/v1/storage-buckets', ['name' => 'acme-third'])->assertJsonValidationErrors(['name' => 'The Business plan allows 2 buckets.']);
    }

    public function test_a_new_bucket_goes_in_a_storage_instance_that_operates(): void
    {
        $customer = $this->customer($this->storagePlan());
        $failed = StorageInstance::create(['customer_id' => $customer->id, 'server_id' => $this->storageServer()->id, 'port' => 18000, 'limits' => ['vcpus' => 1, 'memoryBytes' => 512 * 1024 ** 2, 'diskBytes' => 2 * self::GB], 'status' => 'failed']);
        $running = StorageInstance::create(['customer_id' => $customer->id, 'server_id' => $this->storageServer('s3-2', 's3-2.host.example')->id, 'port' => 18000, 'limits' => ['vcpus' => 1, 'memoryBytes' => 512 * 1024 ** 2, 'diskBytes' => 2 * self::GB], 'status' => 'running']);
        $this->actingWith($this->user(Role::Owner, $customer));
        $this->postJson('/api/v1/storage-buckets', ['name' => 'acme-photos'])->assertAccepted()->assertJsonPath('storageBucket.storageInstanceId', $running->id);
        $this->postJson('/api/v1/storage-keys', ['name' => 'Uploads'])->assertAccepted()->assertJsonPath('storageKey.storageInstanceId', $running->id);
        $this->postJson('/api/v1/storage-buckets', ['name' => 'acme-files', 'storageInstanceId' => $failed->id])->assertJsonValidationErrors(['name' => 'could not make the storage instance']);
    }

    public function test_a_bucket_name_is_unique_on_all_storage_servers(): void
    {
        $this->storageServer();
        $this->withBucket();
        $other = $this->customer($this->storagePlan(), ['name' => 'Other', 'email' => 'o@example.com']);
        $this->actingWith($this->user(Role::Owner, $other));
        $this->postJson('/api/v1/storage-buckets', ['name' => 'acme-photos'])->assertJsonValidationErrors(['name' => 'A bucket with this name exists.']);
    }

    public function test_the_plan_limits_the_buckets_and_the_s3_storage(): void
    {
        $this->storageServer();
        // A plan with no buckets has no S3 storage. This is the default.
        $off = $this->customer($this->plan());
        $this->actingWith($this->user(Role::Owner, $off));
        $this->postJson('/api/v1/storage-buckets', ['name' => 'acme-photos'])->assertJsonValidationErrors(['name' => 'The Business plan does not include S3 storage.']);
        $this->getJson('/api/v1/plan-features')->assertOk()
            ->assertJsonFragment(['key' => 'storage_buckets', 'kind' => 'limit', 'unit' => 'count', 'default' => 0])
            ->assertJsonFragment(['key' => 'storage_bytes', 'kind' => 'limit', 'unit' => 'bytes', 'default' => 10 * self::GB]);
        // A plan with buckets and less than 1 GB of S3 storage cannot make a storage instance.
        $small = $this->customer($this->storagePlan(3, 512 * 1024 ** 2), ['name' => 'Small', 'email' => 's@example.com']);
        $this->actingWith($this->user(Role::Owner, $small));
        $this->postJson('/api/v1/storage-buckets', ['name' => 'small-photos'])->assertJsonValidationErrors(['name' => 'no free S3 storage']);

        // The plan of a reseller limits the total of the reseller and all customers below it.
        $reseller = $this->customer($this->storagePlan(1), ['name' => 'Reseller', 'email' => 'r@example.com', 'role' => 'reseller']);
        $client = $this->customer($this->storagePlan(5), ['name' => 'Client', 'email' => 'c@example.com', 'reseller_id' => $reseller->id]);
        $this->withBucket($reseller, 'reseller-files');
        $this->actingWith($this->user(Role::Owner, $client));
        $this->postJson('/api/v1/storage-buckets', ['name' => 'client-files'])->assertJsonValidationErrors(['name' => 'The plan of Reseller allows 1 bucket in total.']);
        // A customer of a sub-reseller does not learn the name of the reseller above its provider.
        $middle = $this->customer($this->storagePlan(5), ['name' => 'Middle', 'email' => 'm@example.com', 'role' => 'reseller', 'reseller_id' => $reseller->id]);
        $deep = $this->customer($this->storagePlan(5), ['name' => 'Deep', 'email' => 'd@example.com', 'reseller_id' => $middle->id]);
        $this->actingWith($this->user(Role::Owner, $deep));
        $this->postJson('/api/v1/storage-buckets', ['name' => 'deep-files'])->assertJsonValidationErrors(['name' => 'Middle has no space for more buckets.']);

        // A customer cannot move to a plan with fewer buckets or less S3 storage than it has.
        $this->actingWith($this->user());
        $two = $this->withBucket(null, 'acme-two')->customer;
        $this->withBucket($two, 'acme-three');
        $this->patchJson("/api/v1/customers/{$two->id}", ['planId' => $this->storagePlan(1)->id])->assertJsonValidationErrors(['planId' => 'allows 1 bucket. Acme Ltd has 2.']);
        $this->patchJson("/api/v1/customers/{$two->id}", ['planId' => $this->storagePlan(5, 5 * self::GB)->id])->assertJsonValidationErrors(['planId' => 'more disk space than the S3 storage']);
        $this->patchJson("/api/v1/customers/{$two->id}", ['planId' => $this->storagePlan(5, 50 * self::GB)->id])->assertOk();
    }

    public function test_buckets_need_a_customer_that_the_user_controls(): void
    {
        $bucket = $this->withBucket();
        $other = $this->customer($this->storagePlan(), ['name' => 'Other', 'email' => 'o@example.com']);
        $this->actingWith($this->user(Role::Owner, $other));
        $this->getJson('/api/v1/storage-buckets')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/storage-buckets/{$bucket->id}")->assertNotFound();
        $this->deleteJson("/api/v1/storage-buckets/{$bucket->id}")->assertNotFound();
        $this->postJson('/api/v1/storage-buckets', ['name' => 'other-files', 'customerId' => $bucket->customer_id])->assertJsonValidationErrors('customerId');
        $this->postJson('/api/v1/storage-buckets', ['name' => 'other-files', 'storageInstanceId' => $bucket->storage_instance_id])->assertJsonValidationErrors('storageInstanceId');

        // A user with only the read scope of the storage reads the buckets, and changes nothing.
        $this->actingWith($this->user(Role::Owner, $bucket->customer), ['storage:read']);
        $this->getJson('/api/v1/storage-buckets')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson('/api/v1/storage-buckets', ['name' => 'acme-more'])->assertForbidden();
        $this->deleteJson("/api/v1/storage-buckets/{$bucket->id}")->assertForbidden();

        // An administrator makes a bucket for a customer. A suspended customer gets none.
        $this->actingWith($this->user());
        $this->postJson('/api/v1/storage-buckets', ['name' => 'acme-more', 'customerId' => $bucket->customer_id])->assertAccepted()->assertJsonPath('storageBucket.customerId', $bucket->customer_id);
        $bucket->customer->update(['suspended' => true]);
        $this->postJson('/api/v1/storage-buckets', ['name' => 'acme-again', 'customerId' => $bucket->customer_id])->assertStatus(409);
        // No bucket in a storage instance that the agent removes.
        $bucket->customer->update(['suspended' => false]);
        $bucket->storageInstance->update(['status' => 'removing']);
        $this->postJson('/api/v1/storage-buckets', ['name' => 'acme-again', 'customerId' => $bucket->customer_id])->assertJsonValidationErrors(['name' => 'removes this storage instance']);
    }

    public function test_a_key_gets_a_secret_one_time_and_uses_only_its_buckets(): void
    {
        $bucket = $this->withBucket();
        $other = $this->withBucket($bucket->customer, 'acme-backups');
        $this->actingWith($this->user(Role::Owner, $bucket->customer));

        $this->postJson('/api/v1/storage-keys', ['name' => 'Uploads', 'grants' => [['bucketId' => $bucket->id, 'access' => 'admin']]])->assertJsonValidationErrors('grants.0.access');
        $this->postJson('/api/v1/storage-keys', ['name' => 'Uploads', 'grants' => [['bucketId' => $bucket->id, 'access' => 'read'], ['bucketId' => $bucket->id, 'access' => 'write']]])
            ->assertJsonValidationErrors(['grants.1.bucketId' => 'one time only']);
        $response = $this->postJson('/api/v1/storage-keys', ['name' => 'Uploads', 'grants' => [['bucketId' => $bucket->id, 'access' => 'write']]])->assertAccepted()
            ->assertJsonPath('storageKey.name', 'Uploads')
            ->assertJsonPath('storageKey.status', 'pending')
            ->assertJsonPath('storageKey.endpoint', 'https://s3.host.example')
            ->assertJsonPath('storageKey.region', 'us-east-1')
            ->assertJsonPath('storageKey.grants', [['bucketId' => $bucket->id, 'bucketName' => 'acme-photos', 'access' => 'write']]);
        $secret = $response->json('secretKey');
        $accessKey = $response->json('storageKey.accessKey');
        $this->assertMatchesRegularExpression('/^CF[A-Z0-9]{18}$/', $accessKey);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}$/', $secret);
        $this->postJson('/api/v1/storage-keys', ['name' => 'Uploads'])->assertJsonValidationErrors(['name' => 'A key with this name exists']);

        // The secret key is not in the list, in the database or in the job.
        $id = $response->json('storageKey.id');
        $this->assertStringNotContainsString($secret, $this->getJson('/api/v1/storage-keys')->assertOk()->getContent());
        $this->assertStringNotContainsString($secret, $this->getJson("/api/v1/storage-keys/{$id}")->assertOk()->getContent());
        $this->assertNotSame($secret, StorageKey::findOrFail($id)->getRawOriginal('secret_key'));
        $job = AgentJob::findOrFail($response->json('job.id'));
        $this->assertSame(AgentAction::SetStorageKeys, $job->action);
        $this->assertSame(['Start SeaweedFS', 'Write keys'], $job->steps);
        $this->assertStringNotContainsString($secret, json_encode($job->payload));
        $this->assertSame(1, $job->payload['keysVersion']);

        // The panel adds the keys of now when it sends the job, and the panel key of the
        // storage instance.
        $instance = $bucket->storageInstance->fresh();
        $this->assertSame(['storageKeys' => ['version' => 1, 'keys' => [
            ['id' => $id, 'accessKey' => $accessKey, 'secretKey' => $secret, 'grants' => [['bucket' => 'acme-photos', 'access' => 'write']]],
        ], 'panel' => ['accessKey' => $instance->panel_access_key, 'secretKey' => $instance->panel_secret_key]]], StorageKeys::forAgent($job));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}$/', $instance->panel_secret_key);
        $this->assertNotSame($instance->panel_secret_key, $instance->getRawOriginal('panel_secret_key'));
        $this->assertSame([], StorageKeys::forAgent(AgentJob::make(['action' => AgentAction::SetStorageBucket, 'payload' => $job->payload])));

        // A key can use only the buckets of its storage instance.
        $foreign = $this->withBucket($this->customer($this->storagePlan(), ['name' => 'Other', 'email' => 'o@example.com']), 'other-files');
        $this->patchJson("/api/v1/storage-keys/{$id}", ['grants' => [['bucketId' => $foreign->id, 'access' => 'read']]])->assertJsonValidationErrors('grants.0.bucketId');
        // The same grants and a new name give no job. New grants give a new keys version.
        $this->patchJson("/api/v1/storage-keys/{$id}", ['name' => 'Website uploads', 'grants' => [['bucketId' => $bucket->id, 'access' => 'write']]])->assertOk()
            ->assertJsonPath('job', null)->assertJsonPath('storageKey.name', 'Website uploads');
        $change = $this->patchJson("/api/v1/storage-keys/{$id}", ['grants' => [['bucketId' => $other->id, 'access' => 'read'], ['bucketId' => $bucket->id, 'access' => 'write']]])->assertOk()
            ->assertJsonPath('storageKey.grants.0.bucketName', 'acme-backups');
        $this->assertSame(2, AgentJob::findOrFail($change->json('job.id'))->payload['keysVersion']);
        $this->assertSame([['bucket' => 'acme-backups', 'access' => 'read'], ['bucket' => 'acme-photos', 'access' => 'write']],
            StorageKeys::forAgent($job)['storageKeys']['keys'][0]['grants']);
    }

    public function test_the_newest_keys_version_marks_the_keys_that_the_server_has(): void
    {
        $bucket = $this->withBucket();
        $this->actingWith($this->user(Role::Owner, $bucket->customer));
        $first = $this->postJson('/api/v1/storage-keys', ['name' => 'First', 'grants' => [['bucketId' => $bucket->id, 'access' => 'read']]])->assertAccepted();
        $second = $this->postJson('/api/v1/storage-keys', ['name' => 'Second', 'grants' => []])->assertAccepted();
        [$a, $b] = [$first->json('storageKey.id'), $second->json('storageKey.id')];

        // The job of the second key ran first. It has the newer keys version, so the server has
        // both keys. The job of the first key then changes nothing.
        $this->assertSame(['pending', 'pending'], [StorageKey::findOrFail($a)->status, StorageKey::findOrFail($b)->status]);
        $this->finish($second->json('job.id'));
        $this->assertSame(['active', 'active'], [StorageKey::findOrFail($a)->status, StorageKey::findOrFail($b)->status]);
        $this->finish($first->json('job.id'));
        $this->assertSame('active', StorageKey::findOrFail($a)->status);

        // A job that fails marks only its own key. A later job that succeeds makes it active.
        $change = $this->patchJson("/api/v1/storage-keys/{$a}", ['grants' => [['bucketId' => $bucket->id, 'access' => 'write']]])->assertOk();
        $this->finish($change->json('job.id'), JobState::Failed);
        $this->assertSame(['failed', 'active'], [StorageKey::findOrFail($a)->status, StorageKey::findOrFail($b)->status]);
        $this->getJson("/api/v1/storage-keys/{$a}")->assertJsonPath('status', 'failed');
        // A key that failed can be written again. Only a key that failed.
        $this->postJson("/api/v1/storage-keys/{$b}/retry")->assertJsonValidationErrors(['storageKey' => 'could not write']);
        $retry = $this->postJson("/api/v1/storage-keys/{$a}/retry")->assertAccepted()->assertJsonPath('storageKey.status', 'pending');
        $this->assertSame(AgentAction::SetStorageKeys, AgentJob::findOrFail($retry->json('job.id'))->action);
        $this->finish($retry->json('job.id'), JobState::Failed);
        $this->assertSame('failed', StorageKey::findOrFail($a)->status);
        $this->finish($this->postJson("/api/v1/storage-keys/{$a}/retry")->assertAccepted()->json('job.id'));
        $this->assertSame('active', StorageKey::findOrFail($a)->status);

        // A removed key operates until the agent wrote the other keys. It is not in the keys of
        // a job that the panel sends after the removal.
        $remove = $this->deleteJson("/api/v1/storage-keys/{$b}")->assertAccepted();
        $job = AgentJob::findOrFail($remove->json('job.id'));
        $this->assertSame([$a], array_column(StorageKeys::forAgent($job)['storageKeys']['keys'], 'id'));
        $this->assertSame('removing', StorageKey::findOrFail($b)->status);
        $this->patchJson("/api/v1/storage-keys/{$b}", ['name' => 'Again'])->assertJsonValidationErrors(['name' => 'removes this key']);
        $this->finish($job->id);
        $this->assertNull(StorageKey::find($b));
        $this->assertSame('active', StorageKey::findOrFail($a)->status);

        // The panel adds the keys when it sends a job. A job that the agent gets after a newer
        // change writes the newer keys, and reports the keys version of the server.
        $third = $this->postJson('/api/v1/storage-keys', ['name' => 'Third', 'grants' => []])->assertAccepted();
        $removeA = $this->deleteJson("/api/v1/storage-keys/{$a}")->assertAccepted();
        $fourth = $this->postJson('/api/v1/storage-keys', ['name' => 'Fourth', 'grants' => []])->assertAccepted();
        $this->finish($third->json('job.id'), result: ['keysVersion' => AgentJob::findOrFail($removeA->json('job.id'))->payload['keysVersion']]);
        $this->assertSame('active', StorageKey::findOrFail($third->json('storageKey.id'))->status);
        $this->assertNull(StorageKey::find($a));
        $this->assertSame('pending', StorageKey::findOrFail($fourth->json('storageKey.id'))->status);
    }

    public function test_a_removed_bucket_loses_its_grants_first(): void
    {
        $bucket = $this->withBucket();
        $keep = $this->withBucket($bucket->customer, 'acme-backups');
        $this->actingWith($this->user(Role::Owner, $bucket->customer));
        $key = $this->postJson('/api/v1/storage-keys', ['name' => 'Uploads', 'grants' => [['bucketId' => $bucket->id, 'access' => 'write'], ['bucketId' => $keep->id, 'access' => 'read']]])->assertAccepted();
        $this->finish($key->json('job.id'));

        $remove = $this->deleteJson("/api/v1/storage-buckets/{$bucket->id}")->assertAccepted();
        $job = AgentJob::findOrFail($remove->json('job.id'));
        $this->assertSame(AgentAction::DeleteStorageBucket, $job->action);
        $this->assertSame(['Write keys', 'Remove bucket', 'Configure edge proxy'], $job->steps);
        $this->assertSame(['bucket' => 'acme-photos', 'storageBucket' => $bucket->id, 'previousStatus' => 'ready', 'keysVersion' => 2], array_diff_key($job->payload, ['storageInstance' => 1]));
        // The keys of the job have no grant for the bucket.
        $this->assertSame([['bucket' => 'acme-backups', 'access' => 'read']], StorageKeys::forAgent($job)['storageKeys']['keys'][0]['grants']);
        $this->deleteJson("/api/v1/storage-buckets/{$bucket->id}")->assertJsonValidationErrors(['storageBucket' => 'removes this bucket']);
        $keyId = $key->json('storageKey.id');
        $this->patchJson("/api/v1/storage-keys/{$keyId}", ['grants' => [['bucketId' => $bucket->id, 'access' => 'read']]])->assertJsonValidationErrors('grants.0.bucketId');
        // A change of the key keeps its grant for the bucket that the panel removes.
        $this->patchJson("/api/v1/storage-keys/{$keyId}", ['name' => 'Renamed', 'grants' => [['bucketId' => $keep->id, 'access' => 'read']]])->assertOk()
            ->assertJsonPath('job', null)->assertJsonCount(2, 'storageKey.grants');

        // A removal that fails in "Write keys" gives the bucket its status again, and the keys
        // get their grants for the bucket again.
        $this->finish($job->id, JobState::Failed);
        $this->assertSame('ready', $bucket->fresh()->status);
        $again = AgentJob::where('action', AgentAction::SetStorageKeys)->get()->firstWhere('payload.keysVersion', 3);
        $this->assertNotNull($again);
        $this->assertSame([['bucket' => 'acme-backups', 'access' => 'read'], ['bucket' => 'acme-photos', 'access' => 'write']], StorageKeys::forAgent($again)['storageKeys']['keys'][0]['grants']);
        // The keys with a grant for the bucket wait for the job, and a failure of the job
        // marks them "failed".
        $this->assertSame('pending', StorageKey::findOrFail($keyId)->status);
        $this->finish($again->id, JobState::Failed);
        $this->assertSame('failed', StorageKey::findOrFail($keyId)->status);
        $this->finish($this->postJson("/api/v1/storage-keys/{$keyId}/retry")->assertAccepted()->json('job.id'));
        $this->assertSame('active', StorageKey::findOrFail($keyId)->status);

        // After "Write keys", SeaweedFS possibly removed the bucket: a removal that fails then
        // makes the bucket "failed".
        $this->finish($this->deleteJson("/api/v1/storage-buckets/{$bucket->id}")->assertAccepted()->json('job.id'), JobState::Failed, 1);
        $this->assertSame('failed', $bucket->fresh()->status);
        $this->finish($this->deleteJson("/api/v1/storage-buckets/{$bucket->id}")->assertAccepted()->json('job.id'));
        $this->assertNull(StorageBucket::find($bucket->id));
        $this->getJson("/api/v1/storage-keys/{$key->json('storageKey.id')}")->assertJsonPath('grants', [['bucketId' => $keep->id, 'bucketName' => 'acme-backups', 'access' => 'read']]);
        // The name is free again.
        $this->postJson('/api/v1/storage-buckets', ['name' => 'acme-photos'])->assertAccepted();
    }

    public function test_a_bucket_removal_that_failed_writes_the_keys_again_when_the_storage_instance_failed(): void
    {
        $bucket = $this->withBucket();
        $instance = $bucket->storageInstance;
        $this->actingWith($this->user());
        $key = $this->postJson('/api/v1/storage-keys', ['name' => 'Uploads', 'grants' => [['bucketId' => $bucket->id, 'access' => 'read']]])->assertAccepted();
        $this->finish($key->json('job.id'));
        $remove = $this->deleteJson("/api/v1/storage-buckets/{$bucket->id}")->assertAccepted();
        // The job that makes the storage instance failed while the removal ran.
        $instance->update(['status' => StorageInstance::FAILED]);
        $this->finish($remove->json('job.id'), JobState::Failed, 1);
        $this->assertSame('failed', $bucket->fresh()->status);

        // The job possibly wrote the keys with no grant for the bucket. The panel writes them
        // again, and the job of the keys also starts the storage instance.
        $again = AgentJob::where('title', 'Give the keys the grants of bucket acme-photos again')->sole();
        $this->assertSame('pending', StorageKey::findOrFail($key->json('storageKey.id'))->status);
        $this->finish($again->id);
        $this->assertSame('active', StorageKey::findOrFail($key->json('storageKey.id'))->status);
        $this->assertSame('starting', $instance->fresh()->status);
    }

    public function test_the_panel_keeps_the_failed_step_of_the_final_report_of_the_agent(): void
    {
        $bucket = $this->withBucket();
        $bucket->storageInstance->server->update(['agent_token_hash' => hash('sha256', 'cfa_secret'), 'certificate_fingerprint' => self::LOCAL_FINGERPRINT, 'local' => true]);
        $this->actingWith($this->user(Role::Owner, $bucket->customer));
        $job = $this->deleteJson("/api/v1/storage-buckets/{$bucket->id}")->assertAccepted()->json('job.id');

        // The report of the start of "Remove bucket" is lost. The final report has the step.
        $this->asLocalAgent('cfa_secret')->postJson("/api/agent/v1/jobs/{$job}/events", ['state' => 'running', 'step' => 0])->assertOk();
        $this->asLocalAgent('cfa_secret')->postJson("/api/agent/v1/jobs/{$job}/events", ['state' => 'failed', 'step' => 1, 'error' => 'The removal failed.'])->assertOk();
        $this->assertSame(1, AgentJob::findOrFail($job)->step);
        $this->assertSame('failed', $bucket->fresh()->status);
    }

    public function test_a_storage_instance_that_failed_keeps_its_buckets_and_makes_them_again(): void
    {
        foreach (['retry', 'change'] as $how) {
            $bucket = $this->withBucket();
            $instance = $bucket->storageInstance;
            $this->actingWith($this->user());
            $key = $this->postJson('/api/v1/storage-keys', ['name' => 'Uploads', 'grants' => [['bucketId' => $bucket->id, 'access' => 'read']]])->assertAccepted();
            $this->finish($key->json('job.id'));

            // A removal that fails in "Remove data" makes the storage instance "failed".
            $this->finish($this->deleteJson("/api/v1/storage-instances/{$instance->id}")->assertAccepted()->json('job.id'), JobState::Failed, 1);
            $this->assertSame('failed', $instance->fresh()->status);
            // A job of a bucket would start SeaweedFS again.
            $this->deleteJson("/api/v1/storage-buckets/{$bucket->id}")->assertJsonValidationErrors(['storageBucket' => 'could not make the storage instance']);

            // "Try again" and a change of the limits also make the buckets and the keys again:
            // the data is possibly gone.
            $before = AgentJob::count();
            if ($how === 'retry') {
                $this->postJson("/api/v1/storage-instances/{$instance->id}/retry")->assertAccepted();
            } else {
                $limits = [...$instance->limits, 'vcpus' => $instance->limits['vcpus'] == 1 ? 2 : 1];
                $this->patchJson("/api/v1/storage-instances/{$instance->id}", ['limits' => $limits])->assertOk()->assertJsonPath('storageInstance.status', 'starting');
                $this->assertEquals($limits, $instance->fresh()->limits);
            }
            $jobs = AgentJob::orderBy('id')->skip($before)->take(10)->get();
            $this->assertSame([AgentAction::SetStorageInstance, AgentAction::SetStorageBucket, AgentAction::SetStorageKeys], $jobs->pluck('action')->all(), $how);
            $this->assertTrue($jobs[0]->payload['create'], $how);
            $this->assertSame('Create bucket acme-photos', $jobs[1]->title);
            $this->assertSame('creating', $bucket->fresh()->status);
            $this->assertSame('pending', StorageKey::findOrFail($key->json('storageKey.id'))->status);
            $this->assertSame(StorageKey::findOrFail($key->json('storageKey.id'))->version, $jobs[2]->payload['keysVersion']);

            // The next run starts with no storage.
            StorageKey::query()->delete();
            StorageBucket::query()->delete();
            StorageInstance::query()->delete();
        }
    }

    public function test_a_removed_storage_instance_removes_its_buckets_and_keys(): void
    {
        $bucket = $this->withBucket();
        $this->actingWith($this->user());
        $key = $this->postJson('/api/v1/storage-keys', ['name' => 'Uploads', 'customerId' => $bucket->customer_id])->assertAccepted();
        // One change at a time: the jobs of the keys and the buckets are jobs of the storage instance.
        $this->deleteJson("/api/v1/storage-instances/{$bucket->storage_instance_id}")->assertJsonValidationErrors(['storageInstance' => 'in progress']);
        $this->finish($key->json('job.id'));
        $remove = $this->deleteJson("/api/v1/storage-instances/{$bucket->storage_instance_id}")->assertAccepted();
        $this->postJson('/api/v1/storage-keys', ['name' => 'Later', 'customerId' => $bucket->customer_id])->assertJsonValidationErrors(['name' => 'removes this storage instance']);
        $this->deleteJson("/api/v1/storage-buckets/{$bucket->id}")->assertJsonValidationErrors(['storageBucket' => 'removes this storage instance']);
        $this->finish($remove->json('job.id'));
        $this->assertSame([0, 0, 0], [StorageInstance::count(), StorageBucket::count(), StorageKey::count()]);

        // A customer with no storage instance makes a bucket before a key.
        $this->postJson('/api/v1/storage-keys', ['name' => 'Uploads', 'customerId' => $bucket->customer_id])->assertJsonValidationErrors(['name' => 'Make a bucket first']);
    }
}
