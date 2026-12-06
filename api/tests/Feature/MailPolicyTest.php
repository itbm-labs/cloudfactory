<?php

namespace Tests\Feature;

use App\Demo\RunDemoJob;
use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Models\AgentJob;
use App\Models\AuditEntry;
use App\Models\Customer;
use App\Models\MailAlias;
use App\Models\Mailbox;
use App\Models\MailDomain;
use App\Models\MailSenderRule;
use App\Models\Server;
use App\Services\JobOutcome;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The policy of a mail domain: the catch-all address and the sender rules. Each change starts
 * a job with all of the policy of the domain. When the job fails, the panel puts back the state
 * from before the change.
 */
class MailPolicyTest extends TestCase
{
    private Customer $customer;

    private Server $host;

    private MailDomain $domain;

    private Mailbox $info;

    /**
     * A customer with the mail domain acme.example: the mailboxes info@ and sales@, the alias
     * hello@ of info@ and the forwarder team@.
     */
    private function hosting(): void
    {
        $this->customer = $this->customer();
        $this->host = $this->server(['roles' => ['web', 'email'], 'mail_hostname' => 'mail.host.example', 'mail_status' => 'running']);
        $this->domain = $this->mailDomain('acme.example');
        $this->info = $this->mailbox($this->domain, 'info');
        $this->mailbox($this->domain, 'sales');
        $this->alias($this->domain, 'hello', MailAlias::ALIAS, ['info@acme.example']);
        $this->alias($this->domain, 'team', MailAlias::FORWARDER, ['olu@elsewhere.example']);
        $this->actingWith($this->user(Role::Owner, $this->customer));
    }

    private function mailDomain(string $name, string $status = MailDomain::ACTIVE, ?Customer $customer = null): MailDomain
    {
        return MailDomain::create(['customer_id' => ($customer ?? $this->customer)->id, 'server_id' => $this->host->id, 'name' => $name, 'status' => $status, 'records' => []]);
    }

    private function mailbox(MailDomain $domain, string $localPart, string $status = MailDomain::ACTIVE): Mailbox
    {
        return Mailbox::create(['customer_id' => $domain->customer_id, 'mail_domain_id' => $domain->id, 'local_part' => $localPart, 'quota_bytes' => 1024 ** 3, 'status' => $status]);
    }

    private function alias(MailDomain $domain, string $localPart, string $kind, array $destinations): MailAlias
    {
        return MailAlias::create(['customer_id' => $domain->customer_id, 'mail_domain_id' => $domain->id, 'local_part' => $localPart, 'kind' => $kind, 'destinations' => $destinations, 'status' => MailDomain::ACTIVE]);
    }

    private function rule(?Mailbox $mailbox, string $sender, string $action = MailSenderRule::BLOCK, ?MailDomain $domain = null): MailSenderRule
    {
        $domain ??= $this->domain;

        return MailSenderRule::create(['customer_id' => $domain->customer_id, 'mail_domain_id' => $domain->id, 'mailbox_id' => $mailbox?->id, 'sender' => $sender, 'action' => $action]);
    }

    /** The job ends. A job that fails at a later step first reports the steps before it. */
    private function finish(string $jobId, JobState $state = JobState::Succeeded, int $step = 0): AgentJob
    {
        $job = AgentJob::findOrFail($jobId);
        if ($step > 0) {
            app(JobOutcome::class)->progress($job, $step);
        }
        app(JobOutcome::class)->finish($job, $state, $state === JobState::Failed ? 'failed' : null);

        return $job->fresh();
    }

    private function catchAll(?string $localPart): TestResponse
    {
        return $this->putJson("/api/v1/mail/domains/{$this->domain->id}/catch-all", ['localPart' => $localPart]);
    }

    private function addRules(array $senders, string $action = MailSenderRule::BLOCK, ?string $mailboxId = null): TestResponse
    {
        return $this->postJson("/api/v1/mail/domains/{$this->domain->id}/sender-rules", ['senders' => $senders, 'action' => $action, 'mailboxId' => $mailboxId]);
    }

    public function test_a_user_sets_and_clears_the_catch_all_address(): void
    {
        $this->hosting();
        $this->getJson("/api/v1/mail/domains/{$this->domain->id}")->assertOk()->assertJsonPath('catchAll', null);

        $response = $this->catchAll('info')->assertAccepted()->assertJsonPath('mailDomain.catchAll', 'info')
            ->assertJsonPath('job.title', 'Change catch-all address of acme.example')->assertJsonPath('job.steps', ['Set catch-all address', 'Set sender rules']);
        $job = AgentJob::findOrFail($response->json('job.id'));
        $this->assertSame(AgentAction::SetMailDomainPolicy, $job->action);
        $this->assertSame($this->customer->id, $job->customer_id);
        // Each domain has its own ref. The web groups the jobs that failed by the ref.
        $this->assertSame('mail-domain:'.$this->domain->id, $job->ref);
        $this->assertSame(['domain' => 'acme.example', 'mailDomainId' => $this->domain->id, 'catchAll' => 'info', 'senderRules' => [], 'revert' => ['catchAll' => ['from' => null, 'to' => 'info']]], $job->payload);
        $this->assertSame('Set catch-all address', AuditEntry::latest('id')->value('action'));
        $this->finish($job->id);
        $this->getJson("/api/v1/mail/domains/{$this->domain->id}")->assertJsonPath('catchAll', 'info');

        // The same address again sends the policy again. This repairs the mail server after a
        // job that failed.
        $again = $this->catchAll('info')->assertAccepted()->assertJsonPath('mailDomain.catchAll', 'info');
        $this->assertSame(2, AgentJob::count());
        $this->assertSame(['catchAll' => ['from' => 'info', 'to' => 'info']], AgentJob::findOrFail($again->json('job.id'))->payload['revert']);
        $this->finish($again->json('job.id'));

        // An alias of the domain can be the catch-all address too.
        $this->finish($this->catchAll('hello')->assertAccepted()->json('job.id'));
        $this->assertSame('hello', $this->domain->fresh()->catch_all);

        $cleared = $this->catchAll(null)->assertAccepted()->assertJsonPath('mailDomain.catchAll', null);
        $this->assertSame('', AgentJob::findOrFail($cleared->json('job.id'))->payload['catchAll']);
        $this->assertSame(['from' => 'hello', 'to' => null], AgentJob::findOrFail($cleared->json('job.id'))->payload['revert']['catchAll']);
        $this->assertNull($this->domain->fresh()->catch_all);
    }

    public function test_the_catch_all_address_is_an_active_mailbox_or_alias_of_the_domain(): void
    {
        $this->hosting();
        $other = $this->mailDomain('other.example');
        $this->mailbox($other, 'orders');
        $this->mailbox($this->domain, 'new', MailDomain::PENDING);

        $this->catchAll('team')->assertUnprocessable()->assertJsonValidationErrors(['localPart' => 'A forwarder cannot be the catch-all address. Choose a mailbox or an alias of this domain.']);
        foreach (['orders', 'nobody', 'new'] as $localPart) {
            $this->catchAll($localPart)->assertUnprocessable()->assertJsonValidationErrors(['localPart' => 'Choose a mailbox or an alias of this domain.']);
        }
        $this->catchAll('Info')->assertUnprocessable()->assertJsonValidationErrors('localPart');
        $this->putJson("/api/v1/mail/domains/{$this->domain->id}/catch-all", [])->assertUnprocessable()->assertJsonValidationErrors('localPart');
        $this->assertSame(0, AgentJob::count());
        $this->assertNull($this->domain->fresh()->catch_all);
    }

    public function test_the_job_has_all_rules_of_the_domain_in_a_stable_order(): void
    {
        $this->hosting();
        $sales = Mailbox::where('local_part', 'sales')->firstOrFail();
        $going = $this->mailbox($this->domain, 'old');
        $this->rule($sales, 'b@shop.example');
        $this->rule($this->info, 'news@shop.example');
        $this->rule(null, '@spam.example');
        $this->rule(null, '@partner.example.net', MailSenderRule::ALLOW);
        $this->rule($going, '@old.example');
        $going->update(['status' => MailDomain::REMOVING]);
        // A rule of a different domain is not in the job.
        $this->rule(null, '@other.example', domain: $this->mailDomain('other.example'));

        $job = AgentJob::findOrFail($this->addRules(['a@shop.example'], MailSenderRule::ALLOW, $sales->id)->assertAccepted()->json('job.id'));
        $this->assertSame([
            ['localPart' => '', 'sender' => '@partner.example.net', 'allow' => true],
            ['localPart' => '', 'sender' => '@spam.example', 'allow' => false],
            ['localPart' => 'info', 'sender' => 'news@shop.example', 'allow' => false],
            ['localPart' => 'sales', 'sender' => 'a@shop.example', 'allow' => true],
            ['localPart' => 'sales', 'sender' => 'b@shop.example', 'allow' => false],
        ], $job->payload['senderRules']);
        $this->assertSame('', $job->payload['catchAll']);
    }

    public function test_a_job_that_fails_puts_back_the_catch_all_address(): void
    {
        $this->hosting();
        $this->finish($this->catchAll('info')->json('job.id'));

        $this->finish($this->catchAll('hello')->assertAccepted()->json('job.id'), JobState::Failed);
        $this->assertSame('info', $this->domain->fresh()->catch_all);
        $this->finish($this->catchAll(null)->assertAccepted()->json('job.id'), JobState::Failed);
        $this->assertSame('info', $this->domain->fresh()->catch_all);

        // The job failed after the first step: the mail server has the new address, so the
        // panel keeps it.
        $this->finish($this->catchAll('sales')->assertAccepted()->json('job.id'), JobState::Failed, 1);
        $this->assertSame('sales', $this->domain->fresh()->catch_all);
        $this->finish($this->catchAll('info')->assertAccepted()->json('job.id'));

        // The old address went while the job ran: the domain gets no catch-all address.
        $job = $this->catchAll('hello')->assertAccepted()->json('job.id');
        $this->info->update(['status' => MailDomain::REMOVING]);
        $this->finish($job, JobState::Failed);
        $this->assertNull($this->domain->fresh()->catch_all);
    }

    public function test_a_job_that_fails_after_the_first_step_puts_back_the_rules(): void
    {
        $this->hosting();
        $added = $this->addRules(['news@shop.example'])->assertAccepted();
        $failed = $this->finish($added->json('job.id'), JobState::Failed, 1);
        $this->assertSame(1, $failed->step);
        $this->assertSame(0, MailSenderRule::count());
    }

    public function test_a_job_that_fails_removes_the_new_rules_and_puts_back_a_removed_rule(): void
    {
        $this->hosting();
        $kept = $this->rule(null, '@spam.example');
        $kept->forceFill(['created_at' => '2026-01-02 03:04:05'])->save();

        $added = $this->addRules(['news@shop.example', '@ads.example'])->assertAccepted();
        $this->assertSame(['added' => $added->json('senderRules.*.id')], AgentJob::findOrFail($added->json('job.id'))->payload['revert']);
        $this->assertSame(3, MailSenderRule::count());
        $this->finish($added->json('job.id'), JobState::Failed);
        $this->assertSame([$kept->id], MailSenderRule::pluck('id')->all());

        $removed = $this->deleteJson("/api/v1/mail/sender-rules/{$kept->id}")->assertAccepted();
        $this->assertSame([], AgentJob::findOrFail($removed->json('job.id'))->payload['senderRules']);
        $this->assertSame(0, MailSenderRule::count());
        $this->finish($removed->json('job.id'), JobState::Failed);
        $back = MailSenderRule::findOrFail($kept->id);
        $this->assertSame(['@spam.example', MailSenderRule::BLOCK, null, '2026-01-02 03:04:05'], [$back->sender, $back->action, $back->mailbox_id, $back->created_at->format('Y-m-d H:i:s')]);

        // A rule does not come back when its mailbox went.
        $rule = $this->rule($this->info, 'news@shop.example');
        $job = $this->deleteJson("/api/v1/mail/sender-rules/{$rule->id}")->assertAccepted()->json('job.id');
        $this->info->delete();
        $this->finish($job, JobState::Failed);
        $this->assertFalse(MailSenderRule::whereKey($rule->id)->exists());

        // A job that succeeds changes nothing more.
        $this->finish($this->addRules(['@ads.example'])->json('job.id'));
        $this->assertSame(['@ads.example', '@spam.example'], MailSenderRule::orderBy('sender')->pluck('sender')->all());
    }

    public function test_the_catch_all_address_cannot_be_removed(): void
    {
        $this->hosting();
        $this->finish($this->catchAll('hello')->json('job.id'));
        $alias = MailAlias::where('local_part', 'hello')->firstOrFail();

        $this->deleteJson("/api/v1/mail/aliases/{$alias->id}")->assertUnprocessable()
            ->assertJsonValidationErrors(['mailAliasId' => 'hello@acme.example is the catch-all address of the domain. Change the catch-all address first.']);
        // The alias goes with its mailbox, so the mailbox cannot go either.
        $this->deleteJson("/api/v1/mail/mailboxes/{$this->info->id}")->assertUnprocessable()->assertJsonValidationErrors('mailboxId');

        $this->finish($this->catchAll('info')->json('job.id'));
        $this->deleteJson("/api/v1/mail/mailboxes/{$this->info->id}")->assertUnprocessable()
            ->assertJsonValidationErrors(['mailboxId' => 'info@acme.example is the catch-all address of the domain. Change the catch-all address first.']);
        $this->deleteJson("/api/v1/mail/aliases/{$alias->id}")->assertAccepted();

        // An alias of the mailbox in a different domain of the customer.
        $other = $this->mailDomain('other.example');
        $this->alias($other, 'orders', MailAlias::ALIAS, ['info@acme.example']);
        $other->update(['catch_all' => 'orders']);
        $this->finish($this->catchAll(null)->json('job.id'));
        $this->deleteJson("/api/v1/mail/mailboxes/{$this->info->id}")->assertUnprocessable()
            ->assertJsonValidationErrors(['mailboxId' => 'orders@other.example is the catch-all address of the domain. Change the catch-all address first.']);
        $other->update(['catch_all' => null]);
        $this->deleteJson("/api/v1/mail/mailboxes/{$this->info->id}")->assertAccepted();
    }

    /** An open policy job has the rules of the mailbox, so the mailbox cannot go before the job ends. */
    public function test_a_mailbox_with_rules_waits_for_the_open_policy_job(): void
    {
        $this->hosting();
        $sales = Mailbox::where('local_part', 'sales')->firstOrFail();
        $job = $this->addRules(['news@shop.example'], MailSenderRule::BLOCK, $this->info->id)->json('job.id');

        $this->deleteJson("/api/v1/mail/mailboxes/{$this->info->id}")->assertUnprocessable()
            ->assertJsonValidationErrors(['mailboxId' => 'A change of the sender rules of this domain is in progress. Wait until it is complete.']);
        // A mailbox with no rules does not wait.
        $this->deleteJson("/api/v1/mail/mailboxes/{$sales->id}")->assertAccepted();

        $this->finish($job);
        $this->deleteJson("/api/v1/mail/mailboxes/{$this->info->id}")->assertAccepted();
    }

    /**
     * The agent removes the rules of a mailbox before it removes the account, and a policy job
     * during the removal leaves out the rules of the mailbox. When the removal fails, the panel
     * sends the policy again.
     */
    public function test_a_failed_removal_of_a_mailbox_with_rules_sends_the_policy_again(): void
    {
        $this->hosting();
        $sales = Mailbox::where('local_part', 'sales')->firstOrFail();
        $this->rule($sales, 'news@shop.example');
        $removal = $this->deleteJson("/api/v1/mail/mailboxes/{$sales->id}")->assertAccepted()->json('job.id');

        // A change of the domain during the removal: the job has no rules of the mailbox.
        $change = AgentJob::findOrFail($this->addRules(['@ads.example'])->assertAccepted()->json('job.id'));
        $this->assertSame([['localPart' => '', 'sender' => '@ads.example', 'allow' => false]], $change->payload['senderRules']);
        $this->finish($change->id);

        $this->finish($removal, JobState::Failed);
        $this->assertSame(MailDomain::ACTIVE, $sales->fresh()->status);
        $again = AgentJob::where('title', 'Set the policy of acme.example again')->sole();
        $this->assertSame([AgentAction::SetMailDomainPolicy, 'mail-domain:'.$this->domain->id, JobState::Queued], [$again->action, $again->ref, $again->state]);
        $this->assertSame([
            ['localPart' => '', 'sender' => '@ads.example', 'allow' => false],
            ['localPart' => 'sales', 'sender' => 'news@shop.example', 'allow' => false],
        ], $again->payload['senderRules']);
        $this->assertSame([], $again->payload['revert']);

        // When this job fails too, the panel has nothing to put back.
        $this->finish($again->id, JobState::Failed);
        $this->assertSame(2, MailSenderRule::count());
        $this->assertNull($this->domain->fresh()->catch_all);
    }

    public function test_a_failed_removal_with_no_part_of_the_policy_sends_nothing(): void
    {
        $this->hosting();
        $this->rule(null, '@spam.example');
        $sales = Mailbox::where('local_part', 'sales')->firstOrFail();
        $alias = MailAlias::where('local_part', 'hello')->firstOrFail();
        $this->finish($this->deleteJson("/api/v1/mail/mailboxes/{$sales->id}")->assertAccepted()->json('job.id'), JobState::Failed);
        $this->finish($this->deleteJson("/api/v1/mail/aliases/{$alias->id}")->assertAccepted()->json('job.id'), JobState::Failed);

        $this->assertSame([MailDomain::ACTIVE, MailDomain::ACTIVE], [$sales->fresh()->status, $alias->fresh()->status]);
        $this->assertSame(0, AgentJob::where('action', AgentAction::SetMailDomainPolicy)->count());
    }

    public function test_a_failed_removal_of_a_catch_all_address_or_a_domain_sends_the_policy_again(): void
    {
        $this->hosting();
        // The catch-all address is the alias that the panel removes. The API refuses this
        // change, but the result of the job does not depend on that check.
        $alias = MailAlias::where('local_part', 'hello')->firstOrFail();
        $removal = $this->deleteJson("/api/v1/mail/aliases/{$alias->id}")->assertAccepted()->json('job.id');
        $this->domain->update(['catch_all' => 'hello']);
        $this->finish($removal, JobState::Failed);
        $again = AgentJob::where('action', AgentAction::SetMailDomainPolicy)->sole();
        $this->assertSame(['hello', []], [$again->payload['catchAll'], $again->payload['senderRules']]);
        $this->finish($again->id);

        // A domain with rules of the domain.
        $other = $this->mailDomain('other.example');
        $this->rule(null, '@spam.example', domain: $other);
        $this->finish($this->deleteJson("/api/v1/mail/domains/{$other->id}")->assertAccepted()->json('job.id'), JobState::Failed);
        $this->assertSame(MailDomain::ACTIVE, $other->fresh()->status);
        $again = AgentJob::where('title', 'Set the policy of other.example again')->sole();
        $this->assertSame('other.example', $again->payload['domain']);
        $this->assertSame([['localPart' => '', 'sender' => '@spam.example', 'allow' => false]], $again->payload['senderRules']);

        // A domain with no policy.
        $this->finish($again->id);
        $empty = $this->mailDomain('empty.example');
        $this->finish($this->deleteJson("/api/v1/mail/domains/{$empty->id}")->assertAccepted()->json('job.id'), JobState::Failed);
        $this->assertSame(2, AgentJob::where('action', AgentAction::SetMailDomainPolicy)->count());
    }

    /** The agent clears the catch-all address when its address goes. The panel does the same. */
    public function test_the_removal_of_the_catch_all_address_clears_it(): void
    {
        $this->hosting();
        $sales = Mailbox::where('local_part', 'sales')->firstOrFail();
        $removal = $this->deleteJson("/api/v1/mail/mailboxes/{$sales->id}")->assertAccepted()->json('job.id');
        // The catch-all address is the mailbox that the panel removes. The API refuses this
        // change, but the result of the job does not depend on that check.
        $this->domain->update(['catch_all' => 'sales']);
        $this->finish($removal);
        $this->assertFalse(Mailbox::whereKey($sales->id)->exists());
        $this->assertNull($this->domain->fresh()->catch_all);

        $alias = MailAlias::where('local_part', 'hello')->firstOrFail();
        $removal = $this->deleteJson("/api/v1/mail/aliases/{$alias->id}")->assertAccepted()->json('job.id');
        $this->domain->update(['catch_all' => 'hello']);
        $this->finish($removal);
        $this->assertNull($this->domain->fresh()->catch_all);

        // A different catch-all address stays.
        $team = MailAlias::where('local_part', 'team')->firstOrFail();
        $removal = $this->deleteJson("/api/v1/mail/aliases/{$team->id}")->assertAccepted()->json('job.id');
        $this->domain->update(['catch_all' => 'info']);
        $this->finish($removal);
        $this->assertSame('info', $this->domain->fresh()->catch_all);
    }

    public function test_a_user_lists_adds_and_removes_sender_rules(): void
    {
        $this->hosting();
        $url = "/api/v1/mail/domains/{$this->domain->id}/sender-rules";
        $this->getJson($url)->assertOk()->assertJsonPath('data', []);

        $response = $this->addRules(['news@shop.example', '@spam.example'])->assertAccepted()
            ->assertJsonPath('job.title', 'Add sender rules of acme.example')
            ->assertJsonPath('senderRules.0.address', '@acme.example')->assertJsonPath('senderRules.0.sender', 'news@shop.example')
            ->assertJsonPath('senderRules.0.action', 'block')->assertJsonPath('senderRules.0.mailboxId', null)
            ->assertJsonStructure(['senderRules' => [['id', 'mailDomainId', 'mailboxId', 'address', 'sender', 'action', 'createdAt']]]);
        $this->assertSame('Added sender rules', AuditEntry::latest('id')->value('action'));
        $this->finish($response->json('job.id'));
        // The middleware trims each sender.
        $this->finish($this->addRules([' @partner.example.net '], MailSenderRule::ALLOW, $this->info->id)->assertAccepted()
            ->assertJsonPath('senderRules.0.address', 'info@acme.example')->assertJsonPath('senderRules.0.sender', '@partner.example.net')->json('job.id'));
        // A mailbox can have a rule for a sender that has a rule of the domain.
        $this->finish($this->addRules(['@spam.example'], MailSenderRule::ALLOW, $this->info->id)->assertAccepted()->json('job.id'));

        $list = $this->getJson($url)->assertOk()->json('data');
        $this->assertSame(
            ['@acme.example @spam.example block', '@acme.example news@shop.example block', 'info@acme.example @partner.example.net allow', 'info@acme.example @spam.example allow'],
            array_map(fn (array $r) => "{$r['address']} {$r['sender']} {$r['action']}", $list),
        );

        $created = DB::table('mail_sender_rules')->where('id', $list[1]['id'])->value('created_at');
        $removed = $this->deleteJson("/api/v1/mail/sender-rules/{$list[1]['id']}")->assertAccepted()->assertJsonPath('job.title', 'Remove sender rule of acme.example');
        $this->assertSame('Removed sender rule', AuditEntry::latest('id')->value('action'));
        $this->assertSame(['removed' => [[
            'id' => $list[1]['id'], 'customer_id' => $this->customer->id, 'mail_domain_id' => $this->domain->id, 'mailbox_id' => null,
            'sender' => 'news@shop.example', 'action' => 'block', 'created_at' => $created,
        ]]], AgentJob::findOrFail($removed->json('job.id'))->payload['revert']);
        $this->getJson($url)->assertJsonCount(3, 'data');
        $this->deleteJson("/api/v1/mail/sender-rules/{$list[1]['id']}")->assertNotFound();
    }

    public function test_the_limits_of_the_sender_rules(): void
    {
        $this->hosting();
        $many = array_map(fn (int $n) => "sender{$n}@shop.example", range(1, MailSenderRule::MAX_PER_REQUEST + 1));
        $this->addRules($many)->assertUnprocessable()->assertJsonValidationErrors(['senders' => 'Add at most 100 senders in one request.']);
        $this->addRules([])->assertUnprocessable()->assertJsonValidationErrors('senders');
        $this->addRules(['@spam.example'], 'refuse')->assertUnprocessable()->assertJsonValidationErrors('action');

        // The address of the mailbox and the sender have at most 254 characters together.
        $long = str_repeat('a', 60).'@'.str_repeat('b', 60).'.'.str_repeat('c', 60).'.'.str_repeat('d', 49).'.example';
        $this->assertSame(240, strlen($long));
        $this->addRules(['@ok.example', $long], mailboxId: $this->info->id)->assertUnprocessable()
            ->assertJsonValidationErrors(['senders.1' => 'This sender is too long for this address.'])->assertJsonMissingValidationErrors('senders.0');
        $this->addRules([$long])->assertAccepted();
        MailSenderRule::query()->delete();
        AgentJob::query()->delete();

        // At most 500 rules for a domain: the rules of the domain and of its mailboxes together.
        foreach (range(1, MailSenderRule::MAX_PER_DOMAIN - 2) as $n) {
            $this->rule($n % 2 ? $this->info : null, "sender{$n}@shop.example");
        }
        $this->addRules(['a@shop.example', 'b@shop.example', 'c@shop.example'])->assertUnprocessable()
            ->assertJsonValidationErrors(['senders' => 'A mail domain has at most 500 sender rules.']);
        $this->addRules(['a@shop.example', 'b@shop.example'])->assertAccepted();
        $this->assertSame(MailSenderRule::MAX_PER_DOMAIN, MailSenderRule::count());
    }

    public function test_duplicate_senders_and_upper_case_are_refused(): void
    {
        $this->hosting();
        $this->rule(null, 'news@shop.example');

        $this->addRules(['@spam.example', 'news@shop.example'])->assertUnprocessable()
            ->assertJsonValidationErrors(['senders.1' => 'There is a rule for news@shop.example already. Remove it first.']);
        $this->addRules(['@spam.example', '@spam.example'])->assertUnprocessable()->assertJsonValidationErrors(['senders.1' => 'This sender is in the list two times.']);
        $this->addRules(['News@Shop.example'])->assertUnprocessable()->assertJsonValidationErrors('senders.0');
        $this->addRules(['shop.example', 'a@@shop.example', '@'])->assertUnprocessable()->assertJsonValidationErrors(['senders.0', 'senders.1', 'senders.2']);
        $this->assertSame(1, MailSenderRule::count());
        $this->assertSame(0, AgentJob::count());
        // The same sender for a mailbox is a different rule.
        $this->addRules(['news@shop.example'], mailboxId: $this->info->id)->assertAccepted();
    }

    public function test_a_rule_of_a_mailbox_needs_a_mailbox_of_the_domain(): void
    {
        $this->hosting();
        $other = $this->mailbox($this->mailDomain('other.example'), 'orders');
        $going = $this->mailbox($this->domain, 'old', MailDomain::REMOVING);
        $failed = $this->mailbox($this->domain, 'broken', MailDomain::FAILED);

        foreach ([$other->id, $going->id, $failed->id, 'nothing'] as $id) {
            $this->addRules(['@spam.example'], mailboxId: $id)->assertUnprocessable()->assertJsonValidationErrors(['mailboxId' => 'Choose a mailbox of this domain.']);
        }
        $this->addRules(['@spam.example'], mailboxId: $this->mailbox($this->domain, 'new', MailDomain::PENDING)->id)->assertAccepted();
    }

    public function test_another_customer_cannot_see_or_change_the_policy(): void
    {
        $this->hosting();
        $rule = $this->rule(null, '@spam.example');
        $this->actingWith($this->user(Role::Owner, $this->customer(null, ['name' => 'Other Ltd', 'email' => 'it@other.example'])));

        $this->getJson("/api/v1/mail/domains/{$this->domain->id}/sender-rules")->assertNotFound();
        $this->catchAll('info')->assertNotFound();
        $this->addRules(['news@shop.example'])->assertNotFound();
        $this->deleteJson("/api/v1/mail/sender-rules/{$rule->id}")->assertNotFound();
        $this->assertNull($this->domain->fresh()->catch_all);
        $this->assertSame(1, MailSenderRule::count());
    }

    public function test_a_domain_that_is_not_active_or_has_an_open_change_is_refused(): void
    {
        $this->hosting();
        $rule = $this->rule(null, '@spam.example');

        // One change at a time.
        $this->catchAll('info')->assertAccepted();
        $this->addRules(['news@shop.example'])->assertUnprocessable()->assertJsonValidationErrors(['mailDomainId' => 'A change of this mail domain is in progress. Wait until it is complete.']);
        $this->deleteJson("/api/v1/mail/sender-rules/{$rule->id}")->assertUnprocessable()->assertJsonValidationErrors('mailDomainId');
        $this->catchAll('hello')->assertUnprocessable()->assertJsonValidationErrors('mailDomainId');
        AgentJob::query()->update(['state' => JobState::Succeeded->value]);

        foreach ([MailDomain::PENDING => 'The panel adds this mail domain. Wait until it is complete.', MailDomain::REMOVING => 'The panel removes this mail domain.', MailDomain::FAILED => 'This mail domain is not on the mail server.'] as $status => $message) {
            $this->domain->update(['status' => $status]);
            $this->catchAll(null)->assertUnprocessable()->assertJsonValidationErrors(['mailDomainId' => $message]);
            $this->addRules(['news@shop.example'])->assertUnprocessable()->assertJsonValidationErrors('mailDomainId');
            $this->deleteJson("/api/v1/mail/sender-rules/{$rule->id}")->assertUnprocessable()->assertJsonValidationErrors('mailDomainId');
        }
        // A list does not need an active domain.
        $this->getJson("/api/v1/mail/domains/{$this->domain->id}/sender-rules")->assertOk()->assertJsonCount(1, 'data');

        $this->domain->update(['status' => MailDomain::ACTIVE]);
        $this->customer->forceFill(['suspended' => true])->save();
        $this->catchAll(null)->assertStatus(409);
        $this->addRules(['news@shop.example'])->assertStatus(409);
        // Like the removal of an alias, a suspended customer can remove a rule.
        $this->deleteJson("/api/v1/mail/sender-rules/{$rule->id}")->assertStatus(202);
    }

    public function test_the_demo_agent_fails_a_sender_rule_for_fail(): void
    {
        $this->hosting();
        $job = AgentJob::findOrFail($this->addRules(['@shop.example'])->json('job.id'));
        $this->assertNull(RunDemoJob::failure($job));
        $this->assertSame([], RunDemoJob::result($job));
        foreach (['fail@shop.example', '@fail.example'] as $sender) {
            $job->payload = ['domain' => 'acme.example', 'senderRules' => [['localPart' => '', 'sender' => $sender, 'allow' => false]]];
            $this->assertSame(1, RunDemoJob::failure($job)['step'] ?? null, $sender);
        }
    }
}
