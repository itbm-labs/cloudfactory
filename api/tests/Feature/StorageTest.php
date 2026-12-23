<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Models\AgentJob;
use App\Models\MailCluster;
use App\Models\Server;
use App\Models\StorageInstance;
use App\Services\DomainPolicy;
use App\Services\JobOutcome;
use App\Services\Storage\StorageInstances;
use App\Services\Storage\StorageServers;
use Tests\TestCase;

/**
 * Storage servers (docs/storage.md): the role "storage", the setup of storage on a server, and
 * the storage instances of the customers. A storage instance is one SeaweedFS process of one
 * customer on one storage server.
 */
class StorageTest extends TestCase
{
    private const GB = 1024 ** 3;

    /** The default limits of a storage instance of a customer with the default plan. */
    private const LIMITS = [...StorageInstances::DEFAULT_LIMITS, 'diskBytes' => 10 * self::GB];

    private function storageServer(string $name = 's3-1', string $hostname = 's3.host.example', array $attributes = []): Server
    {
        return $this->server($attributes + ['name' => $name, 'roles' => ['storage'], 'storage_hostname' => $hostname, 'storage_status' => 'running', 'agent_features' => ['storage']]);
    }

    /** Finishes a job. A job that failed failed in the step $step. */
    private function finish(string $jobId, JobState $state = JobState::Succeeded, int $step = 0): AgentJob
    {
        $job = AgentJob::findOrFail($jobId);
        $job->update(['step' => $step]);
        app(JobOutcome::class)->finish($job, $state, $state === JobState::Failed ? 'failed' : null, []);

        return $job->fresh();
    }

    /** The newest job that writes the keys of a storage instance. */
    private function keysJob(string $instanceId): AgentJob
    {
        return AgentJob::where(['action' => AgentAction::SetStorageKeys->value, 'ref' => "storage-instance:{$instanceId}"])->orderByDesc('id')->firstOrFail();
    }

    public function test_an_administrator_sets_up_storage_on_a_server_with_the_storage_role(): void
    {
        $this->actingWith($this->user());
        $server = $this->server(['roles' => ['web']]);
        $url = "/api/v1/servers/{$server->id}/storage";

        $this->putJson($url, ['hostname' => 's3.host.example'])->assertJsonValidationErrors(['hostname' => 'Give the server the storage role first.']);
        $this->patchJson("/api/v1/servers/{$server->id}", ['roles' => ['web', 'storage']])->assertOk()->assertJsonPath('roles', ['web', 'storage']);
        $this->putJson($url, ['hostname' => 'not a name'])->assertJsonValidationErrors('hostname');
        $this->server(['roles' => ['email'], 'mail_hostname' => 'mail.host.example', 'mail_status' => 'running']);
        $this->putJson($url, ['hostname' => 'mail.host.example'])->assertJsonValidationErrors(['hostname' => 'This name is in use.']);

        $response = $this->putJson($url, ['hostname' => 's3.host.example'])->assertAccepted()
            ->assertJsonPath('server.storage', ['hostname' => 's3.host.example', 'status' => 'starting', 'instances' => 0]);
        $job = AgentJob::findOrFail($response->json('job.id'));
        $this->assertSame(AgentAction::SetStorageServer, $job->action);
        $this->assertSame(['hostname' => 's3.host.example'], $job->payload);
        $this->assertSame(['Check SeaweedFS image', 'Configure edge proxy', 'Get TLS certificate'], $job->steps);
        // One change at a time.
        $this->putJson($url, ['hostname' => 's3.host.example'])->assertJsonValidationErrors(['hostname' => 'Wait until it is complete']);

        $this->finish($job->id);
        $this->assertSame('running', $server->fresh()->storage_status);
        $this->getJson("/api/v1/servers/{$server->id}")->assertJsonPath('storage.status', 'running');

        // A change of the host name that fails keeps the new name with the status "failed". While
        // the job runs, a different server can get the old name, so the panel does not go back.
        $response = $this->putJson($url, ['hostname' => 's3-new.host.example'])->assertAccepted();
        $other = $this->server(['roles' => ['storage']]);
        $this->putJson("/api/v1/servers/{$other->id}/storage", ['hostname' => 's3.host.example'])->assertAccepted();
        $this->finish($response->json('job.id'), JobState::Failed);
        $this->assertSame(['s3-new.host.example', 'failed'], [$server->fresh()->storage_hostname, $server->fresh()->storage_status]);
        $this->finish($this->putJson($url, ['hostname' => 's3-new.host.example'])->assertAccepted()->json('job.id'));
        $this->assertSame('running', $server->fresh()->storage_status);

        // A setup that fails the first time has the status "failed".
        $other = $this->server(['roles' => ['storage']]);
        $response = $this->putJson("/api/v1/servers/{$other->id}/storage", ['hostname' => 's3-2.host.example'])->assertAccepted();
        $this->finish($response->json('job.id'), JobState::Failed);
        $this->assertSame('failed', $other->fresh()->storage_status);
        $this->putJson("/api/v1/servers/{$other->id}/storage", ['hostname' => 's3.host.example'])->assertJsonValidationErrors(['hostname' => 'This name is in use.']);
    }

    public function test_the_host_name_of_the_s3_endpoint_is_not_used_twice(): void
    {
        $this->actingWith($this->user());
        config(['cloudfactory.panel_domain' => 'panel.host.example']);
        $storage = $this->storageServer('s3-1', 's3.host.example');
        $other = $this->server(['roles' => ['storage']]);
        $url = "/api/v1/servers/{$other->id}/storage";
        // The names of the panel, a mail cluster and a different storage server.
        $this->putJson($url, ['hostname' => 'panel.host.example'])->assertJsonValidationErrors(['hostname' => 'This name is in use.']);
        MailCluster::create(['name' => 'mx', 'hostname' => 'mx.host.example', 'status' => 'running', 'phase' => 'done', 'network' => '10.77.16', 'secrets' => []]);
        $this->putJson($url, ['hostname' => 'mx.host.example'])->assertJsonValidationErrors(['hostname' => 'This name is in use.']);
        $this->putJson($url, ['hostname' => 's3.host.example'])->assertJsonValidationErrors(['hostname' => 'This name is in use.']);
        // A server keeps its own name.
        $this->putJson("/api/v1/servers/{$storage->id}/storage", ['hostname' => 's3.host.example'])->assertAccepted();

        // A mail server cannot get the name of an S3 endpoint. The name and the names in it are
        // reserved: a website or a DNS zone of a customer cannot have them.
        $mail = $this->server(['roles' => ['email']]);
        $this->putJson("/api/v1/servers/{$mail->id}/mail", ['hostname' => 's3.host.example'])->assertJsonValidationErrors(['hostname' => 'This name is in use.']);
        $this->assertTrue(StorageServers::uses('S3.host.example'));
        $this->assertContains('s3.host.example', (new DomainPolicy)->reserved());
        $this->assertTrue((new DomainPolicy)->isReserved('bucket.s3.host.example'));
    }

    public function test_only_an_administrator_sets_up_storage(): void
    {
        $server = $this->storageServer();
        $customer = $this->customer();
        $this->actingWith($this->user(Role::Owner, $customer));
        $this->putJson("/api/v1/servers/{$server->id}/storage", ['hostname' => 's3.host.example'])->assertForbidden();
        $this->postJson('/api/v1/storage-instances', ['customerId' => $customer->id])->assertForbidden();
        // A token without the storage scope cannot read the storage instances.
        $this->actingWith($this->user(), ['servers:read']);
        $this->getJson('/api/v1/storage-instances')->assertForbidden();
    }

    public function test_an_administrator_makes_a_storage_instance_for_a_customer(): void
    {
        $this->actingWith($this->user());
        $customer = $this->customer();
        $this->postJson('/api/v1/storage-instances', ['customerId' => $customer->id])
            ->assertJsonValidationErrors(['serverId' => 'No storage server can get a storage instance']);
        $small = $this->storageServer('s3-1', 's3-1.host.example');
        $large = $this->storageServer('s3-2', 's3-2.host.example');
        // The first server has more disk space for storage instances already.
        StorageInstance::create(['customer_id' => $this->customer(null, ['name' => 'Other', 'email' => 'o@example.com'])->id, 'server_id' => $small->id, 'port' => 18000, 'limits' => self::LIMITS, 'status' => 'running']);

        $response = $this->postJson('/api/v1/storage-instances', ['customerId' => $customer->id])->assertAccepted()
            ->assertJsonPath('storageInstance.serverId', $large->id)
            ->assertJsonPath('storageInstance.endpoint', 'https://s3-2.host.example')
            ->assertJsonPath('storageInstance.port', 18000)
            ->assertJsonPath('storageInstance.status', 'starting')
            ->assertJsonPath('storageInstance.limits', ['vcpus' => 1, 'memoryBytes' => 512 * 1024 ** 2, 'diskBytes' => 10 * self::GB]);
        $job = AgentJob::findOrFail($response->json('job.id'));
        $id = $response->json('storageInstance.id');
        $this->assertSame(AgentAction::SetStorageInstance, $job->action);
        $this->assertSame($customer->id, $job->customer_id);
        $this->assertEquals(['storageInstance' => ['id' => $id, 'customer' => $customer->id, 'port' => 18000, 'limits' => ['vcpus' => 1, 'memoryBytes' => 512 * 1024 ** 2, 'diskBytes' => 10 * self::GB]], 'create' => true], $job->payload);
        $this->finish($job->id);
        // A new storage instance has no keys. A second job writes its keys: the panel key.
        $keys = $this->keysJob($id);
        $this->assertSame("Write the keys of the storage instance of {$customer->name}", $keys->title);
        $this->finish($keys->id);
        $this->getJson("/api/v1/storage-instances/{$id}")->assertJsonPath('status', 'running');

        // One storage instance for each customer on each server. The next port of the server.
        $this->postJson('/api/v1/storage-instances', ['customerId' => $customer->id, 'serverId' => $large->id])->assertJsonValidationErrors('customerId');
        // The disk limits of all storage instances of the customer are in the S3 storage of its plan.
        $larger = ['customerId' => $customer->id, 'serverId' => $small->id, 'limits' => ['vcpus' => 2, 'memoryBytes' => self::GB, 'diskBytes' => 50 * self::GB]];
        $this->postJson('/api/v1/storage-instances', $larger)->assertJsonValidationErrors(['limits.diskBytes' => 'allows 10 GB of S3 storage. 0 MB is free.']);
        $this->postJson('/api/v1/storage-instances', ['customerId' => $customer->id, 'serverId' => $small->id])->assertJsonValidationErrors(['customerId' => 'no free S3 storage']);
        $customer->plan->update(['features' => ['storage_bytes' => 60 * self::GB]]);
        $this->postJson('/api/v1/storage-instances', $larger)
            ->assertAccepted()->assertJsonPath('storageInstance.port', 18001)->assertJsonPath('storageInstance.limits.diskBytes', 50 * self::GB);
        $this->postJson('/api/v1/storage-instances', ['customerId' => $customer->id, 'limits' => ['vcpus' => 1, 'memoryBytes' => 1024, 'diskBytes' => 1024]])
            ->assertJsonValidationErrors(['limits.memoryBytes', 'limits.diskBytes']);
        $this->getJson("/api/v1/storage-instances?customerId={$customer->id}")->assertJsonCount(2, 'data');
        $this->getJson("/api/v1/servers/{$small->id}")->assertJsonPath('storage.instances', 2);
    }

    public function test_a_storage_instance_needs_a_ready_storage_server(): void
    {
        $this->actingWith($this->user());
        $customer = $this->customer();
        $web = $this->server(['roles' => ['web']]);
        $this->postJson('/api/v1/storage-instances', ['customerId' => $customer->id, 'serverId' => $web->id])
            ->assertJsonValidationErrors(['serverId' => 'does not have the storage role']);
        $old = $this->storageServer('s3-1', 's3-1.host.example', ['agent_features' => []]);
        $this->postJson('/api/v1/storage-instances', ['customerId' => $customer->id, 'serverId' => $old->id])
            ->assertJsonValidationErrors(['serverId' => 'Update the agent of the server']);
        $starting = $this->storageServer('s3-2', 's3-2.host.example', ['storage_status' => 'starting']);
        $this->postJson('/api/v1/storage-instances', ['customerId' => $customer->id, 'serverId' => $starting->id])
            ->assertJsonValidationErrors(['serverId' => 'is not ready']);
        // A server that does not answer is not ready, and the panel does not select it.
        $offline = $this->storageServer('s3-3', 's3-3.host.example', ['state' => 'offline']);
        $this->postJson('/api/v1/storage-instances', ['customerId' => $customer->id, 'serverId' => $offline->id])
            ->assertJsonValidationErrors(['serverId' => 'The server s3-3 does not answer. Wait until it reports again.']);
        $this->postJson('/api/v1/storage-instances', ['customerId' => $customer->id])
            ->assertJsonValidationErrors(['serverId' => 'No storage server can get a storage instance for this customer.']);
        $customer->update(['suspended' => true]);
        $this->postJson('/api/v1/storage-instances', ['customerId' => $customer->id])->assertStatus(409);
    }

    public function test_new_limits_that_fail_go_back_and_a_failed_instance_is_made_again(): void
    {
        $this->actingWith($this->user());
        $customer = $this->customer();
        $server = $this->storageServer();
        $response = $this->postJson('/api/v1/storage-instances', ['customerId' => $customer->id])->assertAccepted();
        $id = $response->json('storageInstance.id');
        $this->postJson("/api/v1/storage-instances/{$id}/retry")->assertJsonValidationErrors('storageInstance');
        $this->patchJson("/api/v1/storage-instances/{$id}", ['limits' => ['vcpus' => 1, 'memoryBytes' => self::GB, 'diskBytes' => 5 * self::GB]])
            ->assertJsonValidationErrors(['storageInstance' => 'in progress']);
        $this->finish($response->json('job.id'), JobState::Failed);
        $this->assertSame('failed', StorageInstance::findOrFail($id)->status);
        // The job that writes the keys of the new storage instance fails too.
        $this->finish($this->keysJob($id)->id, JobState::Failed);
        // A server that does not answer does not make it again.
        $server->update(['state' => 'offline']);
        $this->postJson("/api/v1/storage-instances/{$id}/retry")->assertJsonValidationErrors(['storageInstance' => 'does not answer']);
        $server->update(['state' => 'healthy']);

        $retry = $this->postJson("/api/v1/storage-instances/{$id}/retry")->assertAccepted()->assertJsonPath('storageInstance.status', 'starting');
        $this->finish($retry->json('job.id'));
        // The panel also writes the keys again, also with no keys of the customer: the job
        // writes the panel key.
        $keys = $this->keysJob($id);
        $this->assertSame("Write the keys of the storage instance of {$customer->name} again", $keys->title);
        $this->finish($keys->id);

        // A disk limit larger than the S3 storage of the plan is refused.
        $this->patchJson("/api/v1/storage-instances/{$id}", ['limits' => ['vcpus' => 1, 'memoryBytes' => self::GB, 'diskBytes' => 20 * self::GB]])
            ->assertJsonValidationErrors(['limits.diskBytes' => 'allows 10 GB of S3 storage. 10 GB is free.']);
        $limits = ['vcpus' => 1, 'memoryBytes' => self::GB, 'diskBytes' => 5 * self::GB];
        $change = $this->patchJson("/api/v1/storage-instances/{$id}", ['limits' => $limits])->assertOk()->assertJsonPath('storageInstance.limits.diskBytes', 5 * self::GB);
        $this->assertSame(['limits' => self::LIMITS], AgentJob::findOrFail($change->json('job.id'))->payload['previous']);
        $this->finish($change->json('job.id'), JobState::Failed);
        $this->assertSame(10 * self::GB, StorageInstance::findOrFail($id)->limits['diskBytes']);
        $this->assertSame('running', StorageInstance::findOrFail($id)->status);
        // The same limits give no job. A request needs the limits.
        $this->patchJson("/api/v1/storage-instances/{$id}", ['limits' => self::LIMITS])->assertOk()->assertJsonPath('job', null);
        $this->patchJson("/api/v1/storage-instances/{$id}", [])->assertUnprocessable()->assertJsonValidationErrors('limits');
        $this->patchJson("/api/v1/storage-instances/{$id}", ['limits' => []])->assertUnprocessable()->assertJsonValidationErrors('limits');
        $this->assertSame(2, $server->fresh()->jobs()->where('action', AgentAction::SetStorageInstance->value)->where('state', JobState::Failed->value)->count());
    }

    public function test_a_storage_instance_is_removed_and_keeps_its_server(): void
    {
        $this->actingWith($this->user());
        $customer = $this->customer();
        $server = $this->storageServer();
        $response = $this->postJson('/api/v1/storage-instances', ['customerId' => $customer->id])->assertAccepted();
        $id = $response->json('storageInstance.id');
        $this->finish($response->json('job.id'));
        $this->finish($this->keysJob($id)->id);

        // The server keeps its role, its host name and its record while it has storage instances.
        $this->patchJson("/api/v1/servers/{$server->id}", ['roles' => ['web']])->assertJsonValidationErrors(['roles' => 'storage instances']);
        $this->putJson("/api/v1/servers/{$server->id}/storage", ['hostname' => 's3-other.host.example'])->assertJsonValidationErrors(['hostname' => 'storage instances']);
        $this->deleteJson("/api/v1/servers/{$server->id}")->assertJsonValidationErrors(['server' => '1 storage instance.']);

        $remove = $this->deleteJson("/api/v1/storage-instances/{$id}")->assertAccepted();
        $job = AgentJob::findOrFail($remove->json('job.id'));
        $this->assertSame(['storageInstance' => $id, 'previousStatus' => 'running'], $job->payload);
        $this->assertSame(['Stop SeaweedFS', 'Remove data', 'Configure edge proxy'], $job->steps);
        $this->deleteJson("/api/v1/storage-instances/{$id}")->assertJsonValidationErrors('storageInstance');
        // A removal that fails in "Stop SeaweedFS" gives the storage instance its status again.
        $this->finish($job->id, JobState::Failed);
        $this->assertSame('running', StorageInstance::findOrFail($id)->status);
        // After the stop, the storage instance does not operate.
        $this->finish($this->deleteJson("/api/v1/storage-instances/{$id}")->assertAccepted()->json('job.id'), JobState::Failed, 1);
        $this->assertSame('failed', StorageInstance::findOrFail($id)->status);
        // In the last step, the data is gone.
        $this->finish($this->deleteJson("/api/v1/storage-instances/{$id}")->assertAccepted()->json('job.id'), JobState::Failed, 2);
        $this->assertNull(StorageInstance::find($id));
        $this->patchJson("/api/v1/servers/{$server->id}", ['roles' => ['web']])->assertOk();
    }

    public function test_an_owner_sees_only_the_storage_instances_of_its_own_customer(): void
    {
        $server = $this->storageServer();
        $acme = $this->customer();
        $other = $this->customer(null, ['name' => 'Other', 'email' => 'other@example.com']);
        $mine = StorageInstance::create(['customer_id' => $acme->id, 'server_id' => $server->id, 'port' => 18000, 'limits' => self::LIMITS, 'status' => 'running']);
        $theirs = StorageInstance::create(['customer_id' => $other->id, 'server_id' => $server->id, 'port' => 18001, 'limits' => self::LIMITS, 'status' => 'running']);

        $this->actingWith($this->user(Role::Owner, $acme));
        $this->getJson('/api/v1/storage-instances')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $mine->id)
            ->assertJsonPath('data.0.endpoint', 'https://s3.host.example');
        $this->getJson("/api/v1/storage-instances/{$theirs->id}")->assertNotFound();
        $this->patchJson("/api/v1/storage-instances/{$mine->id}", ['limits' => self::LIMITS])->assertForbidden();
        $this->deleteJson("/api/v1/storage-instances/{$mine->id}")->assertForbidden();
        $this->postJson("/api/v1/storage-instances/{$mine->id}/retry")->assertForbidden();
    }
}
