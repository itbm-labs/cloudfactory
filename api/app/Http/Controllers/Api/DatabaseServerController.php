<?php

namespace App\Http\Controllers\Api;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\WebsiteStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Models\AgentJob;
use App\Models\Customer;
use App\Models\Database;
use App\Models\DatabaseServer;
use App\Models\Plan;
use App\Models\Server;
use App\Models\Website;
use App\Plans\PlanAccess;
use App\Plans\ProviderNames;
use App\Services\Audit;
use App\Services\DatabaseEngines;
use App\Services\DatabaseServers;
use App\Services\JobDispatcher;
use App\Services\Mesh;
use App\Services\Networks;
use App\Services\Projects\Projects;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The database servers of a customer. A customer makes database servers as it makes websites:
 * each one is a container with one engine (MariaDB, PostgreSQL or Valkey) and its own limits
 * for CPU, memory and disk space.
 *
 * - The plan of the customer gives the number of database servers that the customer can have.
 * - The plan of a database server gives its limits and the number of its databases.
 * - All websites of the customer on the same server can connect to the database server.
 */
class DatabaseServerController extends Controller
{
    public function __construct(private JobDispatcher $jobs) {}

    private function visible(Request $request): Builder
    {
        $ids = $request->user()->visibleCustomerIds();

        return DatabaseServer::query()->with('plan')->withCount('databases')->when($ids !== null, fn (Builder $q) => $q->whereIn('customer_id', $ids));
    }

    private function find(Request $request, string $id): DatabaseServer
    {
        return $this->visible($request)->with(['server', 'customer'])->findOrFail($id);
    }

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'customerId' => ['nullable', 'string'],
            'serverId' => ['nullable', 'string'],
            'engine' => ['nullable', Rule::in(DatabaseEngines::all())],
        ]);

        return response()->json(['data' => $this->visible($request)
            ->when($request->query('customerId'), fn ($q, $id) => $q->where('customer_id', $id))
            ->when($request->query('serverId'), fn ($q, $id) => $q->where('server_id', $id))
            ->when($request->query('engine'), fn ($q, $engine) => $q->where('engine', $engine))
            ->orderBy('name')->orderBy('id')->get()->map(fn (DatabaseServer $s) => self::present($s))]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(self::present($this->find($request, $id)));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'engine' => ['required', Rule::in(DatabaseEngines::all())],
            // The version of a pack engine. The default is the first version of the pack.
            'version' => ['sometimes', 'nullable', 'string', 'max:16'],
            'name' => ['sometimes', 'nullable', 'string', 'regex:'.DatabaseServers::NAME, Rule::notIn(Networks::RESERVED)],
            'customerId' => ['nullable', 'exists:customers,id'],
            'planId' => ['nullable', 'exists:plans,id'],
            'serverId' => ['nullable', 'exists:servers,id'],
            ...self::limitRules(),
        ], ['name.regex' => 'Use 1 to 40 lower-case letters, digits and hyphens. Start and end with a letter or a digit.', 'name.not_in' => 'Each website has this name for the database servers of its engine. Use a different name, for example :input-1.']);
        $user = $request->user();
        $customerId = $data['customerId'] ?? $user->customer_id;
        if (! $customerId || ! $user->canSeeCustomer($customerId)) {
            throw ValidationException::withMessages(['customerId' => 'Select a customer that you control.']);
        }
        $customer = Customer::with('plan')->findOrFail($customerId);
        abort_if($customer->isSuspended(), 409, 'This customer is suspended. Lift the suspension before you make a database server.');
        // Only an administrator, or the reseller of the customer, selects a different plan.
        $planId = $data['planId'] ?? $customer->plan_id;
        if ($planId !== $customer->plan_id && ! WebsiteController::canChoosePlan($user, $customer, $planId)) {
            throw ValidationException::withMessages(['planId' => ProviderNames::planChoiceRefusal($customer, 'select', 'database server')]);
        }
        PlanAccess::refuseOutside($planId, $customer->reseller_id, 'planId');
        if (isset($data['limits']) && ! $user->isAdministrator()) {
            return response()->json(['message' => 'Only administrators can set resource limits.'], 403);
        }
        $name = $data['name'] ?? null;
        if ($name !== null && $customer->databaseServers()->where('name', $name)->exists()) {
            throw ValidationException::withMessages(['name' => 'This customer has a database server with this name.']);
        }
        self::refuseWebsiteName($customer, $name);
        // A database server of a pack engine needs its network name: the websites connect to
        // it by that name.
        if ($name !== null && Networks::host($name) === null && DatabaseEngines::isPack($data['engine'])) {
            throw ValidationException::withMessages(['name' => 'A database server of an engine of a pack needs a network name. Use a different name, for example '.$data['engine'].'-1.']);
        }
        $host = self::hostFor($user->isAdministrator(), $customer, $data['serverId'] ?? null);

        $server = DatabaseServers::make($customer, $host, $data['engine'], Plan::findOrFail($planId), $name, $data['limits'] ?? null, version: $data['version'] ?? null);
        $job = $this->jobs->dispatch($host, AgentAction::SetDatabaseServer, ['databaseServer' => $server->forAgent(), 'create' => true], "Create database server {$server->name}", databaseServer: $server);
        Audit::record($request, 'Created database server', "{$customer->name} {$server->name}", $customer->id);

        return response()->json(['databaseServer' => self::present($server->loadCount('databases')->load('plan')), 'job' => new JobResource($job)], 202);
    }

    /**
     * The server that gets the container. The websites of the customer on that server can
     * connect to the database server, so it is a server that has a website of the customer.
     * The panel, an owner and a reseller select only a server that accepts new websites
     * (docs/server-groups.md). An administrator can select a different server.
     *
     * @throws ValidationException
     */
    public static function hostFor(bool $administrator, Customer $customer, ?string $serverId): Server
    {
        $withWebsites = Website::where('customer_id', $customer->id)->selectRaw('server_id, count(*) as websites')->groupBy('server_id')->pluck('websites', 'server_id');
        if ($serverId !== null) {
            $server = Server::findOrFail($serverId);
            if (! $administrator && ! $withWebsites->has($server->id)) {
                throw ValidationException::withMessages(['serverId' => 'Select a server that has a website of this customer.']);
            }
            if (! in_array('web', $server->roles, true)) {
                throw ValidationException::withMessages(['serverId' => 'Select a server with the web role.']);
            }
            if (! $administrator && ! $server->accepts_websites) {
                throw ValidationException::withMessages(['serverId' => "The server {$server->name} does not accept new database servers now. Ask an administrator to select a server."]);
            }

            return $server;
        }
        if ($withWebsites->isEmpty()) {
            throw ValidationException::withMessages(['serverId' => 'This customer has no website. Make a website first: the websites on the same server use the database server.']);
        }

        // The server with the most websites of the customer.
        $accepting = Server::whereIn('id', $withWebsites->keys())->where('accepts_websites', true)->pluck('id')->all();
        $id = $withWebsites->only($accepting)->sortDesc()->keys()->first();
        if ($id === null) {
            throw ValidationException::withMessages(['serverId' => 'The servers with the websites of this customer do not accept new database servers now. Ask an administrator to select a server.']);
        }

        return Server::findOrFail($id);
    }

    /** Changes the name, the plan or the limits. New limits restart the database server. */
    public function update(Request $request, string $id): JsonResponse
    {
        $server = $this->find($request, $id);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'regex:'.DatabaseServers::NAME, Rule::notIn(Networks::RESERVED)],
            'planId' => ['sometimes', 'exists:plans,id'],
            ...self::limitRules(),
        ], ['name.regex' => 'Use 1 to 40 lower-case letters, digits and hyphens. Start and end with a letter or a digit.', 'name.not_in' => 'Each website has this name for the database servers of its engine. Use a different name, for example :input-1.']);
        $user = $request->user();
        if (isset($data['limits']) && ! $user->isAdministrator()) {
            return response()->json(['message' => 'Only administrators can set resource limits.'], 403);
        }
        if (isset($data['planId']) && $data['planId'] !== $server->plan_id && ! WebsiteController::canChoosePlan($user, $server->customer, $data['planId'])) {
            return response()->json(['message' => ProviderNames::planChoiceRefusal($server->customer, 'change', 'database server')], 403);
        }
        if (isset($data['name']) && $data['name'] !== $server->name && $server->customer->databaseServers()->where('name', $data['name'])->exists()) {
            throw ValidationException::withMessages(['name' => 'This customer has a database server with this name.']);
        }
        if (isset($data['name']) && $data['name'] !== $server->name) {
            self::refuseWebsiteName($server->customer, $data['name']);
            if (Networks::host($data['name']) === null && DatabaseEngines::isPack($server->engine)) {
                throw ValidationException::withMessages(['name' => 'A database server of an engine of a pack needs a network name. Use a different name.']);
            }
        }
        self::refuseRemoved($server);

        $changes = array_filter(['name' => $data['name'] ?? null], fn ($v) => $v !== null);
        if (isset($data['planId']) && $data['planId'] !== $server->plan_id) {
            PlanAccess::refuseOutside($data['planId'], $server->customer->reseller_id, 'planId');
            $job = self::changePlan($this->jobs, $server, Plan::findOrFail($data['planId']), 'planId', $data['limits'] ?? null, $changes);
        } else {
            $job = self::resize($this->jobs, $server, $data['limits'] ?? null, $changes);
        }
        Audit::record($request, 'Changed database server', "{$server->customer->name} {$server->name}", $server->customer_id);

        return response()->json(['databaseServer' => self::present($server->fresh(['plan'])->loadCount('databases')), 'job' => $job ? new JobResource($job) : null]);
    }

    /**
     * Gives a database server a different plan: the limits of the plan, or the limits of an
     * administrator. New limits restart the database server (a job SetDatabaseServer). $changes
     * has the other changes of the record.
     *
     * @throws ValidationException
     */
    public static function changePlan(JobDispatcher $jobs, DatabaseServer $server, Plan $plan, string $field = 'planId', ?array $limits = null, array $changes = []): ?AgentJob
    {
        // The database server must be in the limits of the new plan.
        $count = $server->databases_count ?? $server->databases()->count();
        if ($count > $plan->databases) {
            throw ValidationException::withMessages([$field => "The {$plan->name} plan allows {$plan->databases} databases in a database server. This database server has {$count}."]);
        }

        return self::resize($jobs, $server, $limits ?? $plan->database_limits, $changes + ['plan_id' => $plan->id]);
    }

    /**
     * Saves the changes of a database server. New limits restart the database server. When the
     * job fails, the panel goes back to the plan and the limits of "previous": for example, the
     * agent does not make a disk smaller than the data on it.
     */
    private static function resize(JobDispatcher $jobs, DatabaseServer $server, ?array $limits, array $changes): ?AgentJob
    {
        $previous = ['planId' => $server->plan_id, 'limits' => $server->limits];
        $resize = $limits !== null && $limits != $server->limits;
        if ($resize) {
            self::refuseOpenChange($server);
            $changes['limits'] = $limits;
        }
        $server->update($changes);
        if (! $resize) {
            return null;
        }

        return $jobs->dispatch($server->server, AgentAction::SetDatabaseServer, ['databaseServer' => $server->forAgent(), 'previous' => $previous], "Change database server {$server->name}", databaseServer: $server);
    }

    /**
     * Makes a database server again after its first job failed, for example because the server
     * could not pull the image. The job of the agent can run again.
     */
    public function retry(Request $request, string $id): JsonResponse
    {
        $server = $this->find($request, $id);
        abort_if($server->status === DatabaseServer::FAILED && $server->customer->isSuspended(), 409, 'This customer is suspended. Lift the suspension before you make a database server.');
        $job = self::createAgain($this->jobs, $server);
        Audit::record($request, 'Created database server again', "{$server->customer->name} {$server->name}", $server->customer_id);

        return response()->json(['databaseServer' => self::present($server), 'job' => new JobResource($job)], 202);
    }

    /**
     * Moves a database server to a different server. Only an administrator can do this. The
     * database server keeps its ID, its name, its databases, its users and its network
     * address: the websites that use the network name continue to connect to it.
     *
     * 1. The new server makes the database server, and waits for the data.
     * 2. The old server stops the database server, and sends the data through the tunnel.
     * 3. The new server starts the database server. Then the panel records the new server,
     *    and the old server removes its copy (JobOutcome).
     *
     * The database server does not operate while its data goes to the new server.
     */
    public function move(Request $request, string $id): JsonResponse
    {
        abort_unless($request->user()->isAdministrator(), 403, 'Only an administrator can move a database server.');
        $data = $request->validate(['serverId' => ['required', 'string', 'exists:servers,id']]);
        $databaseServer = $this->find($request, $id);
        $to = Server::findOrFail($data['serverId']);
        $from = $databaseServer->server;
        self::refuseRemoved($databaseServer);
        DatabaseEngines::refusePack($databaseServer->engine, 'A move to a different server', 'databaseServer');
        if (! in_array($databaseServer->status, [DatabaseServer::RUNNING, DatabaseServer::STOPPED], true)) {
            throw ValidationException::withMessages(['databaseServer' => 'Only a database server that the panel made can move. Make it again first.']);
        }
        if ($to->id === $from->id) {
            throw ValidationException::withMessages(['serverId' => "The database server is on the server {$to->name}. Select a different server."]);
        }
        if (! in_array('web', $to->roles, true)) {
            throw ValidationException::withMessages(['serverId' => 'Select a server with the web role.']);
        }
        if ($to->state !== 'healthy' || $from->state !== 'healthy') {
            throw ValidationException::withMessages(['serverId' => 'The two servers must be healthy. Wait until the agents report again.']);
        }
        DatabaseServers::checkHost($to, $databaseServer->engine, 'serverId');
        foreach ([$from, $to] as $server) {
            if (! Networks::supports($server) || ! $server->mesh_moves || Mesh::tunnelAddress($server) === null) {
                throw ValidationException::withMessages(['serverId' => "The agent on the server {$server->name} cannot move database servers. Update the agent of the server, then try again."]);
            }
        }
        if (Networks::hostOf($databaseServer) === null) {
            throw ValidationException::withMessages(['databaseServer' => "A database server with the name {$databaseServer->name} has no network name, so the websites on a different server cannot connect to it. Give it a different name first."]);
        }
        Networks::checkMove($databaseServer, $to);
        // The check of the networks uses the server of each website. A website that moves
        // changes its server at the end of its move.
        $movingWebsite = Website::where('status', WebsiteStatus::Moving->value)
            ->whereIn('id', Database::where('database_server_id', $databaseServer->id)->whereNotNull('website_id')->select('website_id'))->orderBy('name')->first();
        if ($movingWebsite) {
            throw ValidationException::withMessages(['databaseServer' => "The website {$movingWebsite->name} has a database in this database server, and it moves to a different server now. Wait until the move is complete."]);
        }
        self::refuseOpenChange($databaseServer);
        $port = DatabaseServers::freePort($databaseServer->customer_id, $to->id, $databaseServer->engine);
        if ($port === null) {
            throw ValidationException::withMessages(['serverId' => "The customer has the maximum number of database servers of this engine on the server {$to->name}."]);
        }

        // The secret of this move. Only the two agents get it.
        $token = bin2hex(random_bytes(32));
        $databaseServer->update(['status' => DatabaseServer::MOVING, 'moving_to_server_id' => $to->id]);
        // The tunnel between the two servers. A refresh starts the jobs that make it.
        $fromAddress = Mesh::addressFor($from);
        $toAddress = Mesh::addressFor($to);
        Mesh::refreshLater();
        $receive = $this->jobs->dispatch($to, AgentAction::ReceiveDatabaseServer, [
            'databaseServer' => [...$databaseServer->forAgent(), 'port' => $port],
            'from' => $fromAddress,
            'token' => $token,
            'timeoutSeconds' => self::MOVE_TIMEOUT,
            'fromServerId' => $from->id,
        ], "Receive database server {$databaseServer->name} from {$from->name}", databaseServer: $databaseServer);
        $send = $this->jobs->dispatch($from, AgentAction::SendDatabaseServer, [
            'databaseServer' => $databaseServer->id,
            'engine' => $databaseServer->engine,
            'to' => $toAddress,
            'token' => $token,
        ], "Send database server {$databaseServer->name} to {$to->name}", databaseServer: $databaseServer);
        Audit::record($request, 'Moved database server', "{$databaseServer->customer->name} {$databaseServer->name} from {$from->name} to {$to->name}", $databaseServer->customer_id);

        return response()->json([
            'databaseServer' => self::present($databaseServer->fresh(['plan'])->loadCount('databases')),
            'jobs' => [new JobResource($receive), new JobResource($send)],
        ], 202);
    }

    /**
     * Starts the job that makes a failed database server again.
     *
     * @throws ValidationException
     */
    public static function createAgain(JobDispatcher $jobs, DatabaseServer $server): AgentJob
    {
        if ($server->status !== DatabaseServer::FAILED) {
            throw ValidationException::withMessages(['databaseServer' => 'The panel made this database server. Only a database server that the panel could not make can be made again.']);
        }
        $server->update(['status' => DatabaseServer::STARTING]);

        return $jobs->dispatch($server->server, AgentAction::SetDatabaseServer, ['databaseServer' => $server->forAgent(), 'create' => true], "Create database server {$server->name}", databaseServer: $server);
    }

    /** The time in seconds in which the old server must connect to the new server. */
    public const MOVE_TIMEOUT = 900;

    /** Removes a database server with no databases. The agent removes its data. */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $server = $this->find($request, $id);
        self::refuseRemoved($server);
        $databases = $server->databases_count;
        $users = $server->users()->count();
        if ($databases > 0 || $users > 0) {
            throw ValidationException::withMessages(['databaseServer' => $databases > 0
                ? "This database server has {$databases} ".($databases === 1 ? 'database' : 'databases').'. Remove the databases first.'
                : "This database server has {$users} database ".($users === 1 ? 'user' : 'users').'. Remove the database users first.']);
        }
        $job = self::startRemoval($this->jobs, $server);
        Audit::record($request, 'Removed database server', "{$server->customer->name} {$server->name}", $server->customer_id);

        return response()->json(['job' => new JobResource($job)], 202);
    }

    /**
     * Starts the job that removes a database server. The caller checks that it has no databases
     * and no users. The panel removes the record when the job succeeds (JobOutcome). Until
     * then, the database server gets no new database.
     *
     * @throws ValidationException
     */
    public static function startRemoval(JobDispatcher $jobs, DatabaseServer $server): AgentJob
    {
        self::refuseOpenChange($server);
        $previous = $server->status;
        $server->update(['status' => DatabaseServer::REMOVING]);

        return $jobs->dispatch($server->server, AgentAction::DeleteDatabaseServer, ['databaseServer' => $server->id, 'previousStatus' => $previous], "Remove database server {$server->name}", databaseServer: $server);
    }

    private static function refuseRemoved(DatabaseServer $server): void
    {
        if ($server->status === DatabaseServer::REMOVING) {
            throw ValidationException::withMessages(['databaseServer' => 'The panel removes this database server.']);
        }
        if ($server->status === DatabaseServer::MOVING) {
            throw ValidationException::withMessages(['databaseServer' => 'This database server moves to a different server now. Wait until the move is complete.']);
        }
    }

    /**
     * One change of the limits at a time: the panel goes back to the limits from before a
     * change that failed, and a second change in the same time would make that record wrong.
     */
    private static function refuseOpenChange(DatabaseServer $server): void
    {
        if (self::hasOpenChange($server)) {
            throw ValidationException::withMessages(['databaseServer' => 'A change of this database server is in progress. Wait until it is complete.']);
        }
    }

    /** True when a job that makes, changes, moves or removes the database server is not complete. */
    public static function hasOpenChange(DatabaseServer $server): bool
    {
        return AgentJob::where('database_server_id', $server->id)
            ->whereIn('action', [AgentAction::SetDatabaseServer->value, AgentAction::DeleteDatabaseServer->value, AgentAction::SendDatabaseServer->value, AgentAction::ReceiveDatabaseServer->value])
            ->whereIn('state', [JobState::Queued->value, JobState::Running->value])->exists();
    }

    /** Only an administrator sets limits directly. The other users select a plan. */
    private static function limitRules(): array
    {
        return [
            'limits' => ['sometimes', 'array'],
            'limits.vcpus' => ['required_with:limits', 'numeric', 'gt:0', 'max:1024'],
            'limits.memoryBytes' => ['required_with:limits', 'integer', 'min:'.DatabaseServer::MIN_MEMORY],
            'limits.diskBytes' => ['required_with:limits', 'integer', 'min:'.DatabaseServer::MIN_DISK],
        ];
    }

    public static function present(DatabaseServer $s): array
    {
        return [
            'id' => $s->id,
            'name' => $s->name,
            'engine' => $s->engine,
            // The version of a pack engine, for example "8.4". Null for a built-in engine.
            'engineVersion' => $s->engine_version,
            'customerId' => $s->customer_id,
            'serverId' => $s->server_id,
            // The server that receives the database server while its status is "moving".
            'movingToServerId' => $s->moving_to_server_id,
            'planId' => $s->plan_id,
            'status' => $s->status,
            // A website container of the customer on the same server connects to this host
            // name and this port. For a pack engine, they are the network name and the port
            // of the engine.
            'host' => $s->host(),
            'port' => DatabaseEngines::isPack($s->engine) ? Networks::portOf($s->engine) : $s->port,
            // Each website that is in a network with the database server connects to this
            // host name and this port, on the same server and on a different server. Null for
            // a database server with a name that an engine uses.
            'networkHost' => Networks::hostOf($s),
            'networkPort' => Networks::portOf($s->engine),
            'limits' => $s->limits,
            // The last report of the agent: "memoryBytes", "diskBytes" and "diskSizeBytes".
            'usage' => $s->usage,
            'databases' => $s->databases_count ?? $s->databases()->count(),
            // The number of databases that the plan of the database server allows.
            'maxDatabases' => $s->plan->databases,
            // The project and the environment of the database server (docs/projects.md), or null.
            'project' => Projects::memberOf($s),
            'createdAt' => $s->created_at?->toIso8601String(),
        ];
    }

    /**
     * A website of the customer is a network member with a name from its Unix user. A
     * database server cannot have the same name.
     *
     * @throws ValidationException
     */
    public static function refuseWebsiteName(Customer $customer, ?string $name, string $field = 'name'): void
    {
        if ($name !== null && $customer->websites()->where('unix_user', str_replace('-', '_', $name))->exists()) {
            throw ValidationException::withMessages([$field => "A website of this customer has the network name {$name}".Networks::DOMAIN.'. Use a different name.']);
        }
    }
}
