<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Models\AgentJob;
use App\Models\Customer;
use App\Models\DeletedMailbox;
use App\Models\MailAlias;
use App\Models\Mailbox;
use App\Models\MailboxSnapshot;
use App\Models\MailDomain;
use App\Models\Server;
use App\Models\Setting;
use App\Services\JobDispatcher;
use App\Services\JobOutcome;
use App\Services\MailboxRestore;
use Tests\TestCase;

/** G15: the removal of a mailbox with a last backup, and the restore of a deleted mailbox. */
class DeletedMailboxTest extends TestCase
{
    private Customer $customer;

    private Server $host;

    private Mailbox $mailbox;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::put('backup_policy', ['daily' => 7, 'weekly' => 4, 'monthly' => 6, 'time' => '03:00', 'target' => 's3:s3.example.com/bucket']);
    }

    private function finish(string $jobId, JobState $state = JobState::Succeeded, array $result = []): AgentJob
    {
        $job = AgentJob::findOrFail($jobId);
        app(JobOutcome::class)->finish($job, $state, $state === JobState::Failed ? 'failed' : null, $result);

        return $job->fresh();
    }

    /** An encrypted mailbox with an older backup. */
    private function mailbox(?Customer $customer = null): Mailbox
    {
        $this->customer = $customer ?? $this->customer();
        $this->host = $this->server(['roles' => ['email'], 'mail_hostname' => 'mail.host.example', 'mail_status' => 'running']);
        $domain = MailDomain::create(['customer_id' => $this->customer->id, 'name' => 'acme.example', 'server_id' => $this->host->id, 'status' => MailDomain::ACTIVE, 'records' => []]);
        $this->mailbox = Mailbox::create(['customer_id' => $this->customer->id, 'mail_domain_id' => $domain->id, 'local_part' => 'info', 'quota_bytes' => 2 * 1024 ** 3, 'status' => MailDomain::ACTIVE,
            'encryption' => true, 'public_key' => 'PUBLIC KEY', 'private_key' => 'PRIVATE KEY']);
        MailboxSnapshot::create(['mailbox_id' => $this->mailbox->id, 'address' => 'info@acme.example', 'server_id' => $this->host->id, 'kind' => 'scheduled',
            'restic_id' => str_repeat('ab', 32), 'size_bytes' => 2048, 'messages' => 12]);
        MailboxSnapshot::query()->update(['created_at' => now()->subDay()]);

        return $this->mailbox;
    }

    /** Removes the mailbox after its last backup. */
    private function remove(): DeletedMailbox
    {
        $this->deleteJson("/api/v1/mail/mailboxes/{$this->mailbox->id}")->assertAccepted()->assertJsonPath('job.title', 'Last backup of mailbox info@acme.example before the removal');
        $backup = AgentJob::where('action', AgentAction::BackupMailbox->value)->sole();
        $this->assertFalse(AgentJob::where('action', AgentAction::DeleteMailbox->value)->exists());
        $this->finish($backup->id, result: ['snapshotId' => str_repeat('cd', 32), 'sizeBytes' => 4096, 'messages' => 14]);
        $this->finish(AgentJob::where('action', AgentAction::DeleteMailbox->value)->sole()->id);
        $this->assertModelMissing($this->mailbox);
        // The backups stay for a set time.
        $this->assertSame(2, MailboxSnapshot::whereNotNull('remove_after')->count());

        return DeletedMailbox::findOrFail($this->mailbox->id);
    }

    public function test_an_owner_restores_a_deleted_mailbox_with_a_new_password(): void
    {
        $this->mailbox();
        $this->actingWith($this->user(Role::Owner, $this->customer));
        $deleted = $this->remove();

        $this->getJson('/api/v1/deleted-mailboxes')->assertOk()
            ->assertJsonPath('data.0.id', $deleted->id)
            ->assertJsonPath('data.0.address', 'info@acme.example')
            ->assertJsonPath('data.0.quotaBytes', 2 * 1024 ** 3)
            ->assertJsonPath('data.0.messages', 14)
            ->assertJsonPath('data.0.encrypted', true)
            ->assertJsonPath('data.0.canRestore', true);

        $response = $this->postJson("/api/v1/deleted-mailboxes/{$deleted->id}/restore")->assertAccepted()
            ->assertJsonPath('mailbox.id', $deleted->id)
            ->assertJsonPath('mailbox.status', MailDomain::PENDING)
            ->assertJsonPath('job.title', 'Restore deleted mailbox info@acme.example');
        $this->assertSame(20, strlen($response->json('password')));
        $this->assertDatabaseHas('audit_entries', ['action' => 'Restored deleted mailbox', 'target' => 'info@acme.example']);
        $this->assertModelMissing($deleted);
        $mailbox = Mailbox::findOrFail($deleted->id);
        $this->assertSame('PRIVATE KEY', $mailbox->private_key);
        $this->assertFalse($mailbox->key_password_current);
        // The weekly prune keeps the backups of the mailbox now.
        $this->assertSame(0, MailboxSnapshot::whereNotNull('remove_after')->count());

        // The mail server makes the mailbox with its encryption, then restores the newest backup.
        $set = AgentJob::findOrFail($response->json('job.id'));
        $this->assertSame(AgentAction::SetMailbox, $set->action);
        $this->assertTrue($set->payload['create']);
        $this->assertSame('PUBLIC KEY', $set->payload['publicKey']);
        $newest = MailboxSnapshot::where('restic_id', str_repeat('cd', 32))->sole();
        $this->assertSame($newest->id, $set->payload[MailboxRestore::THEN_RESTORE]);
        $this->finish($set->id);
        $restore = AgentJob::where('action', AgentAction::RestoreMailbox->value)->sole();
        $this->assertSame('Restore the messages of info@acme.example', $restore->title);
        $this->assertSame(str_repeat('cd', 32), $restore->payload['snapshotId']);
        $this->assertSame("s3:s3.example.com/bucket/servers/{$this->host->id}", $restore->payload['target']);
        $this->getJson('/api/v1/deleted-mailboxes')->assertJsonCount(0, 'data');
    }

    public function test_a_mailbox_that_the_mail_server_does_not_make_gets_no_restore(): void
    {
        $this->mailbox();
        $this->actingWith($this->user());
        $deleted = $this->remove();
        $id = $this->postJson("/api/v1/deleted-mailboxes/{$deleted->id}/restore")->assertAccepted()->json('job.id');
        $this->finish($id, JobState::Failed);

        $this->assertSame(MailDomain::FAILED, Mailbox::findOrFail($deleted->id)->status);
        $this->assertFalse(AgentJob::where('action', AgentAction::RestoreMailbox->value)->exists());
    }

    public function test_a_restore_checks_the_address_and_the_plan(): void
    {
        $customer = $this->customer($this->plan(['features' => ['self_restore' => false]]));
        $this->mailbox($customer);
        $this->actingWith($this->user());
        $deleted = $this->remove();

        // The plan does not include restores by the owners.
        $this->actingWith($this->user(Role::Owner, $customer));
        $this->getJson('/api/v1/deleted-mailboxes')->assertJsonPath('data.0.canRestore', false);
        $this->postJson("/api/v1/deleted-mailboxes/{$deleted->id}/restore")->assertUnprocessable()->assertJsonValidationErrors('plan');
        // A different owner does not see it.
        $this->actingWith($this->user(Role::Owner, $this->customer()));
        $this->getJson('/api/v1/deleted-mailboxes')->assertJsonCount(0, 'data');
        $this->postJson("/api/v1/deleted-mailboxes/{$deleted->id}/restore")->assertNotFound();

        // An alias has the address now.
        $admin = $this->user();
        $this->actingWith($admin);
        $alias = MailAlias::create(['customer_id' => $customer->id, 'mail_domain_id' => $deleted->mail_domain_id, 'local_part' => 'info', 'kind' => MailAlias::FORWARDER,
            'destinations' => ['it@example.com'], 'status' => MailDomain::ACTIVE]);
        $this->postJson("/api/v1/deleted-mailboxes/{$deleted->id}/restore")->assertJsonValidationErrors(['mailbox' => 'The address info@acme.example is in use now.']);
        $alias->delete();
        // A token that cannot change the mailboxes cannot restore one.
        $this->actingWith($admin, ['backups:write']);
        $this->postJson("/api/v1/deleted-mailboxes/{$deleted->id}/restore")->assertForbidden();
        // The mail server of the domain has no backup of the mailbox.
        $this->actingWith($admin);
        MailboxSnapshot::query()->update(['server_id' => $this->server(['name' => 'old-mail'])->id]);
        $this->postJson("/api/v1/deleted-mailboxes/{$deleted->id}/restore")->assertJsonValidationErrors(['mailbox' => 'has no backup of this mailbox']);
        $this->assertSame(0, Mailbox::count());
    }

    public function test_the_record_goes_with_the_backups(): void
    {
        $this->mailbox();
        $this->actingWith($this->user());
        $deleted = $this->remove();
        $this->travel(31)->days();
        $this->getJson('/api/v1/deleted-mailboxes')->assertJsonCount(0, 'data');
        $this->postJson("/api/v1/deleted-mailboxes/{$deleted->id}/restore")->assertJsonValidationErrors('mailbox');

        $prune = app(JobDispatcher::class)->dispatch($this->host, AgentAction::PruneBackups, ['target' => 'x', 'forgetWebsiteIds' => [], 'forgetMovedWebsiteIds' => [], 'forgetMailboxIds' => [$deleted->id]], 'Prune');
        $this->finish($prune->id);
        $this->assertModelMissing($deleted);
    }

    public function test_a_mailbox_with_no_backup_has_no_record(): void
    {
        $this->mailbox();
        MailboxSnapshot::query()->delete();
        Setting::put('backup_policy', ['daily' => 7, 'weekly' => 4, 'monthly' => 6, 'time' => '03:00', 'target' => '']);
        $this->actingWith($this->user());
        // With no backup target, there is no last backup.
        $this->deleteJson("/api/v1/mail/mailboxes/{$this->mailbox->id}")->assertAccepted()->assertJsonPath('job.title', 'Remove mailbox info@acme.example');
        $this->finish(AgentJob::where('action', AgentAction::DeleteMailbox->value)->sole()->id);
        $this->assertModelMissing($this->mailbox);
        $this->assertSame(0, DeletedMailbox::count());
    }
}
