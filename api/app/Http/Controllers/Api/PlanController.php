<?php

namespace App\Http\Controllers\Api;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\WebsiteStatus;
use App\Http\Controllers\Controller;
use App\Models\AgentJob;
use App\Models\Customer;
use App\Models\DatabaseServer;
use App\Models\Plan;
use App\Models\Website;
use App\Plans\Features\MailDomainSendsPerHour;
use App\Plans\Features\MailSendsPerHour;
use App\Plans\Features\PhpWorkers;
use App\Plans\PlanAccess;
use App\Plans\PlanFeature;
use App\Plans\PlanFeatures;
use App\Plans\ResellerPlanFit;
use App\Plans\WebsiteLimits;
use App\Plans\WordPressDefaults;
use App\Services\Audit;
use App\Services\BandwidthBlocks;
use App\Services\JobDispatcher;
use App\Services\MailLimits;
use App\Services\SessionAccess;
use App\Validation\Input;
use App\Validation\PhpIni;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * FR-202: plans set the limits for CPU, memory, disk, disk I/O and processes of a website, and
 * the limits for CPU, memory and disk of a database server. A plan also gives the numbers of
 * websites and of database servers of a customer, and the number of databases of each
 * database server.
 */
class PlanController extends Controller
{
    public function __construct(private JobDispatcher $jobs) {}

    /**
     * The plans that the user sees (PlanAccess::visibleIds), each with the maker that the user
     * can know. Only an administrator sees the server group of a plan.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $ids = PlanAccess::visibleIds($user);
        $makers = PlanAccess::knownMakers($user);
        $plans = Plan::with('reseller')->orderBy('name')->when($ids !== null, fn ($q) => $q->whereIn('id', $ids));

        return response()->json(['data' => $plans->get()->map(fn (Plan $p) => PlanAccess::hideServerGroup(PlanAccess::hideMaker(self::present($p), $makers), $user))]);
    }

    /** The switches and limits that a plan can set (app/Plans/Features). */
    public function features(): JsonResponse
    {
        return response()->json(['data' => array_values(array_map(fn (PlanFeature $f) => $f->present(), PlanFeatures::all()))]);
    }

    /** An administrator makes a plan of the provider. A reseller makes a plan for its customers. */
    public function store(Request $request): JsonResponse
    {
        $resellerId = PlanAccess::resellerOfNew($request->user());
        $plan = new Plan([...self::validated($request), 'reseller_id' => $resellerId]);
        self::refuseGroupOfResellerPlan($plan);
        DB::transaction(function () use ($plan, $request) {
            self::lockParent($plan);
            ResellerPlanFit::check($plan, $request->user()->isAdministrator());
            $plan->save();
        });
        Audit::record($request, 'Created plan', $plan->name, $plan->reseller_id);

        return response()->json(self::present($plan), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $plan = PlanAccess::findToChange($request->user(), $id);
        $oldLimits = $plan->limits;
        $oldDatabaseLimits = $plan->database_limits;
        $new = self::validated($request, $plan);
        self::refuseGroupOfResellerPlan((clone $plan)->fill($new));
        // The database servers that get the new limits: those with the limits of the plan. A
        // database server with limits that an administrator set for it keeps them.
        $databaseServers = isset($new['database_limits']) && $new['database_limits'] != $oldDatabaseLimits
            ? $plan->databaseServers()->with('server')->whereNotIn('status', [DatabaseServer::REMOVING, DatabaseServer::MOVING])->get()->filter(fn (DatabaseServer $s) => $s->limits == $oldDatabaseLimits)
            : collect();
        // One change of the limits of a database server at a time (DatabaseServerController).
        $busy = AgentJob::whereIn('database_server_id', $databaseServers->pluck('id'))->where('action', AgentAction::SetDatabaseServer->value)
            ->whereIn('state', [JobState::Queued->value, JobState::Running->value])->value('database_server_id');
        if ($busy) {
            throw ValidationException::withMessages(['databaseLimits' => "A change of the database server {$databaseServers->firstWhere('id', $busy)->name} is in progress. Wait until it is complete, then change the limits of the plan."]);
        }
        $oldWorkers = PhpWorkers::limitOf($plan);
        $oldSending = self::sendingLimits($plan);
        DB::transaction(function () use (&$plan, $new, $request) {
            self::lockParent($plan);
            $plan = Plan::whereKey($plan->id)->lockForUpdate()->firstOrFail();
            $new['features'] = PlanFeatures::merge($request->input('features', []), $plan->features ?? []);
            ResellerPlanFit::check((clone $plan)->fill($new), $request->user()->isAdministrator());
            $plan->update($new);
        });
        Audit::record($request, 'Changed plan', $plan->name, $plan->reseller_id);
        // Batch 1, finding 8: the websites of the plan get the new limits and extensions. A
        // website with limits that an administrator set for it keeps them.
        foreach ($plan->websites()->whereNotIn('status', [WebsiteStatus::Moving->value, WebsiteStatus::Failed->value])->with(['image', 'domains', 'server'])->get() as $website) {
            self::applyPlan($this->jobs, $website, $plan, $website->limits == $oldLimits, $oldWorkers);
        }
        // The database servers of the plan get the new limits in the same way. The agent
        // restarts a database server to apply them.
        foreach ($databaseServers as $server) {
            self::applyDatabaseLimits($this->jobs, $server, $plan);
        }
        // The mail servers of the customers of the plan, and of the customers of each reseller
        // with the plan, get the new sending limits.
        if (self::sendingLimits($plan) !== $oldSending) {
            $customers = Customer::where('plan_id', $plan->id)->get(['id', 'role']);
            $ids = $customers->pluck('id')->all();
            foreach ($customers->where('role', 'reseller') as $reseller) {
                $ids = [...$ids, ...$reseller->treeIds()];
            }
            app(MailLimits::class)->syncCustomers($ids);
        }

        return response()->json(self::present($plan));
    }

    /**
     * The sending limits of the outgoing mail of a plan. A test can replace the features
     * (PlanFeatures::use), so the values do not need the classes in the list of the features.
     *
     * @return list<int>
     */
    private static function sendingLimits(Plan $plan): array
    {
        $values = PlanFeatures::values($plan->features);

        return [(int) ($values[MailSendsPerHour::KEY] ?? 0), (int) ($values[MailDomainSendsPerHour::KEY] ?? 0)];
    }

    /** Deletes a plan that nobody has. The rights are the rights of a change. */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $plan = PlanAccess::findToChange($request->user(), $id);
        // The lock waits for a change of a customer to this plan (CustomerController::update).
        DB::transaction(function () use ($plan) {
            Plan::whereKey($plan->id)->lockForUpdate()->firstOrFail();
            PlanAccess::refuseInUse($plan);
            $plan->delete();
        });
        Audit::record($request, 'Deleted plan', $plan->name, $plan->reseller_id);

        return response()->json(null, 204);
    }

    /**
     * Locks the rows that the check of a plan of a reseller reads (ResellerPlanFit), until the end
     * of the transaction: the reseller with the resellers above it (Customer::lockForLimits), and
     * the plan of the reseller. A change of the plan of the reseller (CustomerController::update)
     * and a change of the values of that plan take the same locks. Thus the plan that the
     * reseller makes or changes cannot pass against values that change at the same time. A plan
     * of the provider has nothing to lock here.
     */
    private static function lockParent(Plan $plan): void
    {
        if ($plan->reseller_id === null) {
            return;
        }
        $reseller = Customer::lockForLimits($plan->reseller_id);
        if ($reseller->plan_id !== null) {
            Plan::whereKey($reseller->plan_id)->lockForUpdate()->first();
        }
    }

    /**
     * A plan of a reseller has no server group of its own: its new websites go to the group of
     * the plan of the reseller (Plan::placementGroupId()).
     *
     * @throws ValidationException
     */
    private static function refuseGroupOfResellerPlan(Plan $plan): void
    {
        if ($plan->reseller_id !== null && $plan->server_group_id !== null) {
            throw ValidationException::withMessages(['serverGroupId' => 'A plan of a reseller has no server group of its own. Its new websites go to the server group of the plan of the reseller.']);
        }
    }

    private static function validated(Request $request, ?Plan $plan = null): array
    {
        $d = $request->validate([
            ...PlanFeatures::rules(),
            // The plugins and the theme of each new WordPress site of the plan.
            ...WordPressDefaults::rules(),
            'name' => ['required', 'string', 'max:100'],
            'websites' => ['required', 'integer', 'min:1', 'max:1000000'],
            'mailboxes' => ['required', 'integer', 'min:0', 'max:1000000'],
            'databases' => ['required', 'integer', 'min:0', 'max:1000000'],
            'phpExtensions' => ['required', 'array'],
            'phpExtensions.*' => ['string', Input::rule('phpExtension')],
            'limits.vcpus' => ['required', 'numeric', 'gt:0', 'max:1024'],
            'limits.memoryBytes' => ['required', 'integer', 'gt:0', 'max:'.(1 << 50)],
            'limits.diskBytes' => ['required', 'integer', 'gt:0', 'max:'.(1 << 50)],
            'limits.diskIoBytesPerSecond' => ['required', 'integer', 'gt:0', 'max:'.(1 << 50)],
            // The disk operations of each second (IOPS) and the files of each website.
            ...WebsiteLimits::rules(),
            'limits.processes' => ['required', 'integer', 'gt:0', 'max:'.(1 << 22)],
            // The traffic of each website in a calendar month. 0 or none is no limit. The panel
            // shows the traffic and alerts near the limit. At the limit, the edge proxy blocks
            // the visitors of the website until the next month (BandwidthBlocks).
            'limits.bandwidthBytes' => ['sometimes', 'integer', 'min:0', 'max:'.(1 << 50)],
            // The number of database servers of a customer with the plan, and the limits of
            // each database server with the plan. A request with none keeps the values of the
            // plan. A new plan gets 3 database servers, each with the vCPUs of a website, the
            // half of its memory and the half of its disk space.
            'databaseServers' => ['sometimes', 'integer', 'min:0', 'max:1000000'],
            // The total size of the mailboxes of a customer with the plan. A request with
            // none keeps the value of the plan. A new plan gets 10 GB.
            'mailStorageBytes' => ['sometimes', 'integer', 'min:0', 'max:'.(1024 ** 5)],
            // The number of DNS zones of a customer with the plan. A new plan gets 5.
            'dnsZones' => ['sometimes', 'integer', 'min:0', 'max:1000000'],
            // The number of named networks of a customer with the plan, in addition to the
            // network "default". 0 turns named networks off. A new plan gets 0.
            'networks' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            // The server group of the new websites of the plan (docs/server-groups.md).
            'serverGroupId' => ['sometimes', 'nullable', 'string', 'exists:server_groups,id'],
            'databaseLimits' => ['sometimes', 'array'],
            'databaseLimits.vcpus' => ['required_with:databaseLimits', 'numeric', 'gt:0', 'max:1024'],
            'databaseLimits.memoryBytes' => ['required_with:databaseLimits', 'integer', 'min:'.DatabaseServer::MIN_MEMORY],
            'databaseLimits.diskBytes' => ['required_with:databaseLimits', 'integer', 'min:'.DatabaseServer::MIN_DISK],
        ], [
            'databaseLimits.memoryBytes.min' => 'A database server needs 512 MB of memory or more.',
            'databaseLimits.diskBytes.min' => 'A database server needs 1 GB of disk space or more.',
        ]);

        return [
            'name' => $d['name'],
            'websites' => $d['websites'],
            'mailboxes' => $d['mailboxes'],
            'databases' => $d['databases'],
            'php_extensions' => $d['phpExtensions'],
            'limits' => array_merge($d['limits'], array_filter([
                'vcpus' => (float) $d['limits']['vcpus'],
                'memoryBytes' => (int) $d['limits']['memoryBytes'],
                'diskBytes' => (int) $d['limits']['diskBytes'],
                'diskIoBytesPerSecond' => (int) $d['limits']['diskIoBytesPerSecond'],
                'processes' => (int) $d['limits']['processes'],
                'diskIops' => isset($d['limits']['diskIops']) ? (int) $d['limits']['diskIops'] : null,
                'inodes' => isset($d['limits']['inodes']) ? (int) $d['limits']['inodes'] : null,
                'bandwidthBytes' => isset($d['limits']['bandwidthBytes']) ? (int) $d['limits']['bandwidthBytes'] : null,
            ], fn ($v) => $v !== null)),
            ...(isset($d['databaseServers']) ? ['database_servers' => $d['databaseServers']] : []),
            ...(isset($d['mailStorageBytes']) ? ['mail_storage_bytes' => $d['mailStorageBytes']] : []),
            ...(isset($d['dnsZones']) ? ['dns_zones' => $d['dnsZones']] : []),
            ...(isset($d['networks']) ? ['networks' => $d['networks']] : []),
            ...(array_key_exists('serverGroupId', $d) ? ['server_group_id' => $d['serverGroupId']] : []),
            // The switches and limits: a request can give only some of them.
            'features' => PlanFeatures::merge($d['features'] ?? [], $plan->features ?? []),
            ...WordPressDefaults::fromRequest($d),
            ...(isset($d['databaseLimits']) ? ['database_limits' => [
                'vcpus' => (float) $d['databaseLimits']['vcpus'],
                'memoryBytes' => (int) $d['databaseLimits']['memoryBytes'],
                'diskBytes' => (int) $d['databaseLimits']['diskBytes'],
            ]] : []),
        ];
    }

    /**
     * Gives a database server the limits of its plan, and sends the change to the agent. When
     * the job fails, the database server keeps its limits (JobOutcome): for example, the agent
     * does not make a disk smaller than the data on it.
     */
    public static function applyDatabaseLimits(JobDispatcher $jobs, DatabaseServer $server, Plan $plan): void
    {
        $previous = ['planId' => $server->plan_id, 'limits' => $server->limits];
        $server->update(['limits' => $plan->database_limits]);
        $jobs->dispatch($server->server, AgentAction::SetDatabaseServer, ['databaseServer' => $server->forAgent(), 'previous' => $previous], "Apply the limits of the plan to {$server->name}", databaseServer: $server);
    }

    /**
     * Gives a website the limits and the extensions of its plan, and sends the changes to the
     * agent. A website keeps only the extensions that the plan has. A new bandwidth limit can
     * start or end the bandwidth block of the website.
     *
     * @return list<AgentJob> the jobs of the change
     */
    public static function applyPlan(JobDispatcher $jobs, Website $website, Plan $plan, bool $limits = true, ?int $oldWorkers = null): array
    {
        $made = [];
        $extensions = array_values(array_intersect($website->extensions, $plan->php_extensions));
        $limitsChanged = $limits && $website->limits != $plan->limits;
        // $oldWorkers is the PHP worker limit of the plan before the change.
        $workersChanged = $oldWorkers !== null && PhpWorkers::of($website, $oldWorkers) !== PhpWorkers::of($website->setRelation('plan', $plan));
        $extensionsChanged = $extensions !== array_values($website->extensions);
        $oldMemory = (int) ($website->limits['memoryBytes'] ?? 0);
        $website->update(array_filter([
            'limits' => $limitsChanged ? $plan->limits : null,
            'extensions' => $extensionsChanged ? $extensions : null,
        ], fn ($v) => $v !== null));
        if ($limitsChanged) {
            $made[] = $jobs->dispatch($website->server, AgentAction::SetLimits, ['websiteId' => $website->id, 'unixUser' => $website->unix_user, 'limits' => $website->limits], 'Apply resource limits', $website);
            app(BandwidthBlocks::class)->sync($website);
        }
        if ($extensionsChanged || $workersChanged) {
            $made[] = self::applyRuntime($jobs, $website, $extensionsChanged ? 'Apply PHP extensions of the plan' : 'Apply PHP workers of the plan');
        } elseif ($limitsChanged) {
            $made[] = self::applyMemoryToPhpIni($jobs, $website, $oldMemory);
        }
        // A plan with no SSH shell turns off the shell of the website.
        $made[] = SessionAccess::revokeSsh($jobs, $website, $plan);

        return array_values(array_filter($made));
    }

    /**
     * A smaller memory limit can be less than a php.ini value, for example memory_limit. The
     * agent then writes the memory limit in the php.ini file in place of the value. A larger
     * memory limit can give the website its value again. In both cases, the website gets a new
     * container with the new file.
     */
    public static function applyMemoryToPhpIni(JobDispatcher $jobs, Website $website, int $oldMemoryBytes): ?AgentJob
    {
        if ($website->image?->isPhp() && PhpIni::memoryChangesFile((array) $website->php_ini, $oldMemoryBytes, (int) ($website->limits['memoryBytes'] ?? 0))) {
            return self::applyRuntime($jobs, $website, 'Apply the memory limit to php.ini');
        }

        return null;
    }

    private static function applyRuntime(JobDispatcher $jobs, Website $website, string $title): AgentJob
    {
        return $jobs->dispatch($website->server, AgentAction::SetRuntime, JobDispatcher::websitePayload($website) + [
            'previousImageId' => $website->image_id,
            'previousTag' => $website->currentTag(),
        ], $title, $website);
    }

    public static function present(Plan $p): array
    {
        return [
            'id' => $p->id,
            'name' => $p->name,
            // The reseller that made the plan. Null: a plan of the provider.
            'resellerId' => $p->reseller_id,
            'resellerName' => $p->reseller?->name,
            'limits' => $p->limits,
            'websites' => $p->websites,
            'mailboxes' => $p->mailboxes,
            // The total size of the mailboxes of a customer with the plan.
            'mailStorageBytes' => $p->mail_storage_bytes,
            // The number of databases of each database server with the plan.
            'databases' => $p->databases,
            'phpExtensions' => $p->php_extensions,
            // The number of database servers of a customer with the plan.
            'databaseServers' => $p->database_servers,
            // The limits of each database server with the plan.
            'databaseLimits' => $p->database_limits,
            // The number of DNS zones of a customer with the plan.
            'dnsZones' => $p->dns_zones,
            // The number of named networks of a customer with the plan, in addition to "default".
            'networks' => $p->networks ?? 0,
            // The server group of the new websites of the plan. Null: each server that is not reserved.
            'serverGroupId' => $p->server_group_id,
            // The plugins and the theme from WordPress.org of each new WordPress site of the plan.
            'wordpressDefaults' => WordPressDefaults::of($p),
            // The value of each switch and limit (GET /v1/plan-features).
            'features' => (object) PlanFeatures::values($p->features),
        ];
    }
}
