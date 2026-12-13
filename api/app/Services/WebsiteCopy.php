<?php

namespace App\Services;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\WebsiteStatus;
use App\Http\Controllers\Api\WebsiteController;
use App\Models\AgentJob;
use App\Models\Database;
use App\Models\DatabaseServer;
use App\Models\Plan;
use App\Models\User;
use App\Models\Website;
use App\Plans\PlanAccess;
use App\Services\Secrets\Secrets;
use App\Validation\Input;
use Illuminate\Support\Facades\DB;

/**
 * A new website with a copy of a source website, on the server of the source: a staging copy
 * (FR-205), or a clone with a new domain. The copy gets the files, a copy of each database,
 * the variables, and the cron jobs of the source. The job CreateWebsite of the copy copies the
 * files and the databases on the server.
 *
 * A staging copy is for tests: it has "staging_of", and search engines do not index it. A clone
 * is a new live website: it has "cloned_from", and it keeps the settings of its source.
 */
final class WebsiteCopy
{
    /**
     * The columns that a copy does not get from its source.
     *
     * Audit finding R7: the copy has no SFTP account on the server, so it does not get the SFTP
     * settings of the source. The owner turns SFTP on for the copy.
     *
     * Adversarial review, finding A2-11: the copy does not get the counters and the flags of the
     * source, for example the bandwidth block, and the limits that the server does not apply to
     * the source: the agent reports the copy. The member address of the source is unique: the
     * copy gets its own address when it joins a network.
     */
    private const NOT_COPIED = ['usage', 'managed_by_terraform', 'sftp_enabled', 'sftp_keys', 'sftp_shell', 'bandwidth_month', 'bandwidth_bytes', 'bandwidth_blocked', 'limits_not_applied',
        'stopped_by_suspension', 'sftp_closed_by_suspension', 'previous_image_id', 'previous_image_tag', 'mesh_address', 'staging_of', 'cloned_from'];

    /**
     * Makes the copy, its domain, its variables, its cron jobs, its databases and its WordPress
     * site in one transaction: when a database server has no space for the copies, the panel
     * makes nothing. The caller sends the job CreateWebsite with the payload.
     *
     * @param  array<string, mixed>  $attributes  The columns of the copy that it does not get from its source. "name" is necessary.
     * @param  array<string, mixed>  $domain  The primary domain of the copy (DomainController::newDomain).
     * @return array{website: Website, payload: array<string, mixed>, credentials: list<array<string, mixed>>, wordpress: ?array<string, string>}
     */
    public static function make(Website $source, User $user, array $attributes, array $domain): array
    {
        $attributes = self::planOf($source, $user) + $attributes;
        [$copy, $copies, $users, $credentials, $servers, $wordpress] = DB::transaction(function () use ($source, $attributes, $domain) {
            // CF-09: a copy is a website, so the plan limit applies.
            WebsiteController::checkWebsiteLimit($source->customer);
            // replicate() also gives the copy the loaded relations of the source. With the domains
            // of the source, the agent got the copy with the names of the live website: the edge
            // proxy made a route for the live names to the copy, and it refused the certificate
            // rule of a copy with a local name. Thus the copy starts with no relations.
            $copy = $source->replicate(self::NOT_COPIED)->withoutRelations();
            $copy->fill([
                'unix_user' => WebsiteController::unixUser($attributes['name']),
                'status' => WebsiteStatus::Starting,
                // The agent has no visitor statistics for the copy.
                'visitor_stats' => false,
                'managed_by_terraform' => false,
                'edge' => self::edgeOf($source),
                ...$attributes,
            ])->save();
            $copy->domains()->create($domain);
            // The copy gets the variables of the source, also its references to secret managers.
            Secrets::copyRefs($source, $copy);
            self::copyCronJobs($source, $copy);
            [$copies, $users, $credentials, $servers] = self::copyDatabases($source, $copy);

            // FR-206: a WordPress site of the source connects to its database copy in the copy.
            return [$copy, $copies, $users, $credentials, $servers, WordPress::prepareCopy($source, $copy, $users)];
        });

        return [
            'website' => $copy,
            'payload' => JobDispatcher::websitePayload($copy) + [
                'copyFrom' => $source->id,
                'copyFromUnixUser' => $source->unix_user,
                // FR-205: the copy has its own databases and its own user. It never uses the
                // databases of the source.
                'copyDatabases' => $copies,
                'copyUsers' => $users,
                // The database servers of the copies.
                'databaseServers' => array_map(fn (DatabaseServer $s) => $s->forAgent(), $servers),
                ...($wordpress ? ['copyWordpress' => $wordpress] : []),
            ],
            'credentials' => $credentials,
            'wordpress' => $wordpress,
        ];
    }

    /**
     * The plan of the copy, for the hooks and the checks before the copy.
     */
    public static function plan(Website $source, User $user): Plan
    {
        return Plan::findOrFail(self::planOf($source, $user)['plan_id']);
    }

    /**
     * CF-07, FR-202: the plan, the limits and the PHP extensions of the copy. Only an
     * administrator, or the reseller of the customer, gives a website a plan that is not the plan
     * of the customer. Only an administrator gives a website its own limits. Thus the copy keeps
     * the plan of its source only when the user can select that plan, and keeps the limits of
     * the source only for an administrator. Else the copy gets the plan of the customer, with
     * its limits, as a new website does.
     *
     * @return array{plan_id: string, limits: array<string, mixed>, extensions: list<string>}
     */
    private static function planOf(Website $source, User $user): array
    {
        $customer = $source->customer;
        $plan = $source->plan;
        if ($source->plan_id !== $customer->plan_id && ! WebsiteController::canChoosePlan($user, $customer, $source->plan_id)) {
            $plan = $customer->plan;
        }
        PlanAccess::refuseOutside($plan->id, $customer->reseller_id, 'website');
        if ($user->isAdministrator()) {
            return ['plan_id' => $plan->id, 'limits' => $source->limits, 'extensions' => array_values($source->extensions ?? [])];
        }

        return [
            'plan_id' => $plan->id,
            'limits' => $plan->limits,
            'extensions' => $source->image?->isPhp() ? array_values(array_intersect($source->extensions ?? [], $plan->php_extensions ?? [])) : array_values($source->extensions ?? []),
        ];
    }

    /**
     * True while the panel has not made the copy: its first job copies the files and the
     * databases, with passwords that the panel does not keep. Such a copy cannot be made again.
     * A copy that the panel made is a usual website, also when a later job fails.
     */
    public static function pending(Website $website): bool
    {
        return ($website->staging_of || $website->cloned_from)
            && ! AgentJob::where(['website_id' => $website->id, 'action' => AgentAction::CreateWebsite->value, 'state' => JobState::Succeeded->value])->exists();
    }

    /**
     * True while the job that makes a staging copy or a clone of the website is not complete.
     * That job reads the files and the databases of the website on its server.
     */
    public static function copyingFrom(Website $website): bool
    {
        $copies = Website::where(fn ($q) => $q->where('staging_of', $website->id)->orWhere('cloned_from', $website->id))->select('id');

        return AgentJob::whereIn('website_id', $copies)->where('action', AgentAction::CreateWebsite->value)
            ->whereIn('state', [JobState::Queued->value, JobState::Running->value])->exists();
    }

    /**
     * The settings of the edge proxy of the copy. The copy gets its own key of the panel-only
     * mode (WebsiteAccess), so that a cookie or a ticket of the source does not open the copy.
     * The static copy (WebsiteStatic) in the files of the copy has the links of the source, so
     * the visitors of the copy get WordPress until the owner publishes a static copy of the copy.
     *
     * @return array<string, mixed>|null
     */
    private static function edgeOf(Website $source): ?array
    {
        $edge = $source->edge;
        if (! is_array($edge)) {
            return $edge;
        }
        if (WebsiteAccess::of($source)['key'] !== null) {
            $edge['access'] = WebsiteAccess::withNewKey($source);
        }
        unset($edge['static']);

        return $edge;
    }

    /**
     * The copy gets the cron jobs of the source, turned off: a command of the source can send
     * email or change data outside the website. The owner turns on each cron job that the copy
     * needs. The agent gets the cron jobs of the copy when the owner changes them.
     */
    private static function copyCronJobs(Website $source, Website $copy): void
    {
        foreach ($source->cronJobs()->get() as $cron) {
            $copy->cronJobs()->create(['schedule' => $cron->schedule, 'command' => $cron->command, 'enabled' => false]);
        }
    }

    /**
     * FR-205: each database of the source gets a copy with the prefix of the copy. Each copy is
     * in the database server of its source database, and each database server gets one new
     * user with read-write access to the copies in it.
     *
     * The caller runs this in a transaction.
     *
     * @return array{0: list<array>, 1: list<array>, 2: list<array>, 3: list<DatabaseServer>}
     */
    private static function copyDatabases(Website $source, Website $copy): array
    {
        $copies = $users = $credentials = $servers = [];
        $from = DatabaseNames::prefix($source);
        $to = DatabaseNames::prefix($copy);
        // A website connects to a database server of a pack engine by its member name.
        $connection = fn (string $engine, DatabaseServer $server) => [
            ...(DatabaseEngines::isPack($engine) ? DatabaseServers::connection($copy, $server) : ['host' => DatabaseServer::HOSTS[$engine], 'port' => $server->port]),
            'databaseServerId' => $server->id,
        ];
        $all = $source->databases()->with('databaseServer')->orderBy('name')->get();
        // The plan of each database server gives the number of its databases.
        foreach ($all->groupBy('database_server_id') as $databases) {
            $servers[] = $databases[0]->databaseServer;
            DatabaseServers::checkSpace($databases[0]->databaseServer, $databases->count());
        }
        foreach ($all->whereIn('engine', DatabaseEngines::withUsers())->groupBy('engine') as $engine => $ofEngine) {
            $number = 0;
            // The database servers in the sequence of their ports: the first database server of
            // an engine has the user "app". The next ones have "app2", "app3", and so on.
            foreach ($ofEngine->groupBy('database_server_id')->sortBy(fn ($databases) => $databases[0]->databaseServer->port) as $databases) {
                $server = $databases[0]->databaseServer;
                $number++;
                $user = $copy->databaseUsers()->create(['engine' => $engine, 'name' => $to.'app'.($number > 1 ? $number : ''), 'access' => 'website', 'database_server_id' => $server->id]);
                $password = Input::databasePassword();
                $names = [];
                foreach ($databases as $database) {
                    $name = $to.substr($database->name, strlen($from));
                    // The agent makes the extensions of the source in the copy.
                    $new = $copy->databases()->create(['engine' => $engine, 'name' => $name, 'database_server_id' => $server->id, 'extensions' => $database->extensions]);
                    $user->databases()->attach($new->id, ['privileges' => 'readwrite']);
                    $copies[] = ['engine' => $engine, 'from' => $database->name, 'to' => $name, 'fromServer' => $server->id, 'toServer' => $server->id];
                    $names[] = $name;
                }
                $users[] = ['engine' => $engine, 'name' => $user->name, 'password' => $password, 'databaseServer' => $server->id];
                $credentials[] = ['engine' => $engine, 'user' => $user->name, 'password' => $password, 'databases' => $names] + $connection($engine, $server);
            }
        }
        // Valkey: the data of a cache is for one website. The copy gets a new, empty Valkey
        // database for each Valkey database of the source, in the same database server, with
        // its own user and password. For the agent, a copy user of the engine Valkey is that
        // database.
        foreach ($all->where('engine', Database::VALKEY) as $database) {
            $server = $database->databaseServer;
            $name = $to.substr($database->name, strlen($from));
            $new = $copy->databases()->create(['engine' => Database::VALKEY, 'name' => $name, 'database_server_id' => $server->id]);
            $user = $copy->databaseUsers()->create(['engine' => Database::VALKEY, 'name' => $name, 'access' => 'website', 'database_server_id' => $server->id]);
            $user->databases()->attach($new->id, ['privileges' => 'readwrite']);
            $password = Input::databasePassword();
            $users[] = ['engine' => Database::VALKEY, 'name' => $name, 'password' => $password, 'databaseServer' => $server->id];
            $credentials[] = ['engine' => Database::VALKEY, 'user' => $name, 'password' => $password, 'databases' => [$name]] + $connection(Database::VALKEY, $server);
        }

        return [$copies, $users, $credentials, collect($servers)->unique('id')->sortBy([['engine', 'asc'], ['port', 'asc']])->values()->all()];
    }
}
