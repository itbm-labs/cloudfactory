<?php

namespace App\Services;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Enums\WebsiteStatus;
use App\Http\Controllers\Api\MailBackupController;
use App\Http\Controllers\Api\PlanController;
use App\Http\Controllers\Api\WebsiteController;
use App\Models\AgentJob;
use App\Models\Customer;
use App\Models\Database;
use App\Models\DatabaseServer;
use App\Models\DatabaseToolLogin;
use App\Models\DatabaseUser;
use App\Models\DeletedMailbox;
use App\Models\DeletedWebsite;
use App\Models\DnsRecord;
use App\Models\DnsZone;
use App\Models\Domain;
use App\Models\GitSource;
use App\Models\ImageScan;
use App\Models\Import;
use App\Models\LogForwarder;
use App\Models\MailAlias;
use App\Models\Mailbox;
use App\Models\MailDomain;
use App\Models\MailSenderRule;
use App\Models\Plan;
use App\Models\Preview;
use App\Models\SecretRef;
use App\Models\StackMember;
use App\Models\StorageBucket;
use App\Models\StorageKey;
use App\Models\TerminalSession;
use App\Models\UsageAlert;
use App\Models\User;
use App\Models\Website;
use App\Models\WebsiteApp;
use App\Models\WebsiteCommand;
use App\Models\WordPressSite;
use App\Plans\PlanAccess;
use App\Plans\PlanFeatures;
use App\Plans\ProviderNames;
use App\Services\Apps\Apps;
use App\Services\Certificates\Certificates;
use App\Services\Dns\Zones;
use App\Services\Projects\Variables;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Gives a website to a different customer: a transfer (docs/installation.md). "Move" is a move to
 * a different server (WebsiteController::move).
 *
 * These go with the website, in one transaction:
 *
 * - the staging copies and the previews of the website;
 * - each database server that only these websites use. It gets a free name and a free port of
 *   the new customer when the new customer uses its name or its port;
 * - the mail domains and the DNS zones with the name of a domain of the website, or with a name
 *   below one, with their mailboxes, aliases and records. No other website of the old customer
 *   can need them.
 *
 * The rows that hang on the website go with it: domains, databases, database users, backups,
 * cron jobs, the Git source, uptime checks, releases and the command log. The website leaves the
 * named networks of the old customer (Website::booted). The websites and the database servers
 * leave the project of the old customer, so the websites lose its shared variables, and they
 * leave its stack. The SFTP keys of the old customer and the SSH shell, its log forwarders, its
 * open usage alerts, the lists of websites of its team members, the access key of a panel-only
 * website, the deleted mailboxes of the mail domains, and the webhook and the deploy key of each
 * Git source go. The certificates, the DNS accounts, the container images, the GitHub accounts,
 * the secret manager accounts, the S3 keys and the buckets stay with the old customer.
 * The records of the website in a DNS zone that stays become records of the old customer.
 *
 * After the transaction, the agents get SetDatabaseServer and SetRuntime with "transfer": the
 * agent writes the address of the new customer into the units, the hosts files and the
 * firewall. A job that fails changes nothing in the panel: the website stays with the new
 * customer, and the job shows the error. The next job of the website or of the database
 * server sends the step again (repeatFailedStep).
 *
 * A request that makes rows for a website, for example a database or a staging copy, calls
 * lockCustomerOf() first. Then it cannot run at the same time as a transfer of the website.
 */
class WebsiteTransfer
{
    /** The agent feature of the jobs of a transfer. */
    public const FEATURE = 'transfers';

    /** The number of the latest jobs of a website or a database server that repeatFailedStep() reads. */
    private const RECENT_JOBS = 5;

    public function __construct(private JobDispatcher $jobs, private Zones $zones, private Certificates $certificates, private LogForwarding $forwarding) {}

    /**
     * Checks a transfer with no locks, so that the before hook gets only a transfer that can
     * succeed. It gives the plan of the request, or null, and what goes with the website.
     *
     * Only an administrator or the direct reseller of the new customer selects a different
     * plan, as for a new website (WebsiteController::canChoosePlan). With no plan, each website
     * and database server keeps its plan when it can (keepablePlans).
     *
     * @return array{0: ?Plan, 1: array<string, mixed>}
     *
     * @throws ValidationException
     */
    public function prepare(User $user, Website $website, Customer $to, ?string $planId): array
    {
        $requested = null;
        if ($planId !== null) {
            $requested = Plan::findOrFail($planId);
            // Only an administrator or the direct reseller of the customer selects a different plan,
            // and only a plan that it can give (WebsiteController::canChoosePlan).
            if (! $user->isAdministrator() && $planId !== $to->plan_id && ! WebsiteController::canChoosePlan($user, $to, $planId)) {
                $message = ProviderNames::planChoiceRefusal($to, 'select', 'website');
                throw ValidationException::withMessages(['planId' => $to->reseller_id === $user->customer_id
                    ? $message
                    : "{$message} Leave out the plan: the website keeps its plan, or gets the plan of {$to->name}."]);
            }
            PlanAccess::refuseOutside($planId, $to->reseller_id, 'planId');
        }

        return [$requested, $this->check($website, $website->customer, $to, $requested, self::keepablePlans($user, $to))];
    }

    /**
     * Runs the transfer: the checks with the locks, the changes and the jobs, in one
     * transaction. The agents get the jobs after the transaction. It gives the website and
     * the jobs, what went with the website, and the old customer that the checks used.
     *
     * @return array{0: Website, 1: list<AgentJob>, 2: array<string, mixed>, 3: Customer}
     *
     * @throws ValidationException
     */
    public function run(User $user, Website $website, Customer $to, ?Plan $requested): array
    {
        return DB::transaction(function () use ($user, $website, $to, $requested) {
            [$from, $to] = self::lock($website->customer, $to);
            // The website can go to a different customer after the first checks.
            self::refuseNewCustomer($website);
            $website = Website::findOrFail($website->id);
            // A move or a change of a website that goes with it waits for the transfer, or the
            // transfer sees it.
            Website::whereIn('id', self::family($website)->pluck('id'))->orderBy('id')->lockForUpdate()->get(['id']);
            $moving = $this->check($website, $from, $to, $requested, self::keepablePlans($user, $to), true);
            self::realignPreviews($moving['websites']);
            $jobs = [];
            $this->releaseRecords($moving, $from);
            $servers = $this->moveDatabaseServers($moving['databaseServers'], $to, $moving['serverPlans']);
            $this->moveRows($moving, $from, $to);
            foreach ($servers as $change) {
                $server = $change['databaseServer'];
                // A job that fails gives back the limits that the agent kept (JobOutcome).
                $jobs[] = $this->jobs->dispatch($server->server, AgentAction::SetDatabaseServer, [
                    'databaseServer' => $server->forAgent(),
                    'transfer' => true,
                    ...($change['previousLimits'] !== null ? ['previous' => ['limits' => $change['previousLimits']]] : []),
                ], "Give database server {$server->name} to {$to->name}", databaseServer: $server);
            }
            foreach ($moving['websites'] as $each) {
                $jobs = [...$jobs, ...$this->moveWebsite($each, $to, $moving['plans'][$each->id])];
            }
            foreach ($moving['zones'] as $zone) {
                if (Zones::writeNameServers($zone)) {
                    $jobs = [...$jobs, ...$this->zones->changed($zone, "Update the name servers of DNS zone {$zone->name}")];
                }
            }
            foreach ($moving['websites']->filter(fn (Website $w) => $w->isPublic()) as $each) {
                foreach ($each->domains as $domain) {
                    $this->zones->websiteDomainAdded($each, $domain->name);
                }
            }
            // The domains of the websites now use the certificates of the new customer.
            foreach ($moving['websites']->pluck('server')->unique('id') as $server) {
                $this->certificates->serverChanged($server, $from->id);
                $this->certificates->serverChanged($server, $to->id);
            }

            return [$website->fresh(['image', 'domains', 'server', 'customer']), $jobs, [
                'websites' => $moving['websites']->pluck('name')->values()->all(),
                'databaseServers' => array_map(fn (array $c) => [
                    'id' => $c['databaseServer']->id,
                    'name' => $c['databaseServer']->name,
                    'port' => $c['databaseServer']->port,
                    'previousName' => $c['previousName'],
                    'previousPort' => $c['previousPort'],
                ], $servers),
                'mailDomains' => $moving['mailDomains']->pluck('name')->values()->all(),
                'dnsZones' => $moving['zones']->pluck('name')->values()->all(),
            ], $from];
        });
    }

    /**
     * Locks the rows of the customer of a website and of the resellers above it, as a transfer
     * does (Customer::lockForLimits). A request that makes rows for the website calls this
     * first in its transaction. It refuses a website that went to a different customer after
     * the request read it. Gives the customer.
     *
     * @throws ValidationException
     */
    public static function lockCustomerOf(Website $website, string $field = 'website'): Customer
    {
        $customer = Customer::lockForLimits($website->customer_id);
        self::refuseNewCustomer($website, $field);

        return $customer;
    }

    /**
     * Refuses a change of a website that went to a different customer after the request read
     * it. The row of the website stays locked until the transaction ends.
     *
     * @throws ValidationException
     */
    public static function refuseNewCustomer(Website $website, string $field = 'website'): void
    {
        if (Website::whereKey($website->id)->lockForUpdate()->value('customer_id') !== $website->customer_id) {
            throw ValidationException::withMessages([$field => 'The website went to a different customer. Reload the page and try again.']);
        }
    }

    /**
     * The first step of a transfer job gives the website or the database server to the new
     * customer on the server. When the latest transfer job of the website or the database
     * server failed, the next SetRuntime or SetDatabaseServer sends that step again with
     * "transfer". The step changes nothing when the agent has the new customer already.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function repeatFailedStep(AgentAction $action, array $payload, ?Website $website, ?DatabaseServer $server): array
    {
        [$column, $id] = match (true) {
            $action === AgentAction::SetRuntime && $website !== null => ['website_id', $website->id],
            $action === AgentAction::SetDatabaseServer && $server !== null && empty($payload['create']) => ['database_server_id', $server->id],
            default => [null, null],
        };
        if ($column === null || array_key_exists('transfer', $payload)) {
            return $payload;
        }
        // The payload is encrypted, so the panel reads the latest jobs.
        $last = AgentJob::where($column, $id)->where('action', $action->value)->latest('id')->limit(self::RECENT_JOBS)->get(['state', 'payload'])
            ->first(fn (AgentJob $job) => ! empty($job->payload['transfer']));

        return $last?->state === JobState::Failed ? $payload + ['transfer' => true] : $payload;
    }

    /**
     * The website, its staging copies and its previews, at all depths. The website is first.
     *
     * @return Collection<int, Website>
     */
    public static function family(Website $website): Collection
    {
        $ids = [$website->id];
        for ($new = $ids; $new !== [];) {
            $new = Website::whereIn('staging_of', $new)->pluck('id')
                ->concat(Preview::whereIn('website_id', $new)->whereNotNull('preview_website_id')->pluck('preview_website_id'))
                ->unique()->diff($ids)->values()->all();
            $ids = [...$ids, ...$new];
        }

        return Website::with(['customer', 'plan', 'server', 'image', 'domains'])->whereIn('id', $ids)->where('customer_id', $website->customer_id)->get()
            ->sortBy(fn (Website $w) => [$w->id === $website->id ? 0 : 1, $w->name])->values();
    }

    /**
     * Locks the rows of the two customers and of the resellers above them, for the checks of
     * the limits. Customer::lockForLimits() locks one line from the top down. The two lines
     * can share resellers, so the locks go by depth and then by ID: each line from the top
     * down agrees with this order, and two requests cannot wait for each other.
     *
     * @return array{0: Customer, 1: Customer}
     */
    private static function lock(Customer $from, Customer $to): array
    {
        $order = [];
        foreach ([$from, $to] as $customer) {
            foreach ([...$customer->ancestors()->reverse()->values()->all(), $customer] as $depth => $each) {
                $order[$each->id] = [$depth, $each->id];
            }
        }
        asort($order);
        foreach (array_keys($order) as $id) {
            Customer::whereKey($id)->lockForUpdate()->first();
        }

        return [Customer::lockForLimits($from->id), Customer::lockForLimits($to->id)];
    }

    /**
     * The plans that a website or a database server of a transfer can keep, or null for each
     * plan that the new customer can have (PlanAccess::allowedBelow). Only an administrator or
     * the direct reseller of the new customer gives it a plan. A different reseller above the
     * new customer cannot give a plan that the direct reseller cannot give: each website and
     * database server that goes keeps its plan only when it is the plan of the new customer or a
     * plan that the direct reseller can give (docs/resellers.md#transfer).
     *
     * @return list<string>|null
     */
    private static function keepablePlans(User $user, Customer $to): ?array
    {
        if ($user->isAdministrator() || $to->reseller_id === null || $to->reseller_id === $user->customer_id) {
            return null;
        }

        return [$to->plan_id, ...$to->reseller->givablePlanIds()];
    }

    /**
     * All checks of a transfer. It gives what goes with the website: the websites and the plan
     * of each one, the database servers and the plan of each one, the mail domains, the
     * mailboxes and the DNS zones. $keepable is the list of keepablePlans().
     *
     * @param  list<string>|null  $keepable
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function check(Website $website, Customer $from, Customer $to, ?Plan $requested, ?array $keepable, bool $locked = false): array
    {
        if ($to->id === $from->id) {
            throw ValidationException::withMessages(['customerId' => "The website {$website->name} is a website of {$from->name}. Select a different customer."]);
        }
        if (! in_array($to->role, [Role::Owner->value, Role::Reseller->value], true)) {
            throw ValidationException::withMessages(['customerId' => 'Select a customer with the role owner or reseller.']);
        }
        if ($to->isSuspended()) {
            throw ValidationException::withMessages(['customerId' => "The customer {$to->name} is suspended. Lift the suspension, or select a different customer."]);
        }
        if ($from->isSuspended()) {
            throw ValidationException::withMessages(['website' => "The customer {$from->name} is suspended. Lift the suspension before you transfer its websites."]);
        }
        if ($website->staging_of !== null) {
            $source = Website::find($website->staging_of);
            throw ValidationException::withMessages(['website' => "This website is a staging copy of {$source?->name}. Transfer that website: its staging copies go with it."]);
        }
        if ($preview = Preview::with('website')->where('preview_website_id', $website->id)->first()) {
            throw ValidationException::withMessages(['website' => "This website is a preview of a pull request of {$preview->website?->name}. Transfer that website: its previews go with it."]);
        }

        $websites = self::family($website);
        $ids = $websites->pluck('id')->all();
        $sources = GitSource::with('githubInstallation')->whereIn('website_id', $ids)->get();
        // A preview has a copy of the Git source of its website. With the setting
        // preview_environment, it also has copies of the variables and of the secret references
        // of its website (Previews). The copies can be older than the website. The transfer
        // copies them again (realignPreviews), so these checks use the website.
        $parents = Preview::whereIn('preview_website_id', $ids)->pluck('website_id', 'preview_website_id');
        $copies = $parents->filter(fn (string $parent) => (bool) $sources->firstWhere('website_id', $parent)?->preview_environment)->keys()->all();
        $storageKeys = StorageKey::where('customer_id', $from->id)->pluck('name', 'access_key')->all();
        foreach ($websites as $each) {
            if (! in_array($each->status, [WebsiteStatus::Running, WebsiteStatus::Stopped], true)) {
                throw ValidationException::withMessages(['website' => ($each->id === $website->id ? 'Only a website that runs or that is stopped can go to a different customer.' : "The website {$each->name} goes with this website, and it is {$each->status->value}.")
                    .' Wait until the current change is complete.']);
            }
            // The job that makes a staging copy or a clone reads the files and the databases of the website.
            if (WebsiteCopy::copyingFrom($each)) {
                throw ValidationException::withMessages(['website' => "The panel makes a staging copy or a clone of the website {$each->name} now. Wait until it is complete."]);
            }
            if (WordPressPublish::running($each)) {
                throw ValidationException::withMessages(['website' => "The panel publishes a staging copy to or from the website {$each->name} now. Wait until it is complete."]);
            }
            self::requireFeature($each->server->name, $each->server->hasAgentFeature(self::FEATURE));
            // A container image of a customer, and its sign-in to the registry, are only for the
            // websites of that customer (docs/container-images.md). The image stays.
            if ($each->image?->ofCustomer()) {
                throw ValidationException::withMessages(['website' => "The website {$each->name} runs the container image {$each->image->name} of {$from->name}. A container image stays with its customer. Change the runtime of the website to an image of the panel first."]);
            }
            // An S3 key of the old customer in a variable gives the new customer its buckets.
            $variable = in_array($each->id, $copies, true) ? false : collect($each->variables())->search(fn ($value) => is_string($value) && isset($storageKeys[$value]));
            if ($variable !== false) {
                throw ValidationException::withMessages(['website' => "The variable {$variable} of the website {$each->name} has the access key ID of the S3 key {$storageKeys[$each->variables()[$variable]]} of {$from->name}. An S3 key stays with its customer. Remove the variable first."]);
            }
        }
        $own = $sources->reject(fn (GitSource $s) => $parents->has($s->website_id));
        // A GitHub account of a customer is only for the websites of that customer
        // (GitHubApp::installationOf). The account stays.
        if ($source = $own->first(fn (GitSource $s) => $s->usesGitHubApp())) {
            throw ValidationException::withMessages(['website' => "The website {$websites->firstWhere('id', $source->website_id)?->name} deploys from the GitHub account {$source->githubInstallation?->account_login} of {$from->name}. A GitHub account stays with its customer. Connect the repository with a deploy key, or disconnect it first."]);
        }
        // A secret manager account gives values only to the websites of its customer
        // (Variables::forAgent). The account stays.
        $ref = SecretRef::with(['account', 'website', 'gitSource.website'])->where(fn ($q) => $q->whereIn('website_id', array_values(array_diff($ids, $copies)))->orWhereIn('git_source_id', $own->pluck('id')))
            ->orderBy('name')->get()->first(fn (SecretRef $r) => ! $r->account?->usableBy($to->id));
        if ($ref) {
            throw ValidationException::withMessages(['website' => "The variable {$ref->name} of {$ref->ownerName()} gets its value from the secret manager account {$ref->account?->name} of {$from->name}. A secret manager account stays with its customer. Remove the secret references first."]);
        }
        // A restore from the deleted websites continues with the record of the old customer (WebsiteRebuild).
        if ($restore = DeletedWebsite::whereIn('id', $ids)->whereNotNull('rebuild')->first()) {
            throw ValidationException::withMessages(['website' => "The restore of the deleted website {$restore->name} is not complete. Wait until it is complete, or try it again when it failed."]);
        }
        // The storage of a website is a bucket and a key of the old customer (StorageWebsites).
        // The website gets the key in its variables. The bucket and the key stay.
        $storage = StorageBucket::whereIn('website_id', $ids)->first() ?? StorageKey::whereIn('website_id', $ids)->first();
        if ($storage) {
            $bucket = $storage instanceof StorageBucket ? " in the bucket {$storage->name}" : '';
            throw ValidationException::withMessages(['website' => "The website {$websites->firstWhere('id', $storage->website_id)?->name} has storage{$bucket} of {$from->name}. A bucket and its key stay with their customer. Turn off the storage of the website first."]);
        }
        $sessions = TerminalSession::with('website:id,name')->whereIn('website_id', $ids)->active()->get();
        // The panel cannot close an SSH session. The agent ends it when SFTP goes off.
        if ($ssh = $sessions->first(fn (TerminalSession $s) => $s->isSsh())) {
            throw ValidationException::withMessages(['website' => "An SSH session of the website {$ssh->website?->name} is open. Turn off the SFTP access of the website to end it, or wait until it ends."]);
        }
        if ($sessions->isNotEmpty()) {
            throw ValidationException::withMessages(['website' => 'A terminal session of this website is open. Close it, or wait until it ends.']);
        }
        if (Import::where('customer_id', $from->id)->whereIn('status', [Import::STARTING, Import::RUNNING])->exists()) {
            throw ValidationException::withMessages(['website' => "An import of the customer {$from->name} is in progress. Wait until it is complete."]);
        }

        $servers = $this->databaseServers($ids, $locked);
        foreach ($servers as $server) {
            self::refuseNewCachePort($server, $to);
        }
        [$mailDomains, $zones] = self::byName($from, $websites);
        self::refuseShared($from, $ids, $mailDomains, $zones);
        $mailboxes = Mailbox::with('domain')->whereIn('mail_domain_id', $mailDomains->pluck('id'))->get();
        $aliases = MailAlias::whereIn('mail_domain_id', $mailDomains->pluck('id'))->pluck('id');
        self::checkAliases($from, $mailDomains, $mailboxes);
        $open = AgentJob::whereIn('state', [JobState::Queued->value, JobState::Running->value])
            ->where(fn ($q) => $q->whereIn('website_id', $ids)->orWhereIn('database_server_id', $servers->pluck('id'))->orWhereIn('dns_zone_id', $zones->pluck('id')))->exists();
        $mailOpen = $mailDomains->isNotEmpty() && AgentJob::whereIn('state', [JobState::Queued->value, JobState::Running->value])
            ->whereIn('action', array_map(fn (AgentAction $a) => $a->value, Mail::ACTIONS))->get(['payload'])
            ->contains(fn (AgentJob $job) => $mailDomains->contains('id', $job->payload['mailDomainId'] ?? null)
                || $mailboxes->contains('id', $job->payload['mailboxId'] ?? null) || $aliases->contains($job->payload['mailAliasId'] ?? null));
        if ($open || $mailOpen) {
            throw ValidationException::withMessages(['website' => 'A change of this website, of its database servers, of its mail or of its DNS zones is in progress. Wait until it is complete.']);
        }
        // The job of a backup or a restore of a mailbox stays with the old customer.
        $busy = MailBackupController::busyIds($from->id);
        if ($mailbox = $mailboxes->first(fn (Mailbox $m) => isset($busy[$m->id]))) {
            throw ValidationException::withMessages(['website' => "A backup or a restore of the mailbox {$mailbox->address()} is in progress. Wait until it is complete."]);
        }
        self::checkMail($mailDomains, $to);
        self::checkZones($zones, $to);

        // The plan of each website and database server. One rule for all: each one keeps its plan
        // when the new customer can have it, and when it is in $keepable. Else it gets the plan of
        // the website: the plan of the request, or the plan of the new customer.
        $keeps = fn (Plan $p) => PlanAccess::allowedBelow($p, $to->reseller_id) && ($keepable === null || in_array($p->id, $keepable, true));
        $plan = $requested ?? ($keeps($website->plan) ? $website->plan : $to->plan);
        $plans = [];
        foreach ($websites as $each) {
            $plans[$each->id] = $requested ?? ($each->id === $website->id || ! $keeps($each->plan) ? $plan : $each->plan);
            self::checkFeatures($each, $to, $plans[$each->id], $websites);
        }
        if ($mailDomains->isNotEmpty()) {
            self::requireSwitch($to, 'email', null, 'The website has mail domains that go with it.');
        }
        if ($zones->isNotEmpty()) {
            self::requireSwitch($to, 'dns', null, 'The website has DNS zones that go with it.');
        }
        $serverPlans = [];
        foreach ($servers as $server) {
            $serverPlan = $serverPlans[$server->id] = $keeps($server->plan) ? $server->plan : $plan;
            $count = $server->databases()->count();
            if ($count > $serverPlan->databases) {
                throw ValidationException::withMessages(['planId' => "The {$serverPlan->name} plan allows {$serverPlan->databases} databases in a database server. The database server {$server->name} has {$count}."]);
            }
        }

        // The limits of the new customer and of the resellers above it.
        self::checkRoom($from, $to, 'websites', $websites->count(), fn (array $c) => Website::whereIn('customer_id', $c)->count(), fn (Plan $p) => (int) $p->websites);
        self::checkRoom($from, $to, 'database servers', $servers->count(), fn (array $c) => DatabaseServer::whereIn('customer_id', $c)->count(), fn (Plan $p) => (int) $p->database_servers);
        self::checkRoom($from, $to, 'mailboxes', $mailboxes->count(), fn (array $c) => Mailbox::whereIn('customer_id', $c)->count(), fn (Plan $p) => (int) $p->mailboxes);
        self::checkRoom($from, $to, 'mail storage', (int) $mailboxes->sum('quota_bytes'), fn (array $c) => (int) Mailbox::whereIn('customer_id', $c)->sum('quota_bytes'), fn (Plan $p) => (int) $p->mail_storage_bytes);
        self::checkRoom($from, $to, 'DNS zones', $zones->count(), fn (array $c) => DnsZone::whereIn('customer_id', $c)->count(), fn (Plan $p) => (int) $p->dns_zones);
        self::checkRoom($from, $to, 'websites with an app', WebsiteApp::whereIn('website_id', $ids)->count(),
            fn (array $c) => WebsiteApp::whereIn('website_id', Website::whereIn('customer_id', $c)->select('id'))->count(), fn (Plan $p) => $p->limit(Apps::LIMIT));

        return ['websites' => $websites, 'plan' => $plan, 'plans' => $plans, 'databaseServers' => $servers, 'serverPlans' => $serverPlans, 'mailDomains' => $mailDomains, 'zones' => $zones];
    }

    /**
     * The database servers of the databases and of the database users of the websites. Each
     * one goes with the websites, so no other website can use it, also not a deleted website
     * that a user can restore. With $locked, the rows of the database servers are locked. A
     * request that makes a database locks the customer first (lockCustomerOf): it waits for
     * the transfer, or the transfer sees its database.
     *
     * @param  list<string>  $ids  The websites.
     * @return Collection<int, DatabaseServer>
     *
     * @throws ValidationException
     */
    private function databaseServers(array $ids, bool $locked): Collection
    {
        $serverIds = Database::whereIn('website_id', $ids)->whereNotNull('database_server_id')->pluck('database_server_id')
            ->concat(DatabaseUser::whereIn('website_id', $ids)->whereNotNull('database_server_id')->pluck('database_server_id'))->unique()->values();
        $servers = DatabaseServer::with(['plan', 'server'])->whereIn('id', $serverIds)->orderBy('id')->when($locked, fn ($q) => $q->lockForUpdate())->get();
        // A restore of a deleted website makes its databases and its users again in the database
        // servers that they were in (WebsiteRebuild). The record is encrypted.
        $deleted = DeletedWebsite::whereIn('customer_id', $servers->pluck('customer_id')->unique())->whereNotIn('id', $ids)->where('remove_after', '>', now())->orderBy('name')->get();
        foreach ($servers as $server) {
            if (! in_array($server->status, [DatabaseServer::RUNNING, DatabaseServer::STOPPED], true)) {
                throw ValidationException::withMessages(['website' => "The database server {$server->name} of this website is {$server->status}. Wait until its current change is complete."]);
            }
            self::requireFeature($server->server->name, $server->server->hasAgentFeature(self::FEATURE));
            $others = Website::whereNotIn('id', $ids)->where(fn ($q) => $q
                ->whereIn('id', Database::where('database_server_id', $server->id)->select('website_id'))
                ->orWhereIn('id', DatabaseUser::where('database_server_id', $server->id)->select('website_id')))
                ->orderBy('name')->pluck('name');
            // The panel refuses the removal of the Valkey database of an object cache. When the
            // object cache of the website that goes is off, the database server stays.
            $caches = WordPressSite::with('website:id,name')->whereIn('object_cache_database_id', Database::where('database_server_id', $server->id)->select('id'))->get();
            $otherCaches = $caches->reject(fn (WordPressSite $s) => in_array($s->website_id, $ids, true))->map(fn (WordPressSite $s) => $s->website?->name)->sort()->values();
            if ($otherCaches->isNotEmpty()) {
                $own = $caches->count() > $otherCaches->count() ? ', or of this website,' : '';
                throw ValidationException::withMessages(['website' => "The database server {$server->name} has the object cache of WordPress on ".($otherCaches->count() === 1 ? 'the website ' : 'the websites ')
                    .$otherCaches->implode(', ').'. A database server goes with the website only when no other website uses it. Turn off the object cache of '
                    .($otherCaches->count() === 1 ? 'that website' : 'those websites')."{$own} first."]);
            }
            if ($others->isNotEmpty()) {
                throw ValidationException::withMessages(['website' => "The database server {$server->name} also has databases of ".($others->count() === 1 ? 'the website ' : 'the websites ')
                    .$others->implode(', ').'. A database server goes with the website only when no other website uses it. Move or remove those databases first.']);
            }
            // A website can also connect to the database server through a network with its host
            // name, for example with the reference ${db.host} of a stack (docs/stacks.md), or on
            // the same server with the host of the engine and the port. Such a use has no row,
            // so the panel reads the variables of the other websites.
            if ($use = self::hostUser($server, $ids)) {
                [$user, $variable, $address] = $use;
                throw ValidationException::withMessages(['website' => "The variable {$variable} of the website {$user->name} has {$address} of the database server {$server->name}. "
                    .'A database server goes with the website only when no other website uses it. Change the variable, or transfer that website first.']);
            }
            $restorable = $deleted->first(fn (DeletedWebsite $d) => collect([...($d->record['databases'] ?? []), ...($d->record['users'] ?? [])])->contains('database_server_id', $server->id));
            if ($restorable) {
                throw ValidationException::withMessages(['website' => "The database server {$server->name} also has databases of the deleted website {$restorable->name}. A restore of that website makes them again in this database server. "
                    ."A database server goes with the website only when no other website uses it. Restore that website, then move or remove its databases. Or wait until the panel removes its backups on {$restorable->remove_after->toDateString()}."]);
            }
            // A sign-in of the database tool of the old customer has a temporary user in the
            // database server. The panel removes it with the customer of the tool.
            if (DatabaseToolLogin::where('database_server_id', $server->id)->whereIn('status', [DatabaseToolLogin::STARTING, DatabaseToolLogin::READY])->exists()) {
                throw ValidationException::withMessages(['website' => "The database tool has an open sign-in to the database server {$server->name}. Wait until the sign-in ends, then try again."]);
            }
        }

        return $servers;
    }

    /**
     * The first website of the customer of the database server that does not go, and that
     * connects to the database server by a host name in its variables: the name of the variable
     * and the address in the message. Or null.
     *
     * A website connects by the network host of the database server (shop-db.internal), or, on
     * the same server, by the host of the engine with the port of the database server
     * (mariadb.internal and 3306, DatabaseServers::connection).
     *
     * @param  list<string>  $ids  The websites that go.
     * @return array{0: Website, 1: string, 2: string}|null
     */
    private static function hostUser(DatabaseServer $server, array $ids): ?array
    {
        $host = Networks::hostOf($server);
        $engineHost = DatabaseEngines::isPack($server->engine) ? null : (DatabaseServer::HOSTS[$server->engine] ?? null);
        // The variables of the project and of the environment of a website count too.
        foreach (Website::with('projectEnvironment.project')->where('customer_id', $server->customer_id)->whereNotIn('id', $ids)->orderBy('name')->get() as $website) {
            $variables = Variables::plain(Variables::forWebsite($website));
            $variable = $host === null ? false : collect($variables)->search(fn (string $value) => preg_match(self::hostPattern($host), $value) === 1);
            if ($variable !== false) {
                return [$website, (string) $variable, "the host {$host}"];
            }
            if ($engineHost !== null && $website->server_id === $server->server_id && ($variable = self::enginePortUser($variables, $engineHost, $server)) !== null) {
                return [$website, $variable, "the host {$engineHost} and the port {$server->port}"];
            }
        }

        return null;
    }

    /**
     * WordPress has the port of the Valkey database server of its object cache in
     * wp-config.php, and only the job of the object cache changes it (WordPressObjectCache).
     * Thus the panel refuses a transfer that gives such a database server a new port.
     *
     * @throws ValidationException
     */
    private static function refuseNewCachePort(DatabaseServer $server, Customer $to): void
    {
        if (! DatabaseServers::portTaken($to->id, $server->server_id, $server->port)) {
            return;
        }
        if ($cache = WordPressSite::with('website:id,name')->whereIn('object_cache_database_id', $server->databases()->select('id'))->first()) {
            throw ValidationException::withMessages(['customerId' => "The customer {$to->name} uses the port {$server->port} on the server {$server->server->name}, so the database server {$server->name} gets a different port. "
                ."The object cache of WordPress on {$cache->website?->name} uses this port. Turn off the object cache of the website first. Turn it on again after the transfer."]);
        }
    }

    /** The host, and not a longer name with the host in it. */
    private static function hostPattern(string $host): string
    {
        return '/(?<![a-z0-9.-])'.preg_quote($host, '/').'(?!\.?[a-z0-9-])/i';
    }

    /**
     * The name of the first variable with the host of the engine that goes to the port of the
     * database server, or null. The port is in the value (mariadb.internal:3307), or in a
     * different variable (DB_PORT=3307). With no port, a client uses the first port of the
     * engine.
     *
     * @param  array<string, string>  $variables
     */
    private static function enginePortUser(array $variables, string $engineHost, DatabaseServer $server): ?string
    {
        $port = (string) $server->port;
        $ports = array_values(array_filter($variables, fn (string $value) => preg_match('/^\d{4,5}$/', trim($value)) === 1));
        $ports = array_map('trim', $ports);
        $withPort = '/(?<![a-z0-9.-])'.preg_quote($engineHost, '/').':(\d+)/i';
        foreach ($variables as $name => $value) {
            if (preg_match_all($withPort, $value, $found)) {
                if (in_array($port, $found[1], true)) {
                    return (string) $name;
                }

                continue;
            }
            if (preg_match(self::hostPattern($engineHost), $value) !== 1) {
                continue;
            }
            if (in_array($port, $ports, true) || ($ports === [] && $server->port === (DatabaseServer::FIRST_PORT[$server->engine] ?? null))) {
                return (string) $name;
            }
        }

        return null;
    }

    /**
     * The mail domains and the DNS zones of the old customer with the name of a domain of the
     * websites, or with a name below one.
     *
     * @param  Collection<int, Website>  $websites
     * @return array{0: Collection<int, MailDomain>, 1: Collection<int, DnsZone>}
     */
    private static function byName(Customer $from, Collection $websites): array
    {
        $names = Domain::whereIn('website_id', $websites->pluck('id'))->pluck('name');
        $ours = fn (string $name) => $names->contains(fn (string $domain) => DomainPolicy::within($name, $domain));

        return [
            MailDomain::where('customer_id', $from->id)->orderBy('name')->get()->filter(fn (MailDomain $d) => $ours($d->name))->values(),
            DnsZone::with('account')->where('customer_id', $from->id)->orderBy('name')->get()->filter(fn (DnsZone $z) => $ours($z->name))->values(),
        ];
    }

    /**
     * A mail domain or a DNS zone goes with the website only when no other website of the old
     * customer needs it. A mail domain or a zone is for the website with the nearest domain:
     * its name, or the nearest name above it. A zone also has the records of each domain in it
     * (Zones::zoneOf).
     *
     * @param  list<string>  $ids  The websites that go.
     * @param  Collection<int, MailDomain>  $mailDomains
     * @param  Collection<int, DnsZone>  $zones
     *
     * @throws ValidationException
     */
    private static function refuseShared(Customer $from, array $ids, Collection $mailDomains, Collection $zones): void
    {
        if ($mailDomains->isEmpty() && $zones->isEmpty()) {
            return;
        }
        $domains = Domain::with('website:id,name')->whereIn('website_id', Website::where('customer_id', $from->id)->select('id'))->get(['id', 'name', 'website_id']);
        $others = $domains->reject(fn (Domain $d) => in_array($d->website_id, $ids, true));
        $nearest = fn (string $name) => $domains->filter(fn (Domain $d) => DomainPolicy::within($name, $d->name))->sortByDesc(fn (Domain $d) => strlen($d->name))->first();
        $named = fn (Collection $names) => ($names->count() === 1 ? 'the website ' : 'the websites ').$names->sort()->implode(', ');
        foreach ($mailDomains as $domain) {
            $owner = $nearest($domain->name);
            if ($owner && ! in_array($owner->website_id, $ids, true)) {
                throw ValidationException::withMessages(['website' => "The mail domain {$domain->name} has the name of the website {$owner->website->name}, and that website does not go with this website. Transfer that website first, or remove its domain."]);
            }
        }
        $active = DnsZone::where('customer_id', $from->id)->where('status', DnsZone::ACTIVE)->get();
        $zoneOf = fn (string $name) => $active->filter(fn (DnsZone $z) => $z->contains($name))->sortByDesc(fn (DnsZone $z) => strlen($z->name))->first();
        foreach ($zones as $zone) {
            $owner = $nearest($zone->name);
            $users = $others->filter(fn (Domain $d) => $zoneOf($d->name)?->is($zone) || $owner?->is($d))->map(fn (Domain $d) => $d->website->name)->unique();
            if ($users->isNotEmpty()) {
                throw ValidationException::withMessages(['website' => "The DNS zone {$zone->name} also has the names of {$named($users)}. A DNS zone goes with the website only when no other website has a name in it. Transfer "
                    .($users->count() === 1 ? 'that website first, or remove its domain.' : 'those websites first, or remove their domains.')]);
            }
        }
    }

    /**
     * An alias is a second address of one mailbox of the same customer (MailAliasController).
     * An alias goes with its mailbox, or stays with it. A forwarder can send to each address.
     *
     * @param  Collection<int, MailDomain>  $mailDomains
     * @param  Collection<int, Mailbox>  $mailboxes  The mailboxes that go.
     *
     * @throws ValidationException
     */
    private static function checkAliases(Customer $from, Collection $mailDomains, Collection $mailboxes): void
    {
        $going = $mailboxes->map(fn (Mailbox $m) => $m->address())->all();
        $staying = Mailbox::with('domain')->where('customer_id', $from->id)->whereNotIn('mail_domain_id', $mailDomains->pluck('id'))->get()->map(fn (Mailbox $m) => $m->address())->all();
        foreach (MailAlias::with('domain')->where(['customer_id' => $from->id, 'kind' => MailAlias::ALIAS])->orderBy('local_part')->get() as $alias) {
            $other = $mailDomains->contains('id', $alias->mail_domain_id) ? $staying : $going;
            $mailbox = collect($alias->destinations ?? [])->first(fn (string $address) => in_array($address, $other, true));
            if ($mailbox !== null) {
                throw ValidationException::withMessages(['website' => "The alias {$alias->address()} sends to the mailbox {$mailbox}. Only one of them goes with the website, and an alias and its mailbox have the same customer. Change or remove the alias first."]);
            }
        }
    }

    /**
     * A customer has all its mail domains on one server (Mail::host).
     *
     * @param  Collection<int, MailDomain>  $domains
     *
     * @throws ValidationException
     */
    private static function checkMail(Collection $domains, Customer $to): void
    {
        foreach ($domains as $domain) {
            if ($domain->status === MailDomain::REMOVING) {
                throw ValidationException::withMessages(['website' => "The panel removes the mail domain {$domain->name}. Wait until it is complete."]);
            }
        }
        $server = $to->mailDomains()->with('server')->first()?->server;
        $other = $domains->first(fn (MailDomain $d) => $server && $d->server_id !== $server->id);
        if ($other) {
            throw ValidationException::withMessages(['customerId' => "The customer {$to->name} has its mail domains on the server {$server->name}, and the mail domain {$other->name} is on a different server. A customer has all its mail domains on one server."]);
        }
    }

    /**
     * A zone at the DNS account of the old customer stays with that account. The account of
     * the panel is for each customer.
     *
     * @param  Collection<int, DnsZone>  $zones
     *
     * @throws ValidationException
     */
    private static function checkZones(Collection $zones, Customer $to): void
    {
        foreach ($zones as $zone) {
            if ($zone->status !== DnsZone::ACTIVE) {
                throw ValidationException::withMessages(['website' => "The panel removes the DNS zone {$zone->name}. Wait until it is complete."]);
            }
            // The secondary DNS servers of the old customer must not get the zone after the transfer.
            if ($zone->transfer_addresses || $zone->transfer_name_servers) {
                throw ValidationException::withMessages(['website' => "The DNS zone {$zone->name} sends zone transfers to secondary DNS servers of the old customer. Stop the zone transfers of the zone first. The new customer can set them up again."]);
            }
            if ($zone->account && ! $zone->account->usableBy($to->id)) {
                throw ValidationException::withMessages(['website' => "The DNS zone {$zone->name} is at the DNS account {$zone->account->name} ({$zone->account->providerName()}) of the old customer. A DNS account stays with its customer. Move the zone to the DNS servers of the panel first."]);
            }
        }
    }

    /**
     * The new plan, and the plans of the resellers above the new customer, must allow each
     * feature that a website uses.
     *
     * @param  Collection<int, Website>  $websites
     *
     * @throws ValidationException
     */
    private static function checkFeatures(Website $website, Customer $to, Plan $plan, Collection $websites): void
    {
        if ($website->wordpress()->exists()) {
            self::requireSwitch($to, 'wordpress', $plan, "The website {$website->name} uses WordPress.");
        }
        if ($website->gitSource()->exists()) {
            self::requireSwitch($to, 'git_deploys', $plan, "The website {$website->name} deploys from Git.");
        }
        if ($websites->contains('staging_of', $website->id)) {
            self::requireSwitch($to, 'staging', $plan, "The website {$website->name} has a staging copy.");
        }
        if ($website->visitor_stats) {
            self::requireSwitch($to, 'visitor_stats', $plan, "The website {$website->name} has visitor statistics on.");
        }
        if ($website->gitSource?->buildsImage() || $website->built_image !== null) {
            self::requireSwitch($to, 'container_images', $plan, "The website {$website->name} builds its image from a Dockerfile.");
        }
    }

    /**
     * PlanFeatures::requireFor() for the new customer, with the reason of the check before
     * its message. A switch of a website uses the plan of the website. A switch of a customer
     * (null) uses the plan of the customer.
     *
     * @throws ValidationException
     */
    private static function requireSwitch(Customer $to, string $key, ?Plan $plan, string $uses): void
    {
        try {
            PlanFeatures::requireFor($to, $key, $plan);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages([$plan ? 'planId' : 'customerId' => $uses.' '.($e->errors()['plan'][0] ?? '')]);
        }
    }

    /** @throws ValidationException */
    private static function requireFeature(string $server, bool $has): void
    {
        if (! $has) {
            throw ValidationException::withMessages(['website' => "The agent on the server {$server} cannot transfer websites to a different customer. Update the agent of the server, then try again."]);
        }
    }

    /**
     * Refuses a transfer that does not fit in the plan of the new customer, or in the plan of a
     * reseller above it: the number or the size of what goes with the website. The use of a
     * reseller does not change when the old customer is below it too.
     *
     * @param  callable(list<string>): int  $count  The use of the customers.
     * @param  callable(Plan): int  $limit
     *
     * @throws ValidationException
     */
    private static function checkRoom(Customer $from, Customer $to, string $noun, int $adding, callable $count, callable $limit): void
    {
        if ($adding === 0) {
            return;
        }
        $show = fn (int $n) => $noun === 'mail storage' ? Mail::size($n) : (string) $n;
        // "websites with an app": only the first part takes the number.
        [$head, $tail] = array_pad(explode(' with ', $noun, 2), 2, null);
        $allows = fn (Plan $plan) => $noun === 'mail storage' ? Mail::size($limit($plan)).' of mail storage'
            : $limit($plan).' '.Str::plural(Str::singular($head), $limit($plan)).($tail !== null ? " with {$tail}" : '');
        $used = $count([$to->id]);
        if ($used + $adding > $limit($to->plan)) {
            throw ValidationException::withMessages(['customerId' => "The {$to->plan->name} plan of {$to->name} allows {$allows($to->plan)}. {$to->name} has {$show($used)}, and the transfer adds {$show($adding)}."]);
        }
        $holders = $to->role === Role::Reseller->value ? [$to, ...$to->ancestors()->load('plan')->all()] : $to->ancestors()->load('plan')->all();
        foreach ($holders as $reseller) {
            $tree = $reseller->treeIds();
            if (in_array($from->id, $tree, true)) {
                continue;
            }
            $used = $count($tree);
            if ($used + $adding > $limit($reseller->plan)) {
                throw ValidationException::withMessages(['customerId' => "The {$reseller->plan->name} plan of the reseller {$reseller->name} allows {$allows($reseller->plan)} in total, for the reseller and its customers. They have {$show($used)}, and the transfer adds {$show($adding)}."]);
            }
        }
    }

    /**
     * Gives the database servers to the new customer. A database server gets a free name and a
     * free port of the new customer when the new customer uses its name or its port, and the
     * plan that check() gave it. A website of the new customer uses its network name as a name
     * (DatabaseServerController::refuseWebsiteName). "previousLimits" has the limits before a
     * change, or null.
     *
     * @param  Collection<int, DatabaseServer>  $servers
     * @param  array<string, Plan>  $plans  The plan of each database server, by ID.
     * @return list<array{databaseServer: DatabaseServer, previousName: string, previousPort: int, previousLimits: ?array<string, int>}>
     *
     * @throws ValidationException
     */
    private function moveDatabaseServers(Collection $servers, Customer $to, array $plans): array
    {
        $changes = [];
        foreach ($servers as $server) {
            // check() did this before the lock.
            self::refuseNewCachePort($server, $to);
            $previous = ['previousName' => $server->name, 'previousPort' => $server->port];
            $port = $server->port;
            if (DatabaseServers::portTaken($to->id, $server->server_id, $port)) {
                $port = DatabaseServers::freePort($to->id, $server->server_id, $server->engine);
                if ($port === null) {
                    throw ValidationException::withMessages(['customerId' => "The customer {$to->name} has the maximum number of database servers of this engine on the server {$server->server->name}."]);
                }
            }
            $taken = $to->databaseServers()->where('name', $server->name)->exists()
                || $to->websites()->where('unix_user', str_replace('-', '_', $server->name))->exists();
            $name = $taken ? DatabaseServers::freeName($to->id, $server->engine) : $server->name;
            $serverPlan = $plans[$server->id];
            $limits = $serverPlan->id !== $server->plan_id && $serverPlan->database_limits && $serverPlan->database_limits != $server->limits ? $serverPlan->database_limits : null;
            $previous['previousLimits'] = $limits !== null ? $server->limits : null;
            $server->forceFill([
                'customer_id' => $to->id,
                'port' => $port,
                'name' => $name,
                'plan_id' => $serverPlan->id,
                ...($limits !== null ? ['limits' => $limits] : []),
                // The project is a project of the old customer.
                'project_environment_id' => null,
            ])->save();
            // The database server leaves the named networks of the old customer.
            Networks::leave($server);
            Networks::join($server);
            $changes[] = ['databaseServer' => $server->fresh(['server', 'plan'])] + $previous;
        }

        return $changes;
    }

    /**
     * The records that the panel made for a domain of a website in a DNS zone that stays with
     * the old customer. They become records of the old customer: the name continues to work,
     * and the panel does not change the records again.
     *
     * @param  array<string, mixed>  $moving
     */
    private function releaseRecords(array $moving, Customer $from): void
    {
        foreach ($moving['websites'] as $website) {
            foreach ($website->domains as $domain) {
                $zone = Zones::zoneOf($from->id, $domain->name);
                if ($zone && ! $moving['zones']->contains('id', $zone->id)) {
                    $zone->records()->where(['name' => $zone->relative($domain->name), 'managed' => DnsRecord::WEBSITE])->update(['managed' => null]);
                }
            }
        }
    }

    /**
     * The rows of the old customer that go with the website: the mail and the DNS zones, the
     * jobs, and the open usage alerts. The links of the stacks of the old customer and the
     * deleted mailboxes of the mail domains go. The backups of the deleted mailboxes are data
     * of the old customer, and a restore would make a mailbox of the new customer.
     *
     * @param  array<string, mixed>  $moving
     */
    private function moveRows(array $moving, Customer $from, Customer $to): void
    {
        $domains = $moving['mailDomains']->pluck('id');
        MailDomain::whereIn('id', $domains)->update(['customer_id' => $to->id]);
        $mailboxes = Mailbox::whereIn('mail_domain_id', $domains)->pluck('id');
        Mailbox::whereIn('id', $mailboxes)->update(['customer_id' => $to->id]);
        MailAlias::whereIn('mail_domain_id', $domains)->update(['customer_id' => $to->id]);
        MailSenderRule::whereIn('mail_domain_id', $domains)->update(['customer_id' => $to->id]);
        DeletedMailbox::whereIn('mail_domain_id', $domains)->delete();
        foreach ($moving['zones'] as $zone) {
            $zone->update(['customer_id' => $to->id]);
            // The name servers of the zone come from the reseller of its customer (white label).
            $zone->setRelation('customer', $to);
        }
        $ids = $moving['websites']->pluck('id');
        $servers = $moving['databaseServers']->pluck('id');
        // The jobs of the website are its history. The new customer sees them, the old one does not.
        AgentJob::where(fn ($q) => $q->whereIn('website_id', $ids)->orWhereIn('database_server_id', $servers)->orWhereIn('dns_zone_id', $moving['zones']->pluck('id')))
            ->update(['customer_id' => $to->id]);
        // Release scans follow the transferred website so the previous customer loses access and the new customer sees them.
        ImageScan::whereIn('website_id', $ids)->whereNotNull('release_id')->update(['customer_id' => $to->id]);
        // Terminal recordings and command outputs belong to the previous customer's sessions and may contain secrets.
        WebsiteCommand::whereIn('website_id', $ids)->delete();
        TerminalSession::whereIn('website_id', $ids)->delete();
        // A member of the old customer with a list of websites must not get the website again
        // when it comes back to the old customer later.
        DB::table('user_websites')->whereIn('website_id', $ids)->delete();
        // A stack of the old customer must not show, change or remove what goes. Its project
        // keeps the file, so a later apply makes new members.
        StackMember::whereIn('website_id', $ids)->orWhereIn('database_server_id', $servers)->delete();
        // The new customer gets new alerts when a resource is still near its limit.
        UsageAlert::where('customer_id', $from->id)->whereNull('resolved_at')
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('subject_type', UsageAlert::WEBSITE)->whereIn('subject_id', $ids))
                ->orWhere(fn ($q) => $q->where('subject_type', UsageAlert::DATABASE_SERVER)->whereIn('subject_id', $servers))
                ->orWhere(fn ($q) => $q->where('subject_type', UsageAlert::MAILBOX)->whereIn('subject_id', $mailboxes)))
            ->update(['resolved_at' => now()]);
        self::renewGitSources($moving['websites']);
    }

    /**
     * The previews get the current copies of the variables and of the secret references of
     * their websites, which the checks used (Previews::realign). renewGitSources() copies the
     * repository. The next deploy of a preview copies all of them again.
     *
     * @param  Collection<int, Website>  $websites
     */
    private static function realignPreviews(Collection $websites): void
    {
        $parents = Preview::whereIn('preview_website_id', $websites->pluck('id'))->pluck('website_id', 'preview_website_id');
        foreach ($websites->whereIn('id', $parents->unique()->values()) as $website) {
            Previews::realign($website);
        }
        // The jobs of the transfer have the variables of the previews.
        $websites->whereIn('id', $parents->keys())->each(fn (Website $preview) => $preview->refresh());
    }

    /**
     * The old customer has the webhook address, its secret and the deploy key of each Git
     * source in its Git host, so each source gets new ones. A preview gets the deploy key and
     * the repository of its website, as Previews::copySource does: its copy can have the
     * GitHub account of the old customer.
     *
     * @param  Collection<int, Website>  $websites
     */
    private static function renewGitSources(Collection $websites): void
    {
        $sources = GitSource::whereIn('website_id', $websites->pluck('id'))->get();
        $of = Preview::whereIn('preview_website_id', $sources->pluck('website_id'))->pluck('website_id', 'preview_website_id');
        $keys = [];
        foreach ($sources->sortBy(fn (GitSource $s) => isset($of[$s->website_id]) ? 1 : 0) as $source) {
            $parent = isset($of[$source->website_id]) ? $sources->firstWhere('website_id', $of[$source->website_id]) : null;
            $key = $keys[$of[$source->website_id] ?? ''] ?? SshKey::generate('cloudfactory-'.$websites->firstWhere('id', $source->website_id)->unix_user);
            $keys[$source->website_id] = $key;
            $source->update(GitSource::newWebhook() + ['public_key' => $key['public'], 'private_key' => $key['private']]
                + ($parent ? $parent->only(['repository', 'github_installation_id', 'github_repository_id', 'github_repository']) : []));
        }
    }

    /**
     * Gives one website to the new customer, with its plan, and makes its jobs. The SFTP keys
     * are keys of the old customer, so SFTP and the SSH shell go off until the new customer
     * turns them on again. The users of the old customer have access cookies of a panel-only
     * website, so the website gets a new access key (WebsiteAccess). The log forwarders send to
     * the destinations of the old customer with its credentials, so they go. The website leaves
     * the project of the old customer before the panel sends SetRuntime, so the job has no
     * shared variables of it.
     *
     * @return list<AgentJob>
     */
    private function moveWebsite(Website $website, Customer $to, Plan $plan): array
    {
        $sftp = $website->sftp_enabled || ! empty($website->sftp_keys);
        $edge = WebsiteEdge::of($website);
        $forwarders = LogForwarder::where('website_id', $website->id)->delete() > 0;
        $website->update([
            'customer_id' => $to->id,
            'plan_id' => $plan->id,
            'project_environment_id' => null,
            // SetRuntime gives the agent only the PHP extensions that the new plan allows.
            'extensions' => array_values(array_intersect($website->extensions, $plan->php_extensions)),
            ...($sftp ? ['sftp_enabled' => false, 'sftp_keys' => [], 'sftp_closed_by_suspension' => false] : []),
            // The new customer turns on the SSH shell itself (docs/security.md#the-ssh-shell).
            'sftp_shell' => false,
            ...($edge['access']['key'] !== null ? ['edge' => [...$edge, 'access' => WebsiteAccess::withNewKey($website)]] : []),
        ]);
        $newPlan = $website->wasChanged('plan_id');
        // The payload has the PHP workers of the new plan.
        $website->setRelation('customer', $to)->setRelation('plan', $plan);
        $jobs = [$this->jobs->dispatch($website->server, AgentAction::SetRuntime, JobDispatcher::websitePayload($website) + [
            'previousImageId' => $website->image_id,
            'previousTag' => $website->currentTag(),
            'transfer' => true,
        ], "Give website {$website->name} to {$to->name}", $website)];
        if ($newPlan) {
            // The resource limits of the new plan. The website had no open job before the
            // transfer, so each other queued job of the website is a job of the plan.
            PlanController::applyPlan($this->jobs, $website, $plan);
            $jobs = [...$jobs, ...$website->jobs()->where('id', '!=', $jobs[0]->id)->where('state', JobState::Queued->value)->oldest('id')->get()->all()];
        }
        if ($sftp) {
            $jobs[] = $this->jobs->dispatch($website->server, AgentAction::SetSftp, [
                'websiteId' => $website->id,
                'unixUser' => $website->unix_user,
                'enabled' => false,
                'shell' => false,
                'authorizedKeys' => [],
            ], 'Remove the SFTP keys of the old customer', $website);
        }
        if ($forwarders) {
            $jobs[] = $this->forwarding->dispatch($website, 'Remove the log forwarders of the old customer');
        }
        // SetRuntime does not change the edge route of a stopped website. The page of the stop
        // gets the brand of the new customer, and the edge proxy gets the new access key.
        if ($website->status === WebsiteStatus::Stopped && $website->isPublic()) {
            $jobs[] = $this->jobs->dispatch($website->server, AgentAction::SetWebsiteEdge, [
                'websiteId' => $website->id,
                'unixUser' => $website->unix_user,
            ], 'Set the pages of the website', $website);
        }

        return $jobs;
    }
}
