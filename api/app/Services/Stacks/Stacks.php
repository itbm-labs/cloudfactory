<?php

namespace App\Services\Stacks;

use App\Enums\AgentAction;
use App\Enums\DomainKind;
use App\Enums\Role;
use App\Enums\WebsiteStatus;
use App\Http\Controllers\Api\DatabaseServerController;
use App\Http\Controllers\Api\DeployController;
use App\Http\Controllers\Api\DomainController;
use App\Http\Controllers\Api\PlanController;
use App\Http\Controllers\Api\WebsiteController;
use App\Http\Resources\JobResource;
use App\Models\AgentJob;
use App\Models\Customer;
use App\Models\DatabaseServer;
use App\Models\Domain;
use App\Models\Image;
use App\Models\Network;
use App\Models\NetworkMember;
use App\Models\Plan as PlanModel;
use App\Models\Preview;
use App\Models\Project;
use App\Models\ProjectEnvironment;
use App\Models\Server;
use App\Models\StackMember;
use App\Models\User;
use App\Models\Website;
use App\Plans\Features\PhpWorkers;
use App\Plans\PlanAccess;
use App\Plans\PlanFeatures;
use App\Plans\ProviderNames;
use App\Services\Audit;
use App\Services\DatabaseEngines;
use App\Services\DatabaseServers;
use App\Services\Dns\Zones;
use App\Services\DomainPolicy;
use App\Services\JobDispatcher;
use App\Services\Mesh;
use App\Services\Networks;
use App\Services\Placement;
use App\Services\Plugins\Hooks;
use App\Services\Previews;
use App\Services\Projects\Projects;
use App\Services\Projects\Variables;
use App\Services\Secrets\Secrets;
use App\Services\Storage\StorageWebsites;
use App\Services\WebsiteCopy;
use App\Services\WebsiteRemoval;
use App\Services\WordPressPublish;
use App\Validation\Input;
use App\Validation\InputRules;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Stacks (docs/stacks.md): a stack file makes or changes the websites, the database servers and
 * the network of one project of one customer in one step.
 *
 * - plan() reads and checks all of the file, the names, the plan limits and the references
 *   first. It writes nothing. A preview shows its result.
 * - apply() plans again in one transaction under the locks of the customer, then makes the rows.
 *   JobDispatcher sends each job to the agent after the commit. If a check fails, the panel
 *   makes nothing.
 * - A name in the file finds only a resource of the selected customer. A second apply finds the
 *   members by name (stack_members). It removes only members that the stack made, and only
 *   with "prune".
 * - The values of the environment variables go only to the websites (encrypted). The project
 *   keeps the file with null in place of each value. The answers have the names only.
 * - A stack website uses the existing paths: CreateWebsite, SetRuntime, the plan jobs and the
 *   Git settings. The panel never starts a deploy, adds an image or reads a repository.
 */
final class Stacks
{
    /** The largest number of websites in one stack file. */
    public const MAX_WEBSITES = 20;

    /** The largest number of database servers in one stack file. */
    public const MAX_DATABASE_SERVERS = 10;

    /** The largest stack file: 256 KiB of JSON. */
    public const MAX_BYTES = 262144;

    /** The largest body of a request of the stacks: the stack file and the other fields. */
    public const MAX_BODY_BYTES = 2 * self::MAX_BYTES;

    /**
     * The name of a member: the rule of the short name of a private website or a worker, with
     * /D. The file comes from the raw body, so the middleware does not trim it, and "$" must not
     * match before a final line feed.
     */
    public const MEMBER_NAME = WebsiteController::SHORT_NAME.'D';

    /** The name of the network of a file: the rule of Network::NAME, with /D (MEMBER_NAME). */
    public const NETWORK_NAME = Network::NAME.'D';

    /** The environment of the project when the request and the stack give none. */
    public const DEFAULT_ENVIRONMENT = 'production';

    /** The largest interval of the branch check, as in the deploy settings. */
    public const MAX_CHECK_MINUTES = DeployController::MAX_CHECK_MINUTES;

    /** The words of each group of changed fields, for the reason of a row. */
    private const CHANGE_WORDS = [
        'environment' => 'the environment variables',
        'git' => 'the deploy settings',
        'runtime' => 'the runtime settings',
        'application' => 'the application',
        'plan' => 'the plan',
        'network' => 'the network',
        'projectEnvironment' => 'the environment of the project',
    ];

    /** The fields of PUT /v1/websites/{id}/runtime in a stack file. A change starts a new container. */
    private const RUNTIME_FIELDS = ['command', 'installCommand', 'documentRoot'];

    public function __construct(private JobDispatcher $jobs, private Projects $projects, private DomainPolicy $domains) {}

    /** What an apply would do. Writes nothing, calls no plugin and sends no job. */
    public function preview(Request $request, Customer $customer, StackRequest $input): Plan
    {
        $user = $request->user();
        self::refuseScope($user, $input->stack);
        $errors = new Errors;
        $file = StackFile::parse($input->stack, $errors);
        $plan = $this->plan($user, $customer, $input, $file, $errors);
        self::refuseRowScope($user, $plan);
        if (self::starts($plan) && $customer->isSuspended()) {
            $errors->add('customerId', 'This customer is suspended. Lift the suspension first.');
        }

        return $plan;
    }

    /**
     * Makes and changes the members of the stack.
     *
     * @return array{project: Project, plan: Plan, jobs: list<AgentJob>}
     */
    public function apply(Request $request, Customer $customer, StackRequest $input): array
    {
        $user = $request->user();
        self::refuseScope($user, $input->stack);
        $errors = new Errors;
        $file = StackFile::parse($input->stack, $errors);
        $plan = $this->plan($user, $customer, $input, $file, $errors);
        self::refuseRowScope($user, $plan);
        $errors->throwIfAny();
        abort_if(self::starts($plan) && $customer->isSuspended(), 409, 'This customer is suspended. Lift the suspension first.');
        // The Unix users of the new websites: the references and the plugins need the network
        // names before the transaction.
        $unixUsers = [];
        foreach ($plan->members as $row) {
            if ($row->type === StackMember::WEBSITE && $row->action === Member::ADD) {
                $unixUsers[$row->name] = self::newUnixUser($row, $unixUsers);
            }
        }
        $this->hooks($user, $customer, $plan, $unixUsers);

        $made = [];
        [$project, $plan, $jobs] = DB::transaction(function () use ($request, $user, $customer, $input, $file, $unixUsers, &$made) {
            // State can change between the first plan and the locks: the panel plans again.
            $customer = Customer::lockForLimits($customer->id);
            $errors = new Errors;
            $plan = $this->plan($user, $customer, $input, $file, $errors, $unixUsers);
            self::refuseRowScope($user, $plan);
            $errors->throwIfAny();
            abort_if(self::starts($plan) && $customer->isSuspended(), 409, 'This customer is suspended. Lift the suspension first.');
            foreach ($plan->members as $row) {
                abort_if($row->type === StackMember::WEBSITE && $row->action === Member::ADD && ! isset($unixUsers[$row->name]), 409,
                    'The members of the stack changed while the panel checked the file. Apply the stack again.');
            }

            return $this->write($request, $customer, $plan, $file, $made);
        });

        // After the commit: the DNS records of the new domains, and the audit log. The audit log
        // has the names of the members, never a value.
        foreach ($made['public'] ?? [] as $website) {
            app(Zones::class)->websiteDomainAdded($website, $website->name);
        }
        foreach ($made['audit'] ?? [] as [$action, $target]) {
            Audit::record($request, $action, $target, $customer->id);
        }
        $names = fn (string ...$actions) => implode(', ', array_map(fn (Member $m) => $m->name, $plan->withAction(...$actions))) ?: 'none';
        Audit::record($request, 'Applied stack', "{$project->name} ({$plan->environmentName}): added {$names(Member::ADD, Member::RETRY)}; changed {$names(Member::CHANGE)}; removed {$names(Member::REMOVE)}", $customer->id);

        return ['project' => $project, 'plan' => $plan, 'jobs' => $jobs];
    }

    /** The stack of a project for GET /v1/projects/{id}/stack: the stored file and the state of each member. */
    public static function state(Request $request, Project $project): array
    {
        $links = $project->stackMembers()->with(['website.projectEnvironment', 'databaseServer.projectEnvironment', 'network'])->get();

        return [
            'projectId' => $project->id,
            'appliedAt' => $project->stack_applied_at?->toIso8601String(),
            'environment' => $project->stack_applied_at ? self::currentEnvironment($links) : null,
            // The stored form: null in place of each value of a variable.
            'file' => is_array($project->stack_source) ? StackFile::objects($project->stack_source) : null,
            'members' => $links->map(function (StackMember $link) use ($request) {
                $resource = $link->resource();
                $jobs = match ($link->type) {
                    StackMember::WEBSITE => AgentJob::where('website_id', $link->website_id),
                    StackMember::DATABASE_SERVER => AgentJob::where('database_server_id', $link->database_server_id),
                    default => null,
                };
                $job = $jobs?->latest()->orderByDesc('id')->first();

                return [
                    'type' => $link->type,
                    'name' => $link->name,
                    'id' => $resource?->id,
                    'resourceName' => $resource?->name,
                    'status' => match (true) {
                        $resource instanceof Website => $resource->status->value,
                        $resource instanceof DatabaseServer => $resource->status,
                        default => null,
                    },
                    'job' => $job ? ['id' => $job->id, 'title' => $job->title, 'state' => $job->state->value, 'error' => JobResource::errorFor($request, $job)] : null,
                ];
            })->values()->all(),
        ];
    }

    /**
     * Reads, checks and decides. Writes nothing. Each check adds its errors to $errors at the
     * path of the value in the file, so that the answer has all errors of the file.
     *
     * @param  array<string, string>  $unixUsers  the Unix users of the new websites, by key (apply only)
     */
    private function plan(User $user, Customer $customer, StackRequest $input, StackFile $file, Errors $errors, array $unixUsers = []): Plan
    {
        $admin = $user->isAdministrator();
        // 1. The project: only a project of the selected customer.
        $project = Project::where(['customer_id' => $customer->id, 'name' => $input->project])->first();
        // 2. The members that the stack made, by type and name.
        $links = $project
            ? $project->stackMembers()->with(['website.image', 'website.server', 'website.gitSource', 'website.projectEnvironment', 'website.plan', 'website.domains', 'databaseServer.server', 'databaseServer.plan', 'databaseServer.projectEnvironment', 'network'])->get()
            : collect();
        $links = $links->filter(fn (StackMember $link) => $link->resource() !== null)->values();
        $linked = $links->keyBy(fn (StackMember $link) => $link->type.':'.$link->name);
        $previous = is_array($project?->stack_source) ? $project->stack_source : [];
        // 3. The environment.
        $environmentName = $input->environment ?? self::currentEnvironment($links) ?? self::DEFAULT_ENVIRONMENT;
        $environment = $project?->environments()->where('name', $environmentName)->first();
        if ($project && ! $environment && $project->environments()->count() >= Project::MAX_ENVIRONMENTS) {
            $errors->add('environment', 'A project can have '.Project::MAX_ENVIRONMENTS.' environments.');
        }
        $plan = new Plan($input->project, $project, $environmentName, $environment, $input->prune, $errors);

        // 4. The network of the file, and the network of the previous file.
        $network = $file->network !== null ? Network::where(['customer_id' => $customer->id, 'name' => $file->network])->first() : null;
        $networkRow = null;
        if ($file->network !== null) {
            $networkRow = $plan->add(new Member(StackMember::NETWORK, $file->network, $network ? Member::UNCHANGED : Member::ADD,
                $network ? "The network {$file->network} has each member of the stack." : "The customer has no network {$file->network}. The apply makes it.",
                resource: $network, work: ['network' => $network, 'stackMade' => $network && $links->contains('network_id', $network->id)]));
        }
        $previousNetwork = $plan->previousNetwork = self::previousNetwork($customer, $previous, $links, $network);
        $inNetwork = $network ? NetworkMember::where('network_id', $network->id)->get() : collect();
        $inPrevious = $previousNetwork ? NetworkMember::where('network_id', $previousNetwork->id)->get() : collect();
        $leaves = 0;
        $membership = function (Website|DatabaseServer|null $model) use ($network, $file, $inNetwork, $previousNetwork, $inPrevious, &$leaves): ?array {
            if (! $model) {
                return null;
            }
            $column = $model instanceof DatabaseServer ? 'database_server_id' : 'website_id';
            $join = $file->network !== null && (! $network || ! $inNetwork->contains($column, $model->id));
            $leave = $previousNetwork && $inPrevious->contains($column, $model->id);
            $leaves += (int) $leave;

            return $join || $leave ? ['field' => 'network', 'from' => $leave ? $previousNetwork->name : null, 'to' => $file->network] : null;
        };
        $models = [];

        // 5. The database servers, in the order of the file.
        foreach ($file->databaseServers as $key => $spec) {
            $key = (string) $key;
            $path = "databaseServers.{$key}";
            $server = $linked->get(StackMember::DATABASE_SERVER.':'.$key)?->databaseServer;
            $models[$key] = $server;
            $engine = is_string($spec['engine'] ?? null) && ! $errors->has("{$path}.engine") ? $spec['engine'] : null;
            $planModel = $errors->has("{$path}.plan") ? null : $this->planNamed($user, $customer, $spec['plan'] ?? null, "{$path}.plan", $errors, $server?->plan_id);
            if ($server) {
                $changes = [];
                if ($engine !== null && $engine !== $server->engine) {
                    $errors->add("{$path}.engine", 'The engine of a database server cannot change. Give the member a different name. An apply with prune then removes the old database server.');
                }
                if (isset($spec['version']) && ! $errors->has("{$path}.version") && $spec['version'] !== $server->engine_version) {
                    $errors->add("{$path}.version", 'The version of a database server cannot change with a stack.');
                }
                if ($server->status === DatabaseServer::MOVING) {
                    $errors->add($path, "The database server {$server->name} moves to a different server now. Try again when the move is complete.");
                }
                if ($server->status === DatabaseServer::REMOVING) {
                    $errors->add($path, "The panel removes the database server {$server->name} now. Try again when the removal is complete.");
                }
                if ($planModel && $planModel->id !== $server->plan_id) {
                    $count = $server->databases()->count();
                    if ($count > $planModel->databases) {
                        $errors->add("{$path}.plan", "The {$planModel->name} plan allows {$planModel->databases} databases in a database server. This database server has {$count}.");
                    }
                    if ($server->status !== DatabaseServer::FAILED && $planModel->database_limits != $server->limits && DatabaseServerController::hasOpenChange($server)) {
                        $errors->add("{$path}.plan", "A change of the database server {$server->name} is in progress. Try again when it is complete.");
                    }
                    $changes[] = ['field' => 'plan', 'from' => $server->plan?->name, 'to' => $planModel->name];
                }
                if ($server->project_environment_id === null || $server->project_environment_id !== $environment?->id) {
                    $changes[] = ['field' => 'projectEnvironment', 'from' => $server->projectEnvironment?->name, 'to' => $environmentName];
                }
                if ($change = $membership($server)) {
                    $changes[] = $change;
                }
                $failed = $server->status === DatabaseServer::FAILED;
                $plan->add(new Member(StackMember::DATABASE_SERVER, $key, $failed ? Member::RETRY : ($changes ? Member::CHANGE : Member::UNCHANGED),
                    $failed ? 'The panel could not make this database server. The apply makes it again.'
                        : ($changes ? 'The file changes '.self::words($changes).' of this database server.' : 'The file does not change this database server.'),
                    changes: $changes, resource: $server, work: ['model' => $server, 'plan' => $planModel && $planModel->id !== $server->plan_id ? $planModel : null]));

                continue;
            }
            // A new database server: the checks of POST /v1/database-servers. A database server
            // that a person made, or a different stack made, is never adopted.
            if ($customer->databaseServers()->where('name', $key)->exists()) {
                $errors->add($path, "This customer has a database server with the name {$key} that the stack did not make. Use a different name.");
            }
            $errors->at($path, fn () => DatabaseServerController::refuseWebsiteName($customer, $key));
            $version = $engine !== null && ! $errors->has("{$path}.version") ? $errors->at("{$path}.version", fn () => DatabaseEngines::versionFor($engine, $spec['version'] ?? null, "{$path}.version")) : null;
            $plan->add(new Member(StackMember::DATABASE_SERVER, $key, Member::ADD,
                "The stack has no member {$key}. The apply makes a ".($engine !== null ? DatabaseEngines::label($engine).' ' : '').'database server.',
                work: ['model' => null, 'plan' => $planModel ?? $customer->plan, 'engine' => $engine, 'version' => $version]));
        }

        // 6. The websites, in the order of the file.
        $domains = [];
        foreach ($file->websites as $key => $spec) {
            $key = (string) $key;
            $path = "websites.{$key}";
            $site = $linked->get(StackMember::WEBSITE.':'.$key)?->website;
            $models[$key] = $site;
            $kind = in_array($spec['kind'] ?? null, Website::KINDS, true) ? $spec['kind'] : null;
            $imageField = array_key_exists('runtime', $spec) ? "{$path}.runtime" : "{$path}.image";
            $image = $this->imageOf($customer, $spec, $path, $errors);
            $planModel = $errors->has("{$path}.plan") ? null : $this->planNamed($user, $customer, $spec['plan'] ?? null, "{$path}.plan", $errors, $site?->plan_id);
            $work = ['model' => $site, 'spec' => $spec, 'kind' => $site ? ($site->kind ?? Website::PUBLIC) : $kind, 'image' => $site ? $site->image : $image];
            $changes = [];
            if ($site) {
                if ($kind !== null && $kind !== ($site->kind ?? Website::PUBLIC)) {
                    $errors->add("{$path}.kind", 'The kind of a website cannot change. Give the member a different name. An apply with prune then removes the old website.');
                }
                if (is_string($spec['domain'] ?? null) && ! $errors->has("{$path}.domain") && $site->isPublic() && $spec['domain'] !== $site->name) {
                    $errors->add("{$path}.domain", 'The domain of a public website cannot change with a stack. Give the member a different name.');
                }
                if ($image && $image->id !== $site->image_id && ! self::sameRuntime($site->image, $spec)) {
                    $what = array_key_exists('runtime', $spec) ? 'runtime' : 'image';
                    $errors->add($imageField, "The {$what} of a website cannot change with a stack. Change it on the website (PUT /v1/websites/{id}/runtime), then change the file.");
                }
                if ($site->status === WebsiteStatus::Moving) {
                    $errors->add($path, "The website {$site->name} moves to a different server now. Try again when the move is complete.");
                }
                $work['before'] = Variables::forWebsite($site);
                $work['plan'] = $planModel && $planModel->id !== $site->plan_id ? $planModel : null;
                // The PHP worker limit of the current plan, for PlanController::applyPlan.
                $work['oldWorkers'] = PhpWorkers::limitOf($site->plan);
            } else {
                // A new website: the checks of POST /v1/websites.
                $work['plan'] = $planModel ?? $customer->plan;
                if ($image) {
                    $errors->at($imageField, fn () => WebsiteController::refuseImage($image, $customer, $user, 'image'));
                }
                $work['server'] = null;
                if ($image && ! $errors->has("{$path}.plan") && ! $errors->has($imageField)) {
                    $server = $errors->at($path, fn () => Placement::forWebsite($work['plan'], $image, $admin));
                    if ($server === null && ! $errors->has($path)) {
                        $errors->add($path, 'No server can get a new website now. An administrator must add a server with the web role, or turn on "Accept new websites" for a server.');
                    }
                    if ($server) {
                        $errors->at($imageField, fn () => WebsiteController::refuseImageOnServer($image, $server, 'image'));
                        if ($kind !== null && $kind !== Website::PUBLIC && ! Networks::supportsWebsites($server)) {
                            $errors->add("{$path}.kind", "The agent on the server {$server->name} did not report that it can operate a ".Website::KIND_NAMES[$kind].'. Update the agent of the server, then try again.');
                        }
                    }
                    $work['server'] = $server;
                }
                if ($kind === Website::PUBLIC && is_string($spec['domain'] ?? null) && ! $errors->has("{$path}.domain")) {
                    $this->checkDomain($spec['domain'], $customer, "{$path}.domain", $errors, $domains);
                }
                if (isset($unixUsers[$key])) {
                    $work['unixUser'] = $unixUsers[$key];
                }
                $work['name'] = $kind === Website::PUBLIC && is_string($spec['domain'] ?? null) ? $spec['domain']
                    : (isset($unixUsers[$key]) ? Networks::websiteName($unixUsers[$key]).Networks::DOMAIN : $key);
            }
            if ($work['image'] && $work['kind'] !== null) {
                self::checkRuntimeFields($spec, $work['kind'], $work['image'], $path, $errors);
            }
            if (array_key_exists('git', $spec) && ! $errors->has("{$path}.git")) {
                $errors->at("{$path}.git", fn () => PlanFeatures::requireFor($customer, 'git_deploys', $work['plan'] ?? $site?->plan ?? $customer->plan));
                if ($work['image'] && ! $errors->has("{$path}.git")) {
                    $draft = $site ?? self::draft($key, $work['image']);
                    $work['git'] = $errors->below("{$path}.git", fn () => DeployController::sourceValues($draft, $spec['git']));
                    if ($site && $work['git'] !== null) {
                        array_push($changes, ...self::gitChanges($site, $work['git']));
                    }
                }
            }
            if ($site) {
                [$fieldChanges, $work['fields']] = self::fieldChanges($site, $spec, $work['plan']);
                array_push($changes, ...$fieldChanges);
                if ($site->project_environment_id === null || $site->project_environment_id !== $environment?->id) {
                    $changes[] = ['field' => 'projectEnvironment', 'from' => $site->projectEnvironment?->name, 'to' => $environmentName];
                }
                if ($change = $membership($site)) {
                    $changes[] = $change;
                }
            }
            $work['changes'] = $changes;
            $plan->add(new Member(StackMember::WEBSITE, $key, Member::ADD, '', resource: $site, work: $work));
        }

        // 7. The host and the port of each member, and the server of each new database server.
        $targets = [];
        foreach ($plan->members as $row) {
            if ($row->type === StackMember::WEBSITE) {
                $targets[$row->name] = $row->work['model']
                    ? ['host' => (string) Networks::hostOf($row->work['model']), 'port' => (string) Networks::WEBSITE_PORT]
                    : (isset($row->work['unixUser']) ? ['host' => Networks::websiteName($row->work['unixUser']).Networks::DOMAIN, 'port' => (string) Networks::WEBSITE_PORT] : null);
            }
            if ($row->type !== StackMember::DATABASE_SERVER || ! in_array($row->action, [Member::ADD, Member::CHANGE, Member::UNCHANGED, Member::RETRY], true)) {
                continue;
            }
            $engine = $row->work['engine'] ?? $row->work['model']?->engine;
            $targets[$row->name] = [
                'host' => (string) ($row->work['model'] ? Networks::hostOf($row->work['model']) : Networks::host($row->name)),
                'port' => $engine !== null ? (string) Networks::portOf($engine) : '',
            ];
            if ($row->action === Member::ADD && $engine !== null) {
                $row->work['host'] = $this->databaseHost($admin, $customer, $plan, $engine, "databaseServers.{$row->name}.engine", $errors);
            }
        }

        // 8. and 9. The references, the variables and the totals of each website.
        $default = NetworkMember::whereIn('network_id', Network::where(['customer_id' => $customer->id, 'is_default' => true])->select('id'))->get();
        $context = [
            'file' => $file, 'previous' => $previous, 'targets' => $targets, 'models' => $models, 'default' => $default,
            'project' => $project, 'environment' => $environment,
            'projectVariables' => $project?->variables() ?? [], 'environmentVariables' => $environment?->variables() ?? [],
        ];
        foreach ($plan->members as $row) {
            if ($row->type === StackMember::WEBSITE) {
                $this->planVariables($row, $context, $errors);
            }
        }

        // 10. The limits, with all new members of the file. A retry row has its record.
        $count = fn (string $type) => count(array_filter($plan->members, fn (Member $m) => $m->type === $type && $m->action === Member::ADD));
        if (($websites = $count(StackMember::WEBSITE)) > 0) {
            $errors->at('websites', fn () => WebsiteController::checkWebsiteLimit($customer, $websites, 'websites'));
        }
        if (($databaseServers = $count(StackMember::DATABASE_SERVER)) > 0) {
            $errors->at('databaseServers', fn () => DatabaseServers::checkLimit($customer, 'databaseServers', $databaseServers));
        }
        if ($networkRow?->action === Member::ADD) {
            $errors->at('network', fn () => Networks::checkLimit($customer, 1, 'network'));
        }
        $joins = $network ? collect($plan->members)->contains(fn (Member $m) => in_array($m->type, [StackMember::WEBSITE, StackMember::DATABASE_SERVER], true)
            && ($m->action === Member::ADD || collect($m->changes)->contains(fn (array $c) => $c['field'] === 'network' && $c['to'] !== null))) : false;
        if ($networkRow && $networkRow->action === Member::UNCHANGED && $joins) {
            $networkRow->action = Member::CHANGE;
            $networkRow->reason = $networkRow->work['stackMade']
                ? "Members of the stack join the network {$file->network}."
                : "The members join the network {$file->network}. The stack did not make it, so it never removes it.";
        }
        if ($previousNetwork && $leaves > 0 && ! $links->contains('network_id', $previousNetwork->id)) {
            $plan->add(new Member(StackMember::NETWORK, $previousNetwork->name, Member::CHANGE,
                "The members of the stack leave the network {$previousNetwork->name}. The stack did not make it, so it does not remove it.",
                resource: $previousNetwork, work: ['network' => $previousNetwork]));
        }

        // 11. The members that the stack made and that the file does not have. A network is
        // found by its ID, not by the name of its link: a person can rename a network.
        foreach ($links as $link) {
            $inFile = match ($link->type) {
                StackMember::WEBSITE => array_key_exists($link->name, $file->websites),
                StackMember::DATABASE_SERVER => array_key_exists($link->name, $file->databaseServers),
                default => $network !== null && $link->network_id === $network->id,
            };
            if (! $inFile) {
                $this->planRemoval($plan, $link, $input->prune, $errors);
            }
        }

        return $plan;
    }

    /**
     * Steps 8 and 9 for one website: the references, the variables to set, keep and remove, the
     * total with the shared variables of the project, and the action of the row.
     *
     * @param  array{file: StackFile, previous: array, targets: array<string, array{host: string, port: string}|null>, models: array<string, Website|DatabaseServer|null>, default: Collection<int, NetworkMember>, project: ?Project, environment: ?ProjectEnvironment, projectVariables: array<string, string>, environmentVariables: array<string, string>}  $context
     */
    private function planVariables(Member $row, array $context, Errors $errors): void
    {
        $key = $row->name;
        $path = "websites.{$key}";
        $site = $row->work['model'];
        $spec = $row->work['spec'];
        $file = $context['file'];
        $fileEnvironment = is_array($spec['environment'] ?? null) ? $spec['environment'] : [];
        $current = $site?->variables() ?? [];
        $own = $current;
        $set = $keep = $remove = [];
        // True when a value refers to a new website whose network name the panel does not know
        // yet (a preview): the value changes.
        $unknown = false;
        // While the storage of the website is on, the storage sets these names (docs/storage.md).
        $storage = $site ? StorageWebsites::namesFor($site) : [];
        foreach ($fileEnvironment as $name => $value) {
            $name = (string) $name;
            $at = "{$path}.environment.{$name}";
            if ($errors->has($at)) {
                continue;
            }
            if (in_array($name, $storage, true)) {
                $errors->add($at, "The storage of the website sets {$name}. Remove the variable from the file, or turn off the storage of the website.");

                continue;
            }
            if ($value === null) {
                if (! array_key_exists($name, $current)) {
                    $errors->add($at, 'Give a value. The website has no value for this variable.');
                }
                $keep[] = $name;

                continue;
            }
            $set[] = $name;
            $resolvable = true;
            foreach (References::scan($value)['refs'] as $ref) {
                $target = $ref['name'];
                $error = match (true) {
                    ! array_key_exists($target, $file->websites) && ! array_key_exists($target, $file->databaseServers) => "The value refers to the member {$target}. The stack has no website or database server with this name.",
                    ($file->websites[$target]['kind'] ?? null) === Website::WORKER => "The member {$target} is a worker. A worker serves no HTTP, so no member can connect to it.",
                    $target === $key => 'The value refers to the website itself. A website does not connect to itself through a network.',
                    ! self::shareNetwork($site, $context['models'][$target] ?? null, $file, $context['default']) => "The website {$key} and the member {$target} are in no network together. Add network to the stack file.",
                    default => null,
                };
                if ($error !== null) {
                    $errors->add($at, $error);
                    $resolvable = false;
                } elseif (($context['targets'][$target] ?? null) === null) {
                    $unknown = true;
                    $resolvable = false;
                }
            }
            if ($resolvable) {
                $value = References::resolve($value, $context['targets']);
                if (! Input::valid('envValue', $value)) {
                    $errors->add($at, 'The value is longer than 4096 characters after the panel puts in the references.');
                }
            }
            $own[$name] = $value;
        }
        // The stack owns only the names that it set: a name of the previous file that the new
        // file does not have goes. A name that a person set by hand stays.
        $previousEnvironment = $context['previous']['websites'][$key]['environment'] ?? [];
        foreach (is_array($previousEnvironment) ? array_keys($previousEnvironment) : [] as $name) {
            $name = (string) $name;
            if (! array_key_exists($name, $fileEnvironment) && array_key_exists($name, $current)) {
                $remove[] = $name;
                unset($own[$name]);
            }
        }
        ksort($own);
        $row->environment = ['set' => $set, 'keep' => $keep, 'remove' => $remove];
        $row->work['own'] = $own;
        $merged = Variables::merge($context['projectVariables'], $context['environmentVariables'], $own);
        $errors->at("{$path}.environment", fn () => Variables::checkCount($site ?? self::draft($row->work['name'] ?? $key, $row->work['image']), $merged, 'environment'));

        if (! $site) {
            $row->reason = "The stack has no member {$key}. The apply makes a ".Website::KIND_NAMES[$row->work['kind'] ?? Website::PUBLIC].'.';

            return;
        }
        $changes = $row->work['changes'];
        if ($own !== $current || $unknown) {
            array_unshift($changes, ['field' => 'environment', 'from' => null, 'to' => null]);
        }
        $failed = $site->status === WebsiteStatus::Failed;
        $runtime = collect($changes)->contains(fn (array $c) => in_array($c['field'], self::RUNTIME_FIELDS, true));
        // The previews of the website follow it in the apply (write(), step 8).
        $moves = $context['environment'] === null || $site->project_environment_id !== $context['environment']->id;
        if ($moves || (! $failed && ($runtime || $merged !== $row->work['before']))) {
            self::checkPreviews($site, $own, $context, "{$path}.environment", $errors);
        }
        $row->changes = $changes;
        $row->work['runtime'] = $runtime;
        $row->restart = ! $failed && ($runtime || $unknown || $merged !== $row->work['before']);
        $row->action = $failed ? Member::RETRY : ($changes ? Member::CHANGE : Member::UNCHANGED);
        $row->reason = $failed
            ? 'The panel could not make this website. The apply makes it again.'
            : ($changes ? 'The file changes '.self::words($changes).' of this website.' : 'The file does not change this website.');
    }

    /** Step 11 for one member that the stack made and that the file does not have. */
    private function planRemoval(Plan $plan, StackMember $link, bool $prune, Errors $errors): void
    {
        $resource = $link->resource();
        $network = $link->type === StackMember::NETWORK;
        // A network row has the current name of the network: a person can rename it.
        $name = $resource instanceof Network ? $resource->name : $link->name;
        if (! $prune) {
            $plan->add(new Member($link->type, $name, Member::KEEP, $network
                ? "The file does not name the network {$name}. The apply keeps it, because prune is false."
                : "The file has no member {$name}. The apply keeps it, because prune is false.", resource: $resource));

            return;
        }
        $path = match ($link->type) {
            StackMember::WEBSITE => "websites.{$link->name}",
            StackMember::DATABASE_SERVER => "databaseServers.{$link->name}",
            default => 'network',
        };
        // The checks of DELETE /v1/database-servers/{id} and DELETE /v1/websites/{id}.
        if ($resource instanceof DatabaseServer) {
            $databases = $resource->databases()->count();
            $users = $resource->users()->count();
            if ($databases > 0) {
                $errors->add($path, "The database server {$resource->name} has {$databases} ".($databases === 1 ? 'database' : 'databases').'. Remove the databases first, or keep the member in the file.');
            } elseif ($users > 0) {
                $errors->add($path, "The database server {$resource->name} has {$users} database ".($users === 1 ? 'user' : 'users').'. Remove the database users first, or keep the member in the file.');
            }
            if ($resource->status === DatabaseServer::MOVING) {
                $errors->add($path, "The database server {$resource->name} moves to a different server now. Try again when the move is complete.");
            } elseif (DatabaseServerController::hasOpenChange($resource)) {
                $errors->add($path, "A change of the database server {$resource->name} is in progress. Try again when it is complete.");
            }
        }
        if ($resource instanceof Website && $resource->status === WebsiteStatus::Moving) {
            $errors->add($path, "The website {$resource->name} moves to a different server now. Try again when the move is complete.");
        }
        // The job that makes a staging copy or a clone reads the files and the databases of the website.
        if ($resource instanceof Website && WebsiteCopy::copyingFrom($resource)) {
            $errors->add($path, "The panel makes a staging copy or a clone of the website {$resource->name} now. Try again when it is complete.");
        }
        if ($resource instanceof Website && WordPressPublish::running($resource)) {
            $errors->add($path, "The panel publishes a staging copy to or from the website {$resource->name} now. Try again when it is complete.");
        }
        // The removal of a network removes all its members from it. A person or a different
        // stack can add members to a network that the stack made: prune does not remove them.
        if ($resource instanceof Network && ($outside = self::outsideMembers($resource, $link->project_id)) !== []) {
            $more = count($outside) > 5 ? ' and '.(count($outside) - 5).' more' : '';
            $errors->add($path, "The network {$name} has members that the stack did not make: ".implode(', ', array_slice($outside, 0, 5))."{$more}. Remove them from the network first, or apply without prune.");
        }
        $plan->add(new Member($link->type, $name, Member::REMOVE, $network
            ? "The file does not name the network {$name}. prune is true, so the apply removes it."
            : "The file has no member {$name}. prune is true, so the apply removes it.", resource: $resource, work: ['model' => $resource]));
    }

    /**
     * Makes the rows and the jobs of a checked plan. The caller runs this in the transaction,
     * after the plan under the locks. The jobs reach the agents after the commit.
     *
     * @param  array{public?: list<Website>, audit?: list<array{0: string, 1: string}>}  $made  what the caller does after the commit
     * @return array{0: Project, 1: Plan, 2: list<AgentJob>}
     */
    private function write(Request $request, Customer $customer, Plan $plan, StackFile $file, array &$made): array
    {
        $audit = [];
        // 1. The project and the environment.
        $project = $plan->project;
        if (! $project) {
            $project = Project::create(['customer_id' => $customer->id, 'name' => $plan->projectName, 'description' => '']);
            $audit[] = ['Created project', $project->name];
        }
        $environment = $plan->environment;
        if (! $environment) {
            $environment = $project->environments()->create(['name' => $plan->environmentName]);
            if ($plan->project) {
                $audit[] = ['Added project environment', "{$project->name}: {$environment->name}"];
            }
        }
        $previousNetwork = $plan->previousNetwork;
        $link = fn (string $type, string $name, array $ids) => StackMember::create(['project_id' => $project->id, 'type' => $type, 'name' => $name, ...$ids]);

        // 2. The network.
        $network = null;
        $networkRow = $file->network !== null ? $plan->member(StackMember::NETWORK, $file->network) : null;
        if ($networkRow?->action === Member::ADD) {
            // A person renamed a network that the stack made: its link has the name of the file
            // still. The link gets the current name of the network, so that the name is free
            // for the link of the new network.
            StackMember::where(['project_id' => $project->id, 'type' => StackMember::NETWORK, 'name' => $file->network])->with('network')->get()
                ->each(fn (StackMember $old) => $old->update(['name' => $old->network->name]));
            $network = Network::create(['customer_id' => $customer->id, 'name' => $file->network, 'is_default' => false]);
            $link(StackMember::NETWORK, $file->network, ['network_id' => $network->id]);
            $audit[] = ['Created network', $network->name];
        } elseif ($networkRow) {
            $network = $networkRow->work['network'];
        }

        // 3. The new database servers. The values of the references were resolved by the plan.
        $newDatabaseServers = [];
        foreach ($plan->members as $row) {
            if ($row->type !== StackMember::DATABASE_SERVER || $row->action !== Member::ADD) {
                continue;
            }
            $server = DatabaseServers::make($customer, $row->work['host'], $row->work['engine'], $row->work['plan'], $row->name, field: "databaseServers.{$row->name}.engine", version: $row->work['version']);
            // The column is not fillable (ProjectController::databaseServer).
            $server->forceFill(['project_environment_id' => $environment->id])->save();
            $link(StackMember::DATABASE_SERVER, $row->name, ['database_server_id' => $server->id]);
            $row->work['model'] = $server;
            $newDatabaseServers[] = $server;
            $audit[] = ['Created database server', "{$customer->name} {$server->name}"];
        }

        // 4. The new websites, by the same code as POST /v1/websites.
        $newWebsites = [];
        foreach ($plan->members as $row) {
            if ($row->type !== StackMember::WEBSITE || $row->action !== Member::ADD) {
                continue;
            }
            $spec = $row->work['spec'];
            $kind = $row->work['kind'];
            $domain = $kind === Website::PUBLIC ? DomainController::newDomain($this->domains, $request, $customer->id, $row->work['name'], DomainKind::Primary) : null;
            $website = WebsiteController::newWebsite($customer, $row->work['plan'], $row->work['image'], $row->work['server'], $kind, $row->work['name'], $row->work['unixUser'], [
                ...array_intersect_key($spec, array_flip(['command', 'installCommand', 'documentRoot', 'application'])),
                'environment' => $row->work['own'],
                'projectEnvironmentId' => $environment->id,
                'domain' => $domain,
            ]);
            if (isset($row->work['git'])) {
                DeployController::saveSource($website, $spec['git'], $request);
            }
            $link(StackMember::WEBSITE, $row->name, ['website_id' => $website->id]);
            $row->work['model'] = $website;
            $newWebsites[] = $website;
            if ($website->isPublic()) {
                $made['public'][] = $website;
            }
            $audit[] = ['Created website', $website->name];
        }

        // 5. The changes of the existing members: the rows only. The jobs come in step 8.
        $moved = [];
        foreach ($plan->members as $row) {
            if (! in_array($row->action, [Member::CHANGE, Member::UNCHANGED, Member::RETRY], true)) {
                continue;
            }
            $model = $row->work['model'] ?? null;
            if ($model instanceof Website) {
                $fields = $row->work['fields'] ?? [];
                if ($row->work['own'] !== $model->variables()) {
                    $fields['environment'] = $row->work['own'] ?: null;
                }
                if ($model->project_environment_id !== $environment->id) {
                    $fields['project_environment_id'] = $environment->id;
                    $moved[] = $model->id;
                }
                if ($row->work['plan'] && $model->status === WebsiteStatus::Failed) {
                    // A failed website has no container: it gets the plan with no job, and the
                    // panel makes it again with the settings of the plan.
                    $fields += ['limits' => $row->work['plan']->limits, 'extensions' => array_values(array_intersect($model->extensions ?? [], $row->work['plan']->php_extensions ?? []))];
                }
                if ($fields) {
                    $model->update($fields);
                }
                if (array_key_exists('environment', $fields) && $row->work['own'] !== []) {
                    Secrets::dropRefs($model, $row->work['own']);
                }
                if (isset($row->work['git']) && collect($row->changes)->contains(fn (array $c) => str_starts_with($c['field'], 'git.'))) {
                    DeployController::saveSource($model->fresh(['image', 'gitSource']), $row->work['spec']['git'], $request);
                }
            }
            if ($model instanceof DatabaseServer) {
                $changes = [];
                if ($model->project_environment_id !== $environment->id) {
                    $changes['project_environment_id'] = $environment->id;
                }
                if ($row->work['plan'] && $model->status === DatabaseServer::FAILED) {
                    $changes += ['plan_id' => $row->work['plan']->id, 'limits' => $row->work['plan']->database_limits];
                }
                if ($changes) {
                    $model->forceFill($changes)->save();
                }
            }
        }

        // 6. The networks: each member of the file is in the network of the file, and leaves
        // the network of the previous file.
        foreach ($plan->members as $row) {
            $model = $row->work['model'] ?? null;
            if (! in_array($row->type, [StackMember::WEBSITE, StackMember::DATABASE_SERVER], true) || ! in_array($row->action, [Member::ADD, Member::CHANGE, Member::UNCHANGED, Member::RETRY], true) || ! $model) {
                continue;
            }
            if ($network) {
                Networks::addMember($network, $model);
            }
            if ($previousNetwork) {
                Networks::removeMember($previousNetwork, $model);
            }
        }

        // 7. The stored file: null in place of each value of a variable.
        $project->forceFill(['stack_source' => $file->redacted(), 'stack_applied_at' => now()])->save();

        // 8. The jobs: the database servers first, so that they usually run first.
        $jobs = [];
        foreach ($newDatabaseServers as $server) {
            $jobs[] = $this->jobs->dispatch($server->server, AgentAction::SetDatabaseServer, ['databaseServer' => $server->forAgent(), 'create' => true], "Create database server {$server->name}", databaseServer: $server);
        }
        foreach ($newWebsites as $website) {
            $website = $website->fresh(['image', 'domains', 'server']);
            $jobs[] = $this->jobs->dispatch($website->server, AgentAction::CreateWebsite, JobDispatcher::websitePayload($website), 'Create '.Website::KIND_NAMES[$website->kind ?? Website::PUBLIC]." {$website->name}", $website);
        }
        foreach ($plan->withAction(Member::RETRY) as $row) {
            $model = $row->work['model'];
            if ($model instanceof Website) {
                $jobs[] = WebsiteController::createAgain($this->jobs, $model->fresh(['image', 'domains', 'server']));
                $audit[] = ['Created website again', $model->name];
            } elseif ($model instanceof DatabaseServer) {
                $jobs[] = DatabaseServerController::createAgain($this->jobs, $model->fresh(['server']));
                $audit[] = ['Created database server again', "{$customer->name} {$model->name}"];
            }
        }
        $variables = [];
        foreach ($plan->withAction(Member::CHANGE, Member::UNCHANGED) as $row) {
            $model = $row->work['model'] ?? null;
            if ($model instanceof Website) {
                $model = $model->fresh(['image', 'domains', 'server', 'projectEnvironment.project']);
                if ($row->work['plan']) {
                    array_push($jobs, ...PlanController::applyPlan($this->jobs, $model, $row->work['plan'], oldWorkers: $row->work['oldWorkers']));
                    $model->refresh();
                }
                $after = Variables::forWebsite($model);
                if ($after !== $row->work['before'] || ! empty($row->work['runtime'])) {
                    $variables[$model->id] = [$model, $row->work['before'], $after];
                }
            } elseif ($model instanceof DatabaseServer && $row->work['plan']) {
                $job = DatabaseServerController::changePlan($this->jobs, $model->fresh(['server']), $row->work['plan'], "databaseServers.{$row->name}.plan");
                if ($job) {
                    $jobs[] = $job;
                }
            }
        }
        // The previews follow their websites (docs/projects.md), also a website that only goes to
        // a different environment. Each website has its own call, so that an error is at the
        // path of the website in the file. The plan checked the totals (checkPreviews()).
        foreach ($plan->members as $row) {
            $model = $row->work['model'] ?? null;
            if ($row->type !== StackMember::WEBSITE || ! $model || (! isset($variables[$model->id]) && ! in_array($model->id, $moved, true))) {
                continue;
            }
            array_push($jobs, ...$this->projects->applyWithPreviews($customer, isset($variables[$model->id]) ? [$variables[$model->id]] : [], "websites.{$row->name}.environment",
                more: [$model->id], title: 'Apply stack', restart: empty($row->work['runtime']) ? [] : [$model->id]));
        }

        // 9. The members that the file does not have, with prune.
        foreach ($plan->withAction(Member::REMOVE) as $row) {
            $model = $row->work['model'];
            if ($model instanceof Website) {
                app(Previews::class)->removeAll($model, $request);
                $jobs[] = app(WebsiteRemoval::class)->start($model->fresh(['image', 'domains', 'server']));
                $audit[] = ['Removed website', $model->name];
            } elseif ($model instanceof DatabaseServer && $model->status !== DatabaseServer::REMOVING) {
                $jobs[] = DatabaseServerController::startRemoval($this->jobs, $model->fresh(['server']));
                $audit[] = ['Removed database server', "{$customer->name} {$model->name}"];
            } elseif ($model instanceof Network) {
                $model->delete();
                $audit[] = ['Removed network', $model->name];
            }
        }
        $errors = new Errors;
        $errors->at('network', fn () => Networks::checkDatabases($customer->id));
        $errors->throwIfAny();
        Mesh::refreshLater();
        $made['audit'] = $audit;

        return [$project->fresh(), $plan, $jobs];
    }

    /**
     * The plugins with the before hooks can refuse each new website and each removal, as in
     * POST /v1/websites and DELETE /v1/websites/{id}.
     *
     * @param  array<string, string>  $unixUsers
     */
    private function hooks(User $user, Customer $customer, Plan $plan, array $unixUsers): void
    {
        $errors = new Errors;
        foreach ($plan->members as $row) {
            if ($row->type !== StackMember::WEBSITE) {
                continue;
            }
            if ($row->action === Member::ADD) {
                $kind = $row->work['kind'];
                $name = $kind === Website::PUBLIC ? $row->work['name'] : Networks::websiteName($unixUsers[$row->name]).Networks::DOMAIN;
                $errors->at("websites.{$row->name}", fn () => app(Hooks::class)->check('website.creating', [
                    'name' => $name, 'kind' => $kind, 'customerId' => $customer->id, 'customerName' => $customer->name,
                    'planId' => $row->work['plan']->id, 'imageId' => $row->work['image']->id, 'serverId' => $row->work['server']->id,
                ], $user));
            }
            if ($row->action === Member::REMOVE && $row->resource instanceof Website) {
                $errors->at("websites.{$row->name}", fn () => app(Hooks::class)->check('website.removing', ['id' => $row->resource->id, 'name' => $row->resource->name, 'customerId' => $customer->id], $user));
            }
        }
        $errors->throwIfAny();
    }

    /**
     * The plan with the name in the file, or null when the file gives none. An administrator
     * selects each plan, a reseller the plans that it can give, and an owner only the plan of
     * its customer, as in POST /v1/websites.
     */
    private function planNamed(User $user, Customer $customer, mixed $name, string $path, Errors $errors, ?string $currentId): ?PlanModel
    {
        if (! is_string($name)) {
            return null;
        }
        $ids = array_filter([$customer->plan_id, $currentId, ...($user->role === Role::Reseller ? $user->customer?->givablePlanIds() ?? [] : [])]);
        $plans = PlanModel::where('name', $name)->when(! $user->isAdministrator(), fn ($q) => $q->whereIn('id', array_values(array_unique($ids))))->get();
        if ($plans->isEmpty()) {
            $errors->add($path, "The panel has no plan with the name {$name} that you can select.");

            return null;
        }
        if ($plans->count() > 1) {
            $errors->add($path, "The panel has more than one plan with the name {$name}. Ask your provider.");

            return null;
        }
        $plan = $plans->first();
        if (! in_array($plan->id, [$customer->plan_id, $currentId], true) && ! WebsiteController::canChoosePlan($user, $customer, $plan->id)) {
            $errors->add($path, ProviderNames::planChoiceRefusal($customer, 'select', 'website'));

            return null;
        }
        // A plan of a reseller is only for the customers below that reseller.
        $errors->at($path, fn () => PlanAccess::refuseOutside($plan->id, $customer->reseller_id, 'plan'));

        return $errors->has($path) ? null : $plan;
    }

    /**
     * The image of a website of the file: an image of a runtime of the panel (the list of
     * GET /v1/runtime-images), or a container image of the selected customer. A name never finds
     * an image of a different customer.
     */
    private function imageOf(Customer $customer, array $spec, string $path, Errors $errors): ?Image
    {
        if (array_key_exists('runtime', $spec) === array_key_exists('image', $spec)) {
            return null;
        }
        if (array_key_exists('runtime', $spec)) {
            if ($errors->has("{$path}.runtime")) {
                return null;
            }
            ['family' => $family, 'version' => $version] = $spec['runtime'];
            $column = in_array($family, InputRules::PHP_RUNTIMES, true) ? 'php_version' : 'runtime_version';
            $images = Image::whereNull('customer_id')->where('custom', false)->where('family', '!=', 'edge')
                ->where('family', $family)->where($column, $version)->get();
            if ($images->count() !== 1) {
                $errors->add("{$path}.runtime", $images->isEmpty()
                    ? "The panel has no runtime {$family} {$version}. Read GET /v1/runtime-images."
                    : "The panel has more than one image of the runtime {$family} {$version}. Ask your provider.");

                return null;
            }

            return $images->first();
        }
        if ($errors->has("{$path}.image")) {
            return null;
        }
        $images = Image::where('customer_id', $customer->id)->where('name', $spec['image'])->get();
        if ($images->count() !== 1) {
            $errors->add("{$path}.image", $images->isEmpty()
                ? "The customer has no container image with the name {$spec['image']}."
                : "The customer has {$images->count()} container images with the name {$spec['image']}. Give each image a different name.");

            return null;
        }

        return $images->first();
    }

    /** True when the image of a website is the runtime of the file: an update of the image keeps the family and the version. */
    private static function sameRuntime(Image $image, array $spec): bool
    {
        $runtime = $spec['runtime'] ?? null;
        if (! is_array($runtime) || $image->customer_id !== null) {
            return false;
        }
        $version = in_array($image->family, InputRules::PHP_RUNTIMES, true) ? $image->php_version : $image->runtime_version;

        return $image->family === ($runtime['family'] ?? null) && $version === ($runtime['version'] ?? null);
    }

    /**
     * The checks of the name of a new public website in POST /v1/websites. A stack does not
     * take a domain from a different website, also not with a proof of control
     * (DomainController::checkName): the preview would have to change the other website.
     *
     * @param  list<string>  $domains  the domains of the file before this one
     */
    private function checkDomain(string $domain, Customer $customer, string $path, Errors $errors, array &$domains): void
    {
        if (in_array($domain, $domains, true)) {
            $errors->add($path, 'Two websites of the stack file have this domain. Give each website a different domain.');

            return;
        }
        $domains[] = $domain;
        if ($this->domains->isBlocked($domain)) {
            $errors->add($path, 'This name is blocked. Ask your provider.');
        } elseif ($this->domains->isReserved($domain) || str_ends_with($domain, '.invalid')) {
            $errors->add($path, 'This domain is reserved for the panel or a server.');
        } elseif (Domain::where('name', $domain)->exists()) {
            $errors->add($path, 'This domain is in use.');
        } elseif (Website::where('name', $domain)->exists()) {
            $errors->add($path, 'The name has already been taken.');
        }
    }

    /** The start command, the install command and the document root fit the kind and the image, as in POST /v1/websites. */
    private static function checkRuntimeFields(array $spec, string $kind, Image $image, string $path, Errors $errors): void
    {
        if (array_key_exists('command', $spec) && $kind !== Website::WORKER && ! $image->isApp()) {
            $errors->add("{$path}.command", 'Only a worker, or a Node.js or Python website, has a start command.');
        }
        if (array_key_exists('installCommand', $spec) && ! $image->isApp()) {
            $errors->add("{$path}.installCommand", 'Only a Node.js or Python website has an install command.');
        }
        if (array_key_exists('documentRoot', $spec) && $image->isApp()) {
            $errors->add("{$path}.documentRoot", 'A Node.js or Python website runs from its application directory. Remove documentRoot.');
        }
    }

    /**
     * The changed fields of an existing website, and the new values of its columns. A field
     * that the file does not have keeps its value.
     *
     * @return array{0: list<array{field: string, from: mixed, to: mixed}>, 1: array<string, mixed>}
     */
    private static function fieldChanges(Website $site, array $spec, ?PlanModel $plan): array
    {
        $changes = $fields = [];
        if (is_string($spec['application'] ?? null) && $spec['application'] !== (string) $site->application) {
            $changes[] = ['field' => 'application', 'from' => $site->application, 'to' => $spec['application']];
            $fields['application'] = $spec['application'];
        }
        if (is_string($spec['command'] ?? null) && trim($spec['command']) !== $site->command) {
            $changes[] = ['field' => 'command', 'from' => null, 'to' => null];
            $fields['command'] = trim($spec['command']);
        }
        if (array_key_exists('installCommand', $spec) && is_string($spec['installCommand'])) {
            $install = trim($spec['installCommand']) === '' ? null : trim($spec['installCommand']);
            if ($install !== $site->install_command) {
                $changes[] = ['field' => 'installCommand', 'from' => null, 'to' => null];
                $fields['install_command'] = $install;
            }
        }
        // A website that deploys from Git serves the directory of its release: the web directory
        // of the deploy settings replaces the document root.
        $release = str_starts_with((string) $site->document_root, 'releases/');
        if (is_string($spec['documentRoot'] ?? null) && ! $release && $spec['documentRoot'] !== $site->document_root) {
            $changes[] = ['field' => 'documentRoot', 'from' => $site->document_root, 'to' => $spec['documentRoot']];
            $fields['document_root'] = $spec['documentRoot'];
        }
        if ($plan && $plan->id !== $site->plan_id) {
            $changes[] = ['field' => 'plan', 'from' => $site->plan?->name, 'to' => $plan->name];
            $fields['plan_id'] = $plan->id;
        }

        return [$changes, $fields];
    }

    /**
     * The changed deploy settings of an existing website. The API shows the repository, the
     * branch, the web directory, the trigger and the interval. It does not show the commands.
     *
     * @param  array<string, mixed>  $values  DeployController::sourceValues()
     * @return list<array{field: string, from: mixed, to: mixed}>
     */
    private static function gitChanges(Website $site, array $values): array
    {
        $source = $site->gitSource;
        $changes = [];
        foreach (['repository' => 'repository', 'branch' => 'branch', 'web_directory' => 'webDirectory', 'trigger' => 'trigger', 'check_minutes' => 'checkMinutes'] as $column => $field) {
            if (! $source || $source->{$column} != $values[$column]) {
                $changes[] = ['field' => "git.{$field}", 'from' => $source?->{$column}, 'to' => $values[$column]];
            }
        }
        foreach (['build_commands' => 'buildCommands', 'migration_command' => 'migrationCommand'] as $column => $field) {
            if (! $source || $source->{$column} !== $values[$column]) {
                $changes[] = ['field' => "git.{$field}", 'from' => null, 'to' => null];
            }
        }

        return $changes;
    }

    /**
     * The server of a new database server: the server of the first website of the file that
     * can operate the engine, else the rule of POST /v1/database-servers (the server with the
     * most websites of the customer).
     */
    private function databaseHost(bool $admin, Customer $customer, Plan $plan, string $engine, string $path, Errors $errors): ?Server
    {
        foreach ($plan->members as $row) {
            if ($row->type !== StackMember::WEBSITE) {
                continue;
            }
            $server = $row->work['server'] ?? $row->work['model']?->server;
            $accepts = $row->action === Member::ADD || $admin || $server?->accepts_websites;
            if ($server && $accepts && $server->database_instances && $server->hasDatabaseEngine($engine)) {
                return $server;
            }
        }
        $host = $errors->at($path, fn () => DatabaseServerController::hostFor($admin, $customer, null));
        if ($host) {
            $errors->at($path, fn () => DatabaseServers::checkHost($host, $engine, 'engine'));
        }

        return $host;
    }

    /**
     * True when a website and a member are in one network after the apply: the network of the
     * file (each member is in it), or else the network "default". A new member joins "default".
     * An existing member that left "default" by hand does not join it again.
     *
     * @param  Collection<int, NetworkMember>  $default
     */
    private static function shareNetwork(?Website $site, Website|DatabaseServer|null $target, StackFile $file, Collection $default): bool
    {
        if ($file->network !== null) {
            return true;
        }
        $inDefault = fn (Website|DatabaseServer|null $model) => ! $model || $default->contains($model instanceof Website ? 'website_id' : 'database_server_id', $model->id);

        return $inDefault($site) && $inDefault($target);
    }

    /**
     * The network of the previous file that the members leave, when the file names a different
     * network or none. The network that the stack made for the previous file is found by its
     * link, also after a person renamed it.
     *
     * @param  Collection<int, StackMember>  $links
     */
    private static function previousNetwork(Customer $customer, array $previous, Collection $links, ?Network $network): ?Network
    {
        $name = $previous['network'] ?? null;
        if (! is_string($name)) {
            return null;
        }
        $previousNetwork = $links->first(fn (StackMember $link) => $link->type === StackMember::NETWORK && $link->name === $name)?->network
            ?? Network::where(['customer_id' => $customer->id, 'name' => $name])->first();

        return $previousNetwork && $previousNetwork->id !== $network?->id ? $previousNetwork : null;
    }

    /**
     * The names of the members of a network that the stack of the project did not make, in
     * alphabetical order.
     *
     * @return list<string>
     */
    private static function outsideMembers(Network $network, string $projectId): array
    {
        $links = StackMember::where('project_id', $projectId);

        return NetworkMember::where('network_id', $network->id)
            ->where(fn ($q) => $q->whereNull('website_id')->orWhereNotIn('website_id', (clone $links)->whereNotNull('website_id')->select('website_id')))
            ->where(fn ($q) => $q->whereNull('database_server_id')->orWhereNotIn('database_server_id', (clone $links)->whereNotNull('database_server_id')->select('database_server_id')))
            ->with(['website:id,name', 'databaseServer:id,name'])->get()
            ->map(fn (NetworkMember $member) => $member->website?->name ?? $member->databaseServer?->name)
            ->filter()->sort()->values()->all();
    }

    /**
     * The previews of a website follow it, and the apply checks their totals
     * (Projects::applyWithPreviews()). The plan checks them first, with the variables of the
     * file and the rule of Previews::placement(). A preview that the panel removes does not
     * count.
     *
     * @param  array<string, string>  $own  the own variables of the website after the apply
     */
    private static function checkPreviews(Website $site, array $own, array $context, string $path, Errors $errors): void
    {
        $source = $site->gitSource;
        $ids = $source ? Preview::where('website_id', $site->id)->whereNotNull('preview_website_id')->pluck('preview_website_id') : collect();
        if ($ids->isEmpty() || $errors->has($path)) {
            return;
        }
        $copy = (bool) $source->preview_environment;
        $previewEnvironment = $context['project']?->environments()->where('name', ProjectEnvironment::PREVIEW)->first();
        // The environment "preview", else the environment of the website when the previews get
        // its variables, else no environment.
        [$project, $environment] = match (true) {
            $previewEnvironment !== null => [$context['projectVariables'], $previewEnvironment->variables()],
            $copy => [$context['projectVariables'], $context['environmentVariables']],
            default => [[], []],
        };
        $removing = AgentJob::whereIn('website_id', $ids)->where('action', AgentAction::DeleteWebsite)->whereNull('finished_at')->pluck('website_id');
        foreach (Website::whereIn('id', $ids)->whereNotIn('id', $removing)->orderBy('name')->get() as $preview) {
            $errors->at($path, fn () => Variables::checkCount($preview, Variables::merge($project, $environment, $copy ? $own : $preview->variables()), $path));
            if ($errors->has($path)) {
                return;
            }
        }
    }

    /**
     * The environment of the members of the stack: the environment of the most members, then
     * the first. Null when no member is in an environment.
     *
     * @param  Collection<int, StackMember>  $links
     */
    private static function currentEnvironment(Collection $links): ?string
    {
        $counts = [];
        foreach ($links as $link) {
            $name = $link->type === StackMember::NETWORK ? null : $link->resource()?->projectEnvironment?->name;
            if ($name !== null) {
                $counts[$name] = ($counts[$name] ?? 0) + 1;
            }
        }
        if (! $counts) {
            return null;
        }
        $max = max($counts);
        foreach ($counts as $name => $count) {
            if ($count === $max) {
                return (string) $name;
            }
        }

        return null;
    }

    /**
     * A website with no record, for the checks that need a website: the variable total and
     * the web directory of the deploy settings.
     */
    private static function draft(string $name, ?Image $image): Website
    {
        $website = new Website(['name' => $name]);
        $website->forceFill(['id' => str_repeat('0', 26)]);
        $website->setRelation('image', $image ?? new Image);
        $website->setRelation('gitSource', null);

        return $website;
    }

    /**
     * A Unix user for a new website: from the domain of a public website, from the name of the
     * member for a private website or a worker. No two new websites get the same one.
     *
     * @param  array<string, string>  $used
     */
    private static function newUnixUser(Member $row, array $used): string
    {
        $basis = $row->work['kind'] === Website::PUBLIC ? $row->work['name'] : $row->name;
        do {
            $unixUser = WebsiteController::unixUser($basis);
        } while (in_array($unixUser, $used, true));

        return $unixUser;
    }

    /** @param  list<array{field: string, from: mixed, to: mixed}>  $changes */
    private static function words(array $changes): string
    {
        $groups = [];
        foreach ($changes as $change) {
            $field = $change['field'];
            $group = match (true) {
                str_starts_with($field, 'git.') => 'git',
                in_array($field, self::RUNTIME_FIELDS, true) => 'runtime',
                default => $field,
            };
            $groups[self::CHANGE_WORDS[$group] ?? $group] = true;
        }
        $words = array_keys($groups);
        $last = array_pop($words);

        return $words ? implode(', ', $words).' and '.$last : (string) $last;
    }

    /**
     * A file with database servers or a network needs the scope databases:write, as the routes
     * of the database servers and the networks do.
     */
    private static function refuseScope(User $user, mixed $stack): void
    {
        $databases = is_array($stack) && (! empty($stack['databaseServers']) || isset($stack['network']));
        abort_if($databases && ! $user->tokenCan('databases:write'), 403, 'The token does not have the databases:write scope.');
    }

    /**
     * A change of a database server or a network, also a removal with prune, needs
     * databases:write. A member that joins or leaves a network needs it too, as in
     * PATCH /v1/networks/{id}: for example a file with no network takes the members out of the
     * network of the previous file.
     */
    private static function refuseRowScope(User $user, Plan $plan): void
    {
        $databases = collect($plan->members)->contains(fn (Member $m) => ($m->type !== StackMember::WEBSITE && ! in_array($m->action, [Member::UNCHANGED, Member::KEEP], true))
            || collect($m->changes)->contains(fn (array $change) => $change['field'] === 'network'));
        abort_if($databases && ! $user->tokenCan('databases:write'), 403, 'The token does not have the databases:write scope.');
    }

    /** True when the apply makes or starts a container: a suspended customer cannot do this. */
    private static function starts(Plan $plan): bool
    {
        return collect($plan->members)->contains(fn (Member $m) => in_array($m->action, [Member::ADD, Member::RETRY], true) && $m->type !== StackMember::NETWORK || $m->restart);
    }
}
