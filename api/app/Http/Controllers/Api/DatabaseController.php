<?php

namespace App\Http\Controllers\Api;

use App\Enums\AgentAction;
use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Models\Database;
use App\Models\DatabaseServer;
use App\Models\DatabaseUser;
use App\Models\Website;
use App\Services\Audit;
use App\Services\DatabaseEngines;
use App\Services\DatabaseExtensions;
use App\Services\DatabaseNames;
use App\Services\DatabaseServers;
use App\Services\JobDispatcher;
use App\Services\Plugins\Hooks;
use App\Services\WebsiteTransfer;
use App\Services\WordPressObjectCache;
use App\Validation\Input;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * FR-501 and FR-502: MariaDB, PostgreSQL and Valkey databases. The names start with the Unix
 * user of the website (CF-01). DatabaseUserController changes the users and their access.
 *
 * Each database is in one database server of the customer of the website
 * (DatabaseServerController). The plan of the database server gives the number of its
 * databases. A customer cannot change the service of a different customer.
 *
 * A Valkey database is one database number of a Valkey database server. It always has one user
 * with the same name. The agent gives the number, and the panel shows it when the job is
 * complete.
 *
 * A PostgreSQL database can have extensions, for example PostGIS and pgvector
 * (DatabaseExtensions).
 */
class DatabaseController extends Controller
{
    use Concerns;

    public function __construct(private JobDispatcher $jobs) {}

    public function index(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->findWebsite($request, $websiteId);

        return response()->json([
            'prefix' => DatabaseNames::prefix($website),
            'databases' => $website->databases()->with('databaseServer')->orderBy('name')->get()->map(fn (Database $d) => self::present($d, $website)),
            'users' => $website->databaseUsers()->with('databases')->orderBy('name')->get()->map(fn (DatabaseUser $u) => DatabaseUserController::present($u)),
            // The database servers that can get a database of this website: those of its
            // customer on its server, and those in a network with the website.
            'servers' => DatabaseServers::forWebsite($website)->map(fn (DatabaseServer $s) => DatabaseServerController::present($s) + [
                // True for a database server on a different server from the website. The
                // website connects to it by its network name.
                'remote' => DatabaseServers::isRemote($website, $s),
            ])->all(),
        ]);
    }

    public static function present(Database $d, Website $website): array
    {
        return [
            'id' => $d->id,
            'engine' => $d->engine,
            'name' => $d->name,
            'databaseServerId' => $d->database_server_id,
            // The host name and the port that the application of the website connects to.
            ...DatabaseServers::connection($website, $d->databaseServer),
            'sizeBytes' => $d->size_bytes,
            // Valkey only: the database number that the application selects, and the number of
            // keys. The number is null until the agent made the database.
            'number' => $d->number,
            'keys' => $d->key_count,
            // PostgreSQL only: the extensions that the agent made.
            'extensions' => $d->extensions,
        ];
    }

    /** Makes a database. By default it also makes a user with the same name and read-write access. */
    public function store(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->findWebsite($request, $websiteId);
        // Adversarial review, finding X1-04: a new database can start a database server.
        abort_if($website->customer?->isSuspended() ?? false, 409, 'This customer is suspended. Lift the suspension before you make a database.');
        $data = $request->validate([
            'engine' => ['required', Rule::in(DatabaseEngines::all())],
            'name' => ['required', 'string', 'max:64'],
            'createUser' => ['sometimes', 'boolean'],
            // The database server that gets the database. With none, the panel selects the
            // first database server of the engine that has space.
            'databaseServerId' => ['sometimes', 'nullable', 'string'],
            ...DatabaseExtensions::rules(),
        ], DatabaseExtensions::messages());
        $extensions = DatabaseExtensions::forEngine($data['engine'], $data['extensions'] ?? []);
        $name = DatabaseNames::full($website, 'name', $data['name']);
        $withUser = $data['createUser'] ?? true;
        $serverId = $data['databaseServerId'] ?? null;
        if ($data['engine'] === Database::VALKEY && ! $withUser) {
            throw ValidationException::withMessages(['createUser' => 'A Valkey database always has a user with the same name.']);
        }
        // Each database is in a database server of the customer of the website. Only an agent
        // that reports database servers, and the engine, can operate one (forDatabase).
        if (Database::where(['engine' => $data['engine'], 'name' => $name])->exists()) {
            throw ValidationException::withMessages(['name' => 'This database exists.']);
        }
        if ($withUser && DatabaseUser::where(['engine' => $data['engine'], 'name' => $name])->exists()) {
            throw ValidationException::withMessages(['name' => 'A database user with this name exists. Make the database with no user.']);
        }

        app(Hooks::class)->check('database.creating', [
            'name' => $name, 'engine' => $data['engine'], 'websiteId' => $website->id, 'websiteName' => $website->name, 'customerId' => $website->customer_id,
        ], $request->user());

        // Audit finding R6: the count and the new row are in one transaction, with a lock
        // that stops two requests from passing the limit at the same time.
        [$database, $server] = DB::transaction(function () use ($website, $data, $name, $withUser, $serverId, $extensions) {
            // A transfer of the website can give it a different customer and database servers.
            WebsiteTransfer::lockCustomerOf($website, 'name');
            // The plan of the database server gives the number of its databases.
            $server = DatabaseServers::checkSpace(DatabaseServers::forDatabase($website, $data['engine'], $serverId)[0]);
            // The panel removes the row when the job fails, so the list is the list of the agent.
            $database = $website->databases()->create(['engine' => $data['engine'], 'name' => $name, 'database_server_id' => $server->id, 'extensions' => $extensions]);
            if ($withUser) {
                $user = $website->databaseUsers()->create(['engine' => $data['engine'], 'name' => $name, 'access' => 'website', 'database_server_id' => $server->id]);
                $user->databases()->attach($database->id, ['privileges' => 'readwrite']);
            }

            return [$database, $server];
        });
        $password = $withUser ? Input::databasePassword() : null;
        // The job goes to the agent of the server of the database server. It can be a different
        // server from the server of the website.
        $job = $this->jobs->dispatch($server->server, AgentAction::CreateDatabase, array_filter([
            'websiteId' => $website->id,
            'unixUser' => $website->unix_user,
            'engine' => $data['engine'],
            'name' => $name,
            'user' => $withUser ? $name : null,
            // The agent gets the password over mutual TLS. The panel removes it when the job ends.
            'password' => $password,
            'access' => $withUser ? 'website' : null,
            // The agent makes a database server that it does not have.
            'databaseServer' => $server->forAgent(),
            'extensions' => $extensions,
        ]), "Create database {$name}", $website, databaseServer: $server);
        Audit::record($request, 'Created database', "{$website->name} {$name}", $website->customer_id);

        return response()->json([
            'id' => $database->id,
            'name' => $name,
            'user' => $withUser ? $name : null,
            'password' => $password,
            'databaseServerId' => $server->id,
            ...DatabaseServers::connection($website, $server),
            'job' => new JobResource($job),
        ], 202);
    }

    /**
     * Changes the extensions of a PostgreSQL database. The answer has the database with the
     * extensions that it has now. The list changes when the job is complete.
     */
    public function update(Request $request, string $websiteId, string $databaseId): JsonResponse
    {
        $website = $this->findWebsite($request, $websiteId);
        $database = $website->databases()->with('databaseServer.server')->findOrFail($databaseId);
        abort_if($website->customer?->isSuspended() ?? false, 409, 'This customer is suspended. Lift the suspension before you change the extensions of a database.');
        $data = $request->validate(DatabaseExtensions::rules(present: true), DatabaseExtensions::messages());
        $job = DatabaseExtensions::change($this->jobs, $website, $database, $data['extensions']);
        Audit::record($request, 'Changed database extensions', "{$website->name} {$database->name}: ".(implode(', ', $job->payload['extensions']) ?: 'none'), $website->customer_id);

        return response()->json(['database' => self::present($database, $website), 'job' => new JobResource($job)], 202);
    }

    public function destroy(Request $request, string $websiteId, string $databaseId): JsonResponse
    {
        $website = $this->findWebsite($request, $websiteId);
        $database = $website->databases()->with('users')->findOrFail($databaseId);
        DatabaseServers::refuseMoving($database->databaseServer, 'database');
        WordPressObjectCache::refuseChange($database->name, $database->engine, $website->id);
        $users = $database->users->pluck('name')->sort()->values()->all();
        // Batch 1, finding 4: the panel removes the row when the job succeeds (JobOutcome).
        // The agent removes the access of each user to the database, then the database.
        $job = $this->jobs->dispatch($database->databaseServer->server, AgentAction::DeleteDatabase, [
            'websiteId' => $website->id,
            'unixUser' => $website->unix_user,
            'engine' => $database->engine,
            'name' => $database->name,
            'users' => $users,
            'databaseServer' => $database->database_server_id,
            // The agent of a different server has no record of the website.
            'customer' => $website->customer_id,
        ], "Remove database {$database->name}", $website, databaseServer: $database->databaseServer);
        Audit::record($request, 'Removed database', "{$website->name} {$database->name}", $website->customer_id);

        return response()->json(['job' => new JobResource($job)], 202);
    }
}
