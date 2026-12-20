<?php

namespace Tests\Feature;

use App\Demo\RunDemoJob;
use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Http\Controllers\Api\PlanController;
use App\Models\AgentJob;
use App\Models\Customer;
use App\Models\Mailbox;
use App\Models\MailCluster;
use App\Models\MailDomain;
use App\Models\MailSendCount;
use App\Models\MailServer;
use App\Models\NotificationDelivery;
use App\Models\Plan;
use App\Models\Server;
use App\Models\UsageAlert;
use App\Plans\Features\MailDomainSendsPerHour;
use App\Plans\Features\MailSendsPerHour;
use App\Plans\ResellerPlanFit;
use App\Services\JobDispatcher;
use App\Services\JobOutcome;
use App\Services\MailLimits;
use App\Services\UsageRecorder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * The sending limits of the outgoing mail: the limits of the plans and of the server, the
 * SetMailLimits job, the counts of the reports of the agent, the API answers and the alerts.
 */
class MailLimitsTest extends TestCase
{
    private Customer $customer;

    private Server $host;

    private MailDomain $domain;

    private Mailbox $info;

    /**
     * A customer with the mail domain acme.example and the mailbox info@ on a mail server. The
     * plan allows 10 emails each hour from a mailbox and 20 from the domain.
     */
    private function hosting(array $features = ['mail_sends_per_hour' => 10, 'mail_domain_sends_per_hour' => 20]): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-06 10:20:00', 'UTC'));
        $this->customer = $this->customer($this->plan(['features' => $features, 'mail_storage_bytes' => 10 * 1024 ** 3]));
        $this->host = $this->mailServer('mail-a', 'cfa_mail');
        $this->domain = $this->mailDomain('acme.example');
        $this->info = $this->mailbox($this->domain, 'info');
    }

    private function mailServer(string $name, string $token, array $attributes = []): Server
    {
        return $this->server($attributes + [
            'name' => $name, 'roles' => ['email'], 'mail_hostname' => "{$name}.host.example", 'mail_status' => 'running',
            'agent_token_hash' => hash('sha256', $token), 'local' => true, 'certificate_fingerprint' => self::LOCAL_FINGERPRINT,
        ]);
    }

    private function mailDomain(string $name, ?Customer $customer = null, ?Server $server = null, string $status = MailDomain::ACTIVE): MailDomain
    {
        return MailDomain::create(['customer_id' => ($customer ?? $this->customer)->id, 'server_id' => ($server ?? $this->host)->id, 'name' => $name, 'status' => $status, 'records' => []]);
    }

    private function mailbox(MailDomain $domain, string $localPart): Mailbox
    {
        return Mailbox::create(['customer_id' => $domain->customer_id, 'mail_domain_id' => $domain->id, 'local_part' => $localPart, 'quota_bytes' => 1024 ** 3, 'status' => MailDomain::ACTIVE]);
    }

    /** @return Collection<int, AgentJob> */
    private function limitJobs(): Collection
    {
        return AgentJob::where('action', AgentAction::SetMailLimits->value)->orderBy('created_at')->orderBy('id')->get();
    }

    private function finish(AgentJob $job, JobState $state = JobState::Succeeded): AgentJob
    {
        app(JobOutcome::class)->finish($job, $state, $state === JobState::Failed ? 'failed' : null);

        return $job->fresh();
    }

    /**
     * A mail report of an agent with the counts of the senders: address => [sent, refused by
     * the limit of the mailbox, refused by the limit of the domain] in the current hour, or
     * address => [hour => [...]]. The refusals of the domain are 0 when the list does not have
     * them.
     */
    private function report(string $token, array $senders, ?array $mailboxes = null): TestResponse
    {
        $hour = now()->utc()->startOfHour()->toIso8601String();
        $list = [];
        foreach ($senders as $address => $counts) {
            foreach (is_array($counts[0] ?? null) || is_string(array_key_first($counts)) ? $counts : [$hour => $counts] as $at => $values) {
                [$sent, $refusedMailbox, $refusedDomain] = [...$values, 0];
                $list[] = ['address' => $address, 'hour' => $at, 'sent' => $sent, 'refusedMailbox' => $refusedMailbox, 'refusedDomain' => $refusedDomain];
            }
        }
        $mail = ['state' => 'running', 'senders' => $list] + ($mailboxes === null ? [] : ['mailboxes' => $mailboxes]);

        return $this->asLocalAgent($token)->postJson('/api/agent/v1/report', ['agentVersion' => '0.1.0', 'mail' => $mail])->assertOk();
    }

    private function sendCount(string $address, ?Server $server = null): ?MailSendCount
    {
        return MailSendCount::where('server_id', ($server ?? $this->host)->id)->where('address', $address)->where('hour_at', now()->utc()->startOfHour())->first();
    }

    /** @return list<int> sent, refused by the limit of the mailbox, refused by the limit of the domain */
    private function counts(string $address): array
    {
        $count = $this->sendCount($address);

        return [$count->sent, $count->refused_mailbox, $count->refused_domain];
    }

    public function test_the_plan_gives_the_limits_of_a_mailbox_and_of_a_mail_domain(): void
    {
        $this->actingWith($this->user());
        $features = collect($this->getJson('/api/v1/plan-features')->assertOk()->json('data'))->keyBy('key');
        $this->assertSame(['key' => 'mail_domain_sends_per_hour', 'kind' => 'limit', 'label' => 'Emails each hour from a mail domain', 'description' => 'Each recipient counts as one email. 0: no limit.', 'default' => 0, 'unit' => 'count', 'max' => 1000000], $features['mail_domain_sends_per_hour']);
        $this->assertSame('Emails each hour from a mailbox', $features['mail_sends_per_hour']['label']);

        // The smallest limit more than 0 of the plan of the customer and of the plans of the
        // resellers above it. 0 is no limit.
        $top = $this->customer($this->plan(['name' => 'Top', 'features' => ['mail_sends_per_hour' => 50, 'mail_domain_sends_per_hour' => 0]]), ['role' => 'reseller', 'email' => 'top@example.net']);
        $reseller = $this->customer($this->plan(['name' => 'Middle', 'features' => ['mail_sends_per_hour' => 0, 'mail_domain_sends_per_hour' => 300]]), ['role' => 'reseller', 'email' => 'middle@example.net', 'reseller_id' => $top->id]);
        $customer = $this->customer($this->plan(['name' => 'Small', 'features' => ['mail_sends_per_hour' => 80]]), ['reseller_id' => $reseller->id]);
        $alone = $this->customer($this->plan(['name' => 'Alone']), ['email' => 'alone@example.net']);
        $this->assertSame([50, 300], [MailSendsPerHour::limitOf($customer), MailDomainSendsPerHour::limitOf($customer)]);
        $this->assertSame([0, 0], [MailSendsPerHour::limitOf($alone), MailDomainSendsPerHour::limitOf($alone)]);
        $this->assertSame(0, MailSendsPerHour::limitOf(null));
        $this->assertSame([
            $customer->id => ['mailbox' => 50, 'domain' => 300],
            $alone->id => ['mailbox' => 0, 'domain' => 0],
            $reseller->id => ['mailbox' => 50, 'domain' => 300],
        ], MailLimits::customerLimits([$customer->id, $alone->id, $reseller->id, $customer->id]));
    }

    public function test_a_plan_of_a_reseller_needs_a_sending_limit_when_the_plan_of_the_reseller_has_one(): void
    {
        $limited = $this->customer($this->plan(['name' => 'Agency', 'features' => ['mail_sends_per_hour' => 100]]), ['role' => 'reseller', 'email' => 'agency@example.net']);
        $open = $this->customer($this->plan(['name' => 'Open']), ['role' => 'reseller', 'email' => 'open@example.net']);
        $errors = function (Customer $reseller, array $features): array {
            try {
                ResellerPlanFit::check(new Plan(['name' => 'Made', 'reseller_id' => $reseller->id, 'websites' => 10, 'mailboxes' => 10, 'databases' => 10,
                    'php_extensions' => ['opcache'], 'limits' => ['vcpus' => 2, 'memoryBytes' => 2 * 1024 ** 3, 'diskBytes' => 20 * 1024 ** 3, 'diskIoBytesPerSecond' => 50 * 1024 ** 2, 'processes' => 100], 'features' => $features]));
            } catch (ValidationException $e) {
                return array_keys($e->errors());
            }

            return [];
        };
        // The reseller with no limit can give any limit.
        $this->assertSame([], $errors($open, ['mail_sends_per_hour' => 500]));
        $this->assertSame([], $errors($limited, ['mail_sends_per_hour' => 100]));
        $this->assertSame(['features.mail_sends_per_hour'], $errors($limited, ['mail_sends_per_hour' => 101]));
        // 0 is no limit, which is more than the limit of the reseller.
        $this->assertSame(['features.mail_sends_per_hour'], $errors($limited, ['mail_sends_per_hour' => 0]));
    }

    public function test_a_mail_server_with_no_limits_gets_no_job(): void
    {
        $this->hosting([]);
        // The panel did not apply limits to the mail server, and it must have none.
        $this->assertSame(['serverPerHour' => 0, 'domains' => []], MailLimits::desired($this->host));
        $this->assertNull($this->host->mail_limits_hash);
        $this->assertNull(app(MailLimits::class)->sync($this->host));
        $this->report('cfa_mail', ['info@acme.example' => [3, 0]]);
        // A new active domain does not send a job either.
        $pending = $this->mailDomain('new.example', status: MailDomain::PENDING);
        $job = app(JobDispatcher::class)->dispatch($this->host, AgentAction::SetMailDomain, ['mailDomainId' => $pending->id, 'domain' => 'new.example'], 'Add new.example');
        $this->finish($job);
        $this->assertSame(MailDomain::ACTIVE, $pending->fresh()->status);
        $this->assertCount(0, $this->limitJobs());
    }

    public function test_the_panel_sends_all_the_limits_of_the_mail_server_in_one_job(): void
    {
        $this->hosting();
        $other = $this->customer($this->plan(['name' => 'Other', 'features' => ['mail_sends_per_hour' => 5]]), ['email' => 'other@example.net']);
        $this->mailDomain('Beta.example', $other);
        $this->mailDomain('zeta.example', $this->customer($this->plan(['name' => 'None']), ['email' => 'none@example.net']));
        $this->mailDomain('pending.example', status: MailDomain::PENDING);
        $this->host->update(['mail_settings' => ['sendsPerHour' => 500]]);

        $job = app(MailLimits::class)->sync($this->host);
        $desired = ['serverPerHour' => 500, 'domains' => [
            ['domain' => 'acme.example', 'mailboxPerHour' => 10, 'domainPerHour' => 20],
            ['domain' => 'beta.example', 'mailboxPerHour' => 5, 'domainPerHour' => 0],
        ]];
        $this->assertSame($desired + ['limitsHash' => hash('sha256', json_encode($desired))], $job->payload);
        $this->assertSame(['Set sending limits'], $job->steps);
        $this->assertSame("Set the sending limits of {$this->host->name}", $job->title);
        $this->assertNull($job->import_id);
        // One job at a time.
        $this->assertNull(app(MailLimits::class)->sync($this->host));
        $this->report('cfa_mail', []);
        $this->assertCount(1, $this->limitJobs());

        // The mail server has the limits: the panel sends nothing more.
        $this->finish($job);
        $this->assertSame($job->payload['limitsHash'], $this->host->fresh()->mail_limits_hash);
        $this->report('cfa_mail', []);
        $this->assertCount(1, $this->limitJobs());

        // A job that an import makes for a change gets no import.
        $this->host->update(['mail_settings' => ['sendsPerHour' => 0]]);
        $job = JobDispatcher::forImport((string) Str::ulid(), fn () => app(MailLimits::class)->sync($this->host->fresh()));
        $this->assertNull($job->import_id);
        $this->assertSame(0, $job->payload['serverPerHour']);
    }

    public function test_a_failed_job_waits_before_the_panel_sends_the_same_limits_again(): void
    {
        $this->hosting();
        $limits = app(MailLimits::class);
        $first = $limits->sync($this->host);
        // JobOutcome calls sync after the failure. The same limits wait 15 minutes.
        $this->finish($first, JobState::Failed);
        $this->assertCount(1, $this->limitJobs());
        $this->travel(MailLimits::RETRY_MINUTES - 1)->minutes();
        $this->assertNull($limits->sync($this->host));
        $this->travel(2)->minutes();
        $second = $limits->sync($this->host);
        $this->assertSame($first->payload, $second->payload);
        // Then 30 minutes.
        $this->finish($second, JobState::Failed);
        $this->travel(2 * MailLimits::RETRY_MINUTES - 1)->minutes();
        $this->assertNull($limits->sync($this->host));
        // New limits go out at once.
        $this->host->update(['mail_settings' => ['sendsPerHour' => 40]]);
        $third = $limits->sync($this->host->fresh());
        $this->assertSame(40, $third->payload['serverPerHour']);
        $this->finish($third);
        $this->assertSame($third->payload['limitsHash'], $this->host->fresh()->mail_limits_hash);
    }

    public function test_a_failed_job_makes_the_limits_of_the_mail_server_unknown(): void
    {
        $this->hosting();
        $limits = app(MailLimits::class);
        $first = $this->finish($limits->sync($this->host));
        $applied = $first->payload['limitsHash'];
        $this->assertSame($applied, $this->host->fresh()->mail_limits_hash);

        // A job with new limits fails. The agent possibly applied a part of them.
        $this->host->update(['mail_settings' => ['sendsPerHour' => 40]]);
        $this->finish($limits->sync($this->host->fresh()), JobState::Failed);
        $this->assertSame(MailLimits::UNKNOWN, $this->host->fresh()->mail_limits_hash);
        $this->assertCount(2, $this->limitJobs());

        // The limits from before the failed job go out again at once.
        $this->host->update(['mail_settings' => ['sendsPerHour' => 0]]);
        $revert = $limits->sync($this->host->fresh());
        $this->assertSame($first->payload, $revert->payload);
        $this->finish($revert);
        $this->assertSame($applied, $this->host->fresh()->mail_limits_hash);
        $this->assertNull($limits->sync($this->host->fresh()));
    }

    public function test_a_failed_removal_of_a_mail_domain_sends_also_no_limits(): void
    {
        $this->hosting([]);
        $removing = $this->mailDomain('old.example', status: MailDomain::REMOVING);
        $delete = app(JobDispatcher::class)->dispatch($this->host, AgentAction::DeleteMailDomain, ['mailDomainId' => $removing->id, 'domain' => 'old.example', 'previousStatus' => MailDomain::ACTIVE], 'Remove old.example');
        $this->finish($delete, JobState::Failed);

        // The agent possibly removed a part of the limits on the mail server. The mail server
        // must have no limits, and the panel sends that state.
        $job = $this->limitJobs()->sole();
        $empty = ['serverPerHour' => 0, 'domains' => []];
        $this->assertSame($empty + ['limitsHash' => MailLimits::hash($empty)], $job->payload);
        $this->finish($job);
        $this->assertSame(MailLimits::hash($empty), $this->host->fresh()->mail_limits_hash);
        $this->report('cfa_mail', []);
        $this->assertCount(1, $this->limitJobs());
    }

    public function test_the_results_of_mail_jobs_send_the_limits_again(): void
    {
        $this->hosting();
        $jobs = app(JobDispatcher::class);
        // A new active domain.
        $pending = $this->mailDomain('new.example', status: MailDomain::PENDING);
        $this->finish($jobs->dispatch($this->host, AgentAction::SetMailDomain, ['mailDomainId' => $pending->id, 'domain' => 'new.example'], 'Add new.example'));
        $job = $this->limitJobs()->sole();
        $this->assertSame(['acme.example', 'new.example'], array_column($job->payload['domains'], 'domain'));
        $this->finish($job);

        // A removal that failed: the agent removed the limits of the domain first.
        $pending->update(['status' => MailDomain::REMOVING]);
        $this->finish($jobs->dispatch($this->host, AgentAction::DeleteMailDomain, ['mailDomainId' => $pending->id, 'domain' => 'new.example', 'previousStatus' => MailDomain::ACTIVE], 'Remove new.example'), JobState::Failed);
        $this->assertSame(MailDomain::ACTIVE, $pending->fresh()->status);
        $this->assertSame(MailLimits::UNKNOWN, $this->host->fresh()->mail_limits_hash);
        $this->assertCount(2, $this->limitJobs());
        $this->assertSame($job->payload, $this->limitJobs()->last()->payload);
        $this->finish($this->limitJobs()->last());

        // A removal that succeeded.
        $pending->refresh()->update(['status' => MailDomain::REMOVING]);
        $this->finish($jobs->dispatch($this->host, AgentAction::DeleteMailDomain, ['mailDomainId' => $pending->id, 'domain' => 'new.example'], 'Remove new.example'));
        $this->assertSame(['acme.example'], array_column($this->limitJobs()->last()->payload['domains'], 'domain'));
        $this->finish($this->limitJobs()->last());

        // A mail server that starts again has no limits.
        $this->host->update(['mail_status' => 'starting']);
        $this->finish($jobs->dispatch($this->host, AgentAction::SetMailServer, ['hostname' => $this->host->mail_hostname], 'Start mail server'));
        $this->assertCount(4, $this->limitJobs());
        $this->assertSame(JobState::Queued, $this->limitJobs()->last()->state);
        $this->finish($this->limitJobs()->last());

        // A mail server with no limits that starts again needs no job.
        $this->customer->plan->update(['features' => []]);
        $this->finish(app(MailLimits::class)->sync($this->host->fresh()));
        $this->host->update(['mail_status' => 'starting']);
        $this->finish($jobs->dispatch($this->host, AgentAction::SetMailServer, ['hostname' => $this->host->mail_hostname], 'Start mail server'));
        $this->assertNull($this->host->fresh()->mail_limits_hash);
        $this->assertCount(5, $this->limitJobs());

        // A mail server that the panel sets up again keeps the limits that it had. The panel
        // does not know them, so it sends the state once, also when the state has no limits.
        $this->host->update(['mail_status' => 'starting', 'mail_limits_hash' => hash('sha256', 'old limits')]);
        $this->finish($jobs->dispatch($this->host, AgentAction::SetMailServer, ['hostname' => $this->host->mail_hostname, 'previous' => ['hostname' => $this->host->mail_hostname, 'status' => 'failed']], 'Set up email'));
        $this->assertCount(6, $this->limitJobs());
        $this->assertSame(['serverPerHour' => 0, 'domains' => []], array_intersect_key($this->limitJobs()->last()->payload, ['serverPerHour' => 0, 'domains' => []]));
        $this->finish($this->limitJobs()->last());
        $this->assertNull(app(MailLimits::class)->sync($this->host->fresh()));
        $this->assertCount(6, $this->limitJobs());
    }

    public function test_a_mail_cluster_gets_one_job_for_all_its_members(): void
    {
        $this->hosting();
        $cluster = MailCluster::create(['name' => 'eu', 'hostname' => 'mx.example.net', 'status' => MailCluster::SETTING_UP, 'phase' => 'rest', 'network' => '10.77.16', 'secrets' => []]);
        $this->host->update(['mail_cluster_id' => $cluster->id, 'mail_cluster_member' => ['id' => 1]]);
        $member = $this->mailServer('mail-b', 'cfa_b', ['mail_cluster_id' => $cluster->id, 'mail_cluster_member' => ['id' => 2], 'mail_settings' => ['sendsPerHour' => 9]]);
        $this->mailDomain('beta.example', server: $member);
        // The panel waits until the cluster is ready.
        $this->assertNull(app(MailLimits::class)->sync($member));

        $cluster->update(['status' => MailCluster::RUNNING]);
        $job = app(MailLimits::class)->sync($member);
        // A member has no mail settings, so the cluster has no limit of the server.
        $this->assertSame(0, $job->payload['serverPerHour']);
        $this->assertSame(['acme.example', 'beta.example'], array_column($job->payload['domains'], 'domain'));
        $this->assertSame("Set the sending limits of mail cluster {$cluster->name}", $job->title);
        $this->assertNull(app(MailLimits::class)->sync($this->host));
        $this->finish($job);
        $this->assertSame($job->payload['limitsHash'], $cluster->fresh()->mail_limits_hash);
        $this->assertNull($this->host->fresh()->mail_limits_hash);
        $this->assertNull(app(MailLimits::class)->sync($this->host->fresh()));
        $this->assertCount(1, $this->limitJobs());

        // The members keep the limits in the store of the cluster, so a member that starts
        // again does not change them.
        $this->finish(app(JobDispatcher::class)->dispatch($member, AgentAction::SetMailServer, ['hostname' => $member->mail_hostname], 'Start mail server'));
        $this->assertSame($job->payload['limitsHash'], $cluster->fresh()->mail_limits_hash);
        $this->assertCount(1, $this->limitJobs());
    }

    public function test_a_mail_server_gets_at_most_100_values_of_each_kind_of_limit(): void
    {
        $domains = fn (array $values) => array_map(fn (int $i, int $value) => ['domain' => "d{$i}.example", 'mailboxPerHour' => $value, 'domainPerHour' => 0], array_keys($values), $values);
        $kept = fn (array $values) => array_column(MailLimits::capTiers($domains($values)), 'mailboxPerHour');

        // 100 values or fewer do not change.
        $values = range(1, MailLimits::MAX_TIERS);
        $this->assertSame([...$values, 0], $kept([...$values, 0]));

        // 101 values: 20 and 50 have more domains. Of the other values, the smaller values stay,
        // and the domain of the largest value, 1000, goes down to 100.
        $values = [...range(1, 100), 1000, 20, 50, 50, 0];
        $this->assertSame([...range(1, 100), 100, 20, 50, 50, 0], $kept($values));

        // Of the values with the same number of domains, the smaller values stay. The smallest
        // value stays also when it has the fewest domains.
        $values = [5, ...array_merge(...array_map(fn (int $v) => [$v, $v], range(10, 110)))];
        $result = $kept($values);
        $this->assertSame(5, $result[0]);
        $this->assertCount(MailLimits::MAX_TIERS, array_unique($result));
        $this->assertSame([108, 108, 108, 108], array_slice($result, -4));
        $this->assertSame(range(10, 108), array_values(array_unique(array_slice($result, 1))));
        // A limit never becomes larger.
        foreach ($result as $i => $value) {
            $this->assertLessThanOrEqual($values[$i], $value);
        }

        // The limits of the domains of a mail server, with a value for each customer.
        $this->hosting(['mail_domain_sends_per_hour' => 7]);
        for ($i = 0; $i < MailLimits::MAX_TIERS; $i++) {
            $customer = $this->customer($this->plan(['name' => "Plan {$i}", 'features' => ['mail_domain_sends_per_hour' => 1000 + $i]]), ['email' => "c{$i}@example.net"]);
            $this->mailDomain("c{$i}.example", $customer);
        }
        $desired = MailLimits::desired($this->host);
        $this->assertCount(MailLimits::MAX_TIERS, array_unique(array_column($desired['domains'], 'domainPerHour')));
        $this->assertSame(7, $desired['domains'][0]['domainPerHour']);
        $this->assertSame(1098, collect($desired['domains'])->firstWhere('domain', 'c99.example')['domainPerHour']);
        // The API shows the value of the plan.
        $this->assertSame(1099, MailLimits::forMailDomains([MailDomain::where('name', 'c99.example')->sole()])[MailDomain::where('name', 'c99.example')->value('id')]['limitPerHour']);
    }

    public function test_a_change_of_only_the_sending_limit_of_the_server_sends_no_mail_settings_job(): void
    {
        $this->hosting([]);
        $this->actingWith($this->user());
        $url = "/api/v1/servers/{$this->host->id}/mail/settings";
        $settings = ['spamFilter' => true, 'spamScore' => 5, 'virusScan' => false];
        $this->putJson($url, $settings + ['sendsPerHour' => -1])->assertJsonValidationErrors('sendsPerHour');
        $this->putJson($url, $settings + ['sendsPerHour' => 1000001])->assertJsonValidationErrors('sendsPerHour');

        $this->putJson($url, $settings + ['sendsPerHour' => 300])->assertOk()
            ->assertJsonPath('job', null)->assertJsonPath('server.mail.settings.sendsPerHour', 300);
        $this->assertSame(0, AgentJob::where('action', AgentAction::SetMailSettings->value)->count());
        $this->assertSame(300, $this->limitJobs()->sole()->payload['serverPerHour']);

        // A change of other settings sends SetMailSettings, with no sending limit in it.
        $job = AgentJob::findOrFail($this->putJson($url, [...$settings, 'spamScore' => 7, 'sendsPerHour' => 300])->assertAccepted()->json('job.id'));
        $this->assertSame(AgentAction::SetMailSettings, $job->action);
        $this->assertArrayNotHasKey('sendsPerHour', $job->payload);
        // While it is open, the sending limit can change, and other settings cannot.
        $this->putJson($url, [...$settings, 'spamScore' => 7, 'sendsPerHour' => 0])->assertOk()->assertJsonPath('job', null);
        $this->putJson($url, [...$settings, 'spamScore' => 8, 'sendsPerHour' => 0])->assertJsonValidationErrors('spamFilter');
        // A failed job keeps the new sending limit.
        $this->finish($job, JobState::Failed);
        $this->getJson("/api/v1/servers/{$this->host->id}")->assertJsonPath('mail.settings.spamScore', 5)->assertJsonPath('mail.settings.sendsPerHour', 0);
        // The SetMailLimits job with 300 is open still. The report sends 0 when it ends.
        $this->finish($this->limitJobs()->sole());
        $this->assertCount(2, $this->limitJobs());
        $empty = ['serverPerHour' => 0, 'domains' => []];
        $this->assertSame($empty + ['limitsHash' => MailLimits::hash($empty)], $this->limitJobs()->last()->payload);
        $this->finish($this->limitJobs()->last());
        $this->assertSame(MailLimits::hash($empty), $this->host->fresh()->mail_limits_hash);
        $this->report('cfa_mail', []);
        $this->assertCount(2, $this->limitJobs());
    }

    public function test_a_change_of_a_plan_sends_the_limits_to_the_mail_servers_of_its_customers(): void
    {
        $this->hosting([]);
        $this->actingWith($this->user());
        $agency = $this->plan(['name' => 'Agency']);
        $reseller = $this->customer($agency, ['role' => 'reseller', 'email' => 'agency@example.net']);
        $small = $this->plan(['name' => 'Small', 'features' => ['mail_sends_per_hour' => 30], 'mail_storage_bytes' => 10 * 1024 ** 3]);
        $below = $this->customer($small, ['email' => 'below@example.net', 'reseller_id' => $reseller->id]);
        $second = $this->mailServer('mail-b', 'cfa_b');
        $this->mailDomain('below.example', $below, $second);
        $this->customer->update(['plan_id' => $agency->id]);

        // A change of other values sends nothing.
        $this->patchJson("/api/v1/plans/{$agency->id}", [...PlanController::present($agency->refresh()), 'name' => 'Agency 2'])->assertOk();
        $this->assertCount(0, $this->limitJobs());

        $this->patchJson("/api/v1/plans/{$agency->id}", [...PlanController::present($agency->refresh()), 'features' => ['mail_sends_per_hour' => 20]])->assertOk();
        $jobs = $this->limitJobs()->keyBy('server_id');
        $this->assertSame([['domain' => 'acme.example', 'mailboxPerHour' => 20, 'domainPerHour' => 0]], $jobs[$this->host->id]->payload['domains']);
        $this->assertSame([['domain' => 'below.example', 'mailboxPerHour' => 20, 'domainPerHour' => 0]], $jobs[$second->id]->payload['domains']);
        $jobs->each(fn (AgentJob $job) => $this->finish($job));

        // A new plan of a customer.
        $this->patchJson("/api/v1/customers/{$this->customer->id}", ['planId' => $small->id])->assertOk();
        $this->assertSame([['domain' => 'acme.example', 'mailboxPerHour' => 30, 'domainPerHour' => 0]], $this->limitJobs()->last()->payload['domains']);
        $this->assertCount(3, $this->limitJobs());
    }

    public function test_the_report_records_the_emails_of_the_mailboxes(): void
    {
        $this->hosting();
        $this->mailbox($this->domain, 'sales');
        $previous = now()->utc()->startOfHour()->subHour()->toIso8601String();
        $old = now()->utc()->startOfHour()->subHours(2)->toIso8601String();
        // A report with no mailboxes records the counts too.
        $this->report('cfa_mail', [
            'info@acme.example' => [now()->utc()->startOfHour()->toIso8601String() => [3, 1, 2], $previous => [7, 0], $old => [9, 0]],
            // Not a mailbox of the server: an alias, or an address of a different server.
            'hello@acme.example' => [4, 0],
            'someone@else.example' => [5, 0],
        ]);
        $this->assertSame([3, 1, 2], $this->counts('info@acme.example'));
        $this->assertSame(7, MailSendCount::where('address', 'info@acme.example')->where('hour_at', now()->utc()->startOfHour()->subHour())->value('sent'));
        $this->assertSame(2, MailSendCount::count());

        // The counts of an hour only grow: a report after a start of the agent can have a part.
        $this->report('cfa_mail', ['info@acme.example' => [2, 0], 'sales@acme.example' => [1, 0]], [['address' => 'info@acme.example', 'usedBytes' => 10]]);
        $this->assertSame([3, 1, 2], $this->counts('info@acme.example'));
        // The panel keeps the larger value of each count.
        $this->report('cfa_mail', ['info@acme.example' => [6, 2, 0]]);
        $this->assertSame([6, 2, 2], $this->counts('info@acme.example'));
        $this->assertSame(1, $this->sendCount('sales@acme.example')->sent);

        // A member of a mail cluster sends mail for the domains of the other members.
        $cluster = MailCluster::create(['name' => 'eu', 'hostname' => 'mx.example.net', 'status' => MailCluster::RUNNING, 'phase' => 'done', 'network' => '10.77.16', 'secrets' => []]);
        $this->host->update(['mail_cluster_id' => $cluster->id]);
        $member = $this->mailServer('mail-b', 'cfa_b', ['mail_cluster_id' => $cluster->id]);
        $this->report('cfa_b', ['info@acme.example' => [4, 0]]);
        $this->assertSame(4, $this->sendCount('info@acme.example', $member)->sent);
        $this->assertSame(['sentThisHour' => 10, 'limitPerHour' => 10], MailLimits::present(MailLimits::forMailboxes([$this->info->load('domain')])[$this->info->id]));
    }

    public function test_the_report_writes_many_counts_in_parts(): void
    {
        $this->hosting();
        $rows = [];
        for ($i = 0; $i < 1203; $i++) {
            $rows[] = ['id' => (string) Str::ulid(), 'customer_id' => $this->customer->id, 'mail_domain_id' => $this->domain->id, 'local_part' => "user{$i}", 'quota_bytes' => 1024, 'used_bytes' => 0, 'status' => MailDomain::ACTIVE, 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            Mailbox::insert($chunk);
        }
        $this->report('cfa_mail', collect($rows)->mapWithKeys(fn (array $r) => ["{$r['local_part']}@acme.example" => [1, 0]])->all());
        $this->assertSame(1203, MailSendCount::count());
        $this->assertSame(1203, (int) MailSendCount::sum('sent'));
    }

    public function test_the_mailboxes_and_the_mail_domains_show_their_emails_of_the_hour(): void
    {
        $this->hosting();
        $sales = $this->mailbox($this->domain, 'sales');
        $this->report('cfa_mail', ['info@acme.example' => [4, 0], 'sales@acme.example' => [9, 0]]);
        $this->actingWith($this->user(Role::Owner, $this->customer));

        $mailboxes = collect($this->getJson('/api/v1/mail/mailboxes')->assertOk()->json('data'))->keyBy('address');
        $this->assertSame(['sentThisHour' => 4, 'limitPerHour' => 10], $mailboxes['info@acme.example']['sending']);
        $this->assertSame(['sentThisHour' => 9, 'limitPerHour' => 10], $mailboxes['sales@acme.example']['sending']);
        $this->getJson('/api/v1/mail/domains')->assertOk()->assertJsonPath('data.0.sending', ['sentThisHour' => 13, 'limitPerHour' => 20]);
        $this->getJson("/api/v1/mail/domains/{$this->domain->id}")->assertOk()->assertJsonPath('sending', ['sentThisHour' => 13, 'limitPerHour' => 20]);
        $this->patchJson("/api/v1/mail/mailboxes/{$sales->id}", ['quotaBytes' => 1024 ** 3])->assertOk()->assertJsonPath('mailbox.sending', ['sentThisHour' => 9, 'limitPerHour' => 10]);

        // The next hour starts at 0.
        $this->travel(1)->hours();
        $this->getJson('/api/v1/mail/domains')->assertOk()->assertJsonPath('data.0.sending', ['sentThisHour' => 0, 'limitPerHour' => 20]);
    }

    public function test_the_lists_need_the_same_number_of_queries_for_more_mailboxes(): void
    {
        $this->hosting();
        $this->actingWith($this->user());
        $reseller = $this->customer($this->plan(['name' => 'Agency', 'features' => ['mail_domain_sends_per_hour' => 90]]), ['role' => 'reseller', 'email' => 'agency@example.net']);
        $this->customer->update(['reseller_id' => $reseller->id]);
        $queries = function () {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/v1/mail/mailboxes')->assertOk();
            $this->getJson('/api/v1/mail/domains')->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $before = $queries();
        for ($i = 0; $i < 5; $i++) {
            $customer = $this->customer($this->plan(['name' => "Plan {$i}"]), ['email' => "c{$i}@example.net", 'reseller_id' => $reseller->id]);
            $domain = $this->mailDomain("c{$i}.example", $customer);
            $this->mailbox($domain, 'info');
            $this->mailbox($domain, 'sales');
        }
        $this->assertSame($before, $queries());
        $this->assertSame(90, collect($this->getJson('/api/v1/mail/domains')->json('data'))->firstWhere('name', 'c3.example')['sending']['limitPerHour']);
    }

    public function test_the_counts_come_from_a_grouped_query_of_the_addresses_that_the_panel_needs(): void
    {
        $this->hosting([]);
        $other = $this->customer($this->plan(['name' => 'Other']), ['email' => 'other@example.net']);
        $this->mailbox($this->mailDomain('other.example', $other), 'info');
        $this->report('cfa_mail', ['info@acme.example' => [4, 0], 'info@other.example' => [6, 0]]);
        $queries = function (callable $fn, string $table): Collection {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $fn();
            DB::disableQueryLog();

            return collect(DB::getQueryLog())->filter(fn (array $q) => str_contains($q['query'], "from \"{$table}\""))->values();
        };

        // No domain of the server has a limit: the check reads no mailboxes and no counts.
        $check = fn () => app(MailLimits::class)->checkAlerts($this->host);
        $this->assertCount(0, $queries($check, 'mailboxes'));
        $this->assertCount(0, $queries($check, 'mail_send_counts'));

        // One query for the mailboxes of the domains with a limit, and one grouped query for
        // their counts.
        $this->customer->plan->update(['features' => ['mail_sends_per_hour' => 10]]);
        $this->assertCount(1, $queries($check, 'mailboxes'));
        $counts = $queries($check, 'mail_send_counts');
        $this->assertCount(1, $counts);
        $this->assertStringContainsString('group by', $counts[0]['query']);
        $this->assertContains('info@acme.example', $counts[0]['bindings']);
        $this->assertNotContains('info@other.example', $counts[0]['bindings']);

        // An answer of the API reads only the counts of its mailboxes.
        $this->actingWith($this->user(Role::Owner, $this->customer));
        $counts = $queries(fn () => $this->getJson('/api/v1/mail/mailboxes')->assertOk()->assertJsonPath('data.0.sending', ['sentThisHour' => 4, 'limitPerHour' => 10]), 'mail_send_counts');
        $this->assertCount(1, $counts);
        $this->assertNotContains('info@other.example', $counts[0]['bindings']);
    }

    public function test_the_sending_limits_open_and_close_alerts(): void
    {
        $this->hosting();
        MailServer::create(['host' => 'smtp.example.com', 'port' => 587, 'encryption' => 'starttls', 'from_address' => 'panel@example.com']);
        $owner = $this->user(Role::Owner, $this->customer);
        $sales = $this->mailbox($this->domain, 'sales');
        $emails = fn () => NotificationDelivery::where(['event' => 'usage.alert', 'recipient' => $owner->email])->orderBy('created_at')->orderBy('id')->get();
        $alert = fn (string $type, string $id) => UsageAlert::where(['subject_type' => $type, 'subject_id' => $id, 'resource' => 'sends'])->latest('opened_at')->first();

        // 7 of 10 is not 80%.
        $this->report('cfa_mail', ['info@acme.example' => [7, 0]]);
        $this->assertSame(0, UsageAlert::count());
        $this->report('cfa_mail', ['info@acme.example' => [8, 0]]);
        $info = $alert(UsageAlert::MAILBOX, $this->info->id);
        $this->assertSame([UsageAlert::WARNING, 8.0, 10.0, 80.0, $this->host->id, $this->customer->id], [$info->level, $info->used, $info->limit, $info->percent, $info->server_id, $info->customer_id]);
        $this->assertCount(1, $emails());
        $this->assertStringContainsString('80% of its Hourly sending limit', $emails()->last()->subject);
        $this->assertStringContainsString('8 emails of 10 emails', $emails()->last()->body);
        $this->assertStringContainsString('For: mailbox info@acme.example', $emails()->last()->body);

        // 100%: critical, with one more email. The report of the storage does not close it.
        $this->report('cfa_mail', ['info@acme.example' => [10, 0]], [['address' => 'info@acme.example', 'usedBytes' => 10]]);
        $this->assertSame(UsageAlert::CRITICAL, $info->fresh()->level);
        $this->assertCount(2, $emails());

        // The domain reaches 80%: its alert has the email. The alert of sales@ has no email.
        $this->report('cfa_mail', ['info@acme.example' => [10, 0], 'sales@acme.example' => [8, 0]]);
        $domain = $alert(UsageAlert::MAIL_DOMAIN, $this->domain->id);
        $this->assertSame([UsageAlert::WARNING, 18.0, 90.0], [$domain->level, $domain->used, $domain->percent]);
        $this->assertSame(UsageAlert::WARNING, $alert(UsageAlert::MAILBOX, $sales->id)->level);
        $this->assertCount(3, $emails());
        $this->assertStringContainsString('For: mail domain acme.example', $emails()->last()->body);

        // The next hour: the alerts stay open with the values of the previous hour.
        $this->travel(1)->hours();
        $this->report('cfa_mail', ['info@acme.example' => [1, 0]]);
        $this->assertTrue($info->fresh()->isOpen());
        $this->assertSame([10.0, 100.0], [$info->fresh()->used, $info->fresh()->percent]);
        // A recipient that the limit of the mailbox refused makes the mailbox alert critical.
        // The domain alert does not change, so the users get no email.
        $this->report('cfa_mail', ['sales@acme.example' => [2, 1]]);
        $this->assertSame(UsageAlert::CRITICAL, $alert(UsageAlert::MAILBOX, $sales->id)->level);
        $this->assertSame(UsageAlert::WARNING, $domain->fresh()->level);
        $this->assertCount(3, $emails());
        // A recipient that the limit of the domain refused makes the domain alert critical.
        $this->report('cfa_mail', ['sales@acme.example' => [2, 1, 1]]);
        $this->assertSame(UsageAlert::CRITICAL, $domain->fresh()->level);
        $this->assertCount(4, $emails());

        // When the two hours have no refused recipient and are below 80%, all alerts close.
        $this->travel(1)->hours();
        $this->report('cfa_mail', []);
        $this->assertSame(2, UsageAlert::whereNull('resolved_at')->count());
        $this->travel(1)->hours();
        $this->report('cfa_mail', []);
        $this->assertSame(0, UsageAlert::whereNull('resolved_at')->count());
        $this->assertCount(4, $emails());

        // A limit of 0 closes the alert, and a removed mailbox too. The count of the domain is
        // the sum of the counts of its mailboxes.
        $this->report('cfa_mail', ['info@acme.example' => [17, 0], 'sales@acme.example' => [9, 0]]);
        $this->assertSame(3, UsageAlert::whereNull('resolved_at')->count());
        $sales->delete();
        $this->customer->plan->update(['features' => ['mail_sends_per_hour' => 0, 'mail_domain_sends_per_hour' => 20]]);
        $this->report('cfa_mail', []);
        $this->assertSame([UsageAlert::MAIL_DOMAIN], UsageAlert::whereNull('resolved_at')->pluck('subject_type')->all());
    }

    public function test_each_alert_uses_the_refusals_of_its_own_limit(): void
    {
        $this->hosting(['mail_sends_per_hour' => 10, 'mail_domain_sends_per_hour' => 100]);
        MailServer::create(['host' => 'smtp.example.com', 'port' => 587, 'encryption' => 'starttls', 'from_address' => 'panel@example.com']);
        $owner = $this->user(Role::Owner, $this->customer);
        $sales = $this->mailbox($this->domain, 'sales');
        $support = $this->mailbox($this->domain, 'support');
        $emails = fn () => NotificationDelivery::where(['event' => 'usage.alert', 'recipient' => $owner->email])->orderBy('created_at')->orderBy('id')->get();
        $alert = fn (string $type, string $id) => UsageAlert::where(['subject_type' => $type, 'subject_id' => $id, 'resource' => 'sends'])->first();

        // info@ is at the limit of the mailbox, and the limit refused a recipient. The domain
        // is at 10% with no alert, and the mailbox alert sends its email.
        $this->report('cfa_mail', ['info@acme.example' => [10, 1]]);
        $info = $alert(UsageAlert::MAILBOX, $this->info->id);
        $this->assertSame([UsageAlert::CRITICAL, 100.0], [$info->level, $info->percent]);
        $this->assertNull($alert(UsageAlert::MAIL_DOMAIN, $this->domain->id));
        $this->assertSame(['sentThisHour' => 10, 'limitPerHour' => 100], MailLimits::present(MailLimits::forMailDomains([$this->domain])[$this->domain->id]));
        $this->assertCount(1, $emails());
        $this->assertStringContainsString('For: mailbox info@acme.example', $emails()->last()->body);
        // The email of a sending alert gives the steps for a sending limit.
        $this->assertStringContainsString('a stolen password can send spam', $emails()->last()->body);
        $this->assertStringNotContainsString('A full mailbox', $emails()->last()->body);

        // sales@ sent 2 of 10, with no emails in the previous hour, and the limit of the mailbox
        // refused a recipient: a critical alert at 20%.
        $this->report('cfa_mail', ['sales@acme.example' => [2, 1]]);
        $this->assertSame([UsageAlert::CRITICAL, 20.0], [$alert(UsageAlert::MAILBOX, $sales->id)->level, $alert(UsageAlert::MAILBOX, $sales->id)->percent]);
        $this->assertNull($alert(UsageAlert::MAIL_DOMAIN, $this->domain->id));
        $this->assertCount(2, $emails());

        // The limit of the domain refused a recipient of support@: a critical domain alert at
        // 13%. The mailbox of support@ has no alert.
        $this->report('cfa_mail', ['support@acme.example' => [1, 0, 1]]);
        $domain = $alert(UsageAlert::MAIL_DOMAIN, $this->domain->id);
        $this->assertSame([UsageAlert::CRITICAL, 13.0], [$domain->level, $domain->percent]);
        $this->assertNull($alert(UsageAlert::MAILBOX, $support->id));
        $this->assertCount(3, $emails());
        $this->assertStringContainsString('For: mail domain acme.example', $emails()->last()->body);
    }

    public function test_a_mail_cluster_gives_one_alert_and_one_email_for_a_mailbox(): void
    {
        $this->hosting();
        MailServer::create(['host' => 'smtp.example.com', 'port' => 587, 'encryption' => 'starttls', 'from_address' => 'panel@example.com']);
        $owner = $this->user(Role::Owner, $this->customer);
        $cluster = MailCluster::create(['name' => 'eu', 'hostname' => 'mx.example.net', 'status' => MailCluster::RUNNING, 'phase' => 'done', 'network' => '10.77.16', 'secrets' => []]);
        $this->host->update(['mail_cluster_id' => $cluster->id, 'mail_cluster_member' => ['id' => 1]]);
        $member = $this->mailServer('mail-b', 'cfa_b', ['mail_cluster_id' => $cluster->id, 'mail_cluster_member' => ['id' => 2]]);

        // Each member sends a part of the mail of info@: 5 + 4 of 10.
        $this->report('cfa_b', ['info@acme.example' => [4, 0]]);
        $this->report('cfa_mail', ['info@acme.example' => [5, 0]]);
        $this->report('cfa_b', ['info@acme.example' => [4, 0]]);
        $this->report('cfa_mail', ['info@acme.example' => [5, 0]]);
        $alert = UsageAlert::where('resource', 'sends')->sole();
        $this->assertSame([UsageAlert::MAILBOX, $this->info->id, $this->host->id, 9.0], [$alert->subject_type, $alert->subject_id, $alert->server_id, $alert->used]);
        $this->assertSame(1, NotificationDelivery::where(['event' => 'usage.alert', 'recipient' => $owner->email])->count());
        $this->assertSame(0, UsageAlert::where('server_id', $member->id)->count());
    }

    public function test_the_alert_list_names_a_mail_domain_and_counts_emails(): void
    {
        $this->hosting();
        $this->report('cfa_mail', ['info@acme.example' => [9, 0]]);
        $this->mailbox($this->domain, 'sales');
        $this->report('cfa_mail', ['info@acme.example' => [9, 0], 'sales@acme.example' => [8, 0]]);
        $this->actingWith($this->user(Role::Owner, $this->customer));
        $this->getJson('/api/v1/usage-alerts?subjectType=mail_domain')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.subjectName', 'acme.example')->assertJsonPath('data.0.resource', 'sends')
            ->assertJsonPath('data.0.usedText', '17 emails')->assertJsonPath('data.0.limitText', '20 emails');
        $this->assertSame('1 email', UsageRecorder::amount(new UsageAlert(['subject_type' => UsageAlert::MAILBOX, 'resource' => 'sends']), 1));
        $this->getJson('/api/v1/usage-alerts?subjectType=mail_cluster')->assertJsonValidationErrors('subjectType');
    }

    public function test_the_prune_removes_old_counts_and_closes_the_alerts_of_removed_domains(): void
    {
        $this->hosting();
        $this->report('cfa_mail', ['info@acme.example' => [9, 0]]);
        MailSendCount::create(['server_id' => $this->host->id, 'address' => 'info@acme.example', 'hour_at' => now()->utc()->startOfHour()->subDays(3), 'sent' => 1]);
        $alert = UsageAlert::create(['subject_type' => UsageAlert::MAIL_DOMAIN, 'subject_id' => (string) Str::ulid(), 'customer_id' => $this->customer->id, 'server_id' => $this->host->id,
            'resource' => 'sends', 'level' => UsageAlert::WARNING, 'used' => 18, 'limit' => 20, 'percent' => 90, 'opened_at' => now()]);
        $this->artisan('cloudfactory:prune-usage')->assertSuccessful();
        $this->assertSame(1, MailSendCount::count());
        $this->assertFalse($alert->fresh()->isOpen());
        // The counts go with their server.
        $gone = $this->mailServer('mail-c', 'cfa_c');
        MailSendCount::create(['server_id' => $gone->id, 'address' => 'info@acme.example', 'hour_at' => now()->utc()->startOfHour(), 'sent' => 1]);
        $gone->delete();
        $this->assertSame(0, MailSendCount::where('server_id', $gone->id)->count());
    }

    public function test_the_demo_agent_sets_the_limits(): void
    {
        $this->hosting();
        $job = app(MailLimits::class)->sync($this->host);
        $this->assertNull(RunDemoJob::failure($job));
        $this->assertSame([], RunDemoJob::result($job));
        (new RunDemoJob($job->id))->handle(app(JobOutcome::class));
        $this->assertSame(JobState::Succeeded, $job->fresh()->state);
        $this->assertSame($job->payload['limitsHash'], $this->host->fresh()->mail_limits_hash);
    }
}
