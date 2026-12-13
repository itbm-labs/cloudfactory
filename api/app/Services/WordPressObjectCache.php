<?php

namespace App\Services;

use App\Enums\AgentAction;
use App\Models\AgentJob;
use App\Models\Database;
use App\Models\DatabaseServer;
use App\Models\DatabaseUser;
use App\Models\User;
use App\Models\Website;
use App\Models\WordPressSite;
use App\Validation\Input;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The object cache of a WordPress site (docs/wordpress.md#object-cache): the plugin Redis Object
 * Cache with a Valkey database of the website. WordPress then keeps the results of its database
 * queries in Valkey. To turn the object cache on, the panel makes the Valkey database and its
 * user. To turn it off, it removes them. One agent job does each change
 * (SetWordPressObjectCache): the agent also writes the connection to wp-config.php, and
 * installs and activates the plugin.
 */
class WordPressObjectCache
{
    /** The steps of the job that turns the object cache off. AgentAction has the steps to turn it on. */
    public const OFF_STEPS = ['Turn off the object cache', 'Disconnect WordPress from Valkey', 'Remove the Valkey database', 'Check WordPress'];

    /** The name of the Valkey database after the prefix of the website: wpcache, wpcache2 and so on. */
    private const NAME = 'wpcache';

    /** The slug of the plugin Redis Object Cache on WordPress.org. */
    private const PLUGIN = 'redis-cache';

    /** @return array{on: bool, databaseId: string|null, database: string|null} */
    public static function resource(WordPressSite $site): array
    {
        $database = $site->object_cache_database_id ? $site->objectCacheDatabase : null;

        return ['on' => (bool) $site->object_cache, 'databaseId' => $database?->id, 'database' => $database?->name];
    }

    /**
     * Turns the object cache on. The Valkey database is in a Valkey database server of the
     * customer on the server of the website, because the job that makes it also changes the
     * site. The password goes to the agent only. The panel removes it from the job when the job
     * ends.
     *
     * @throws ValidationException
     */
    public static function turnOn(WordPressSite $site, User $user): AgentJob
    {
        $website = $site->website;
        if (! $website->server->hasDatabaseEngine(Database::VALKEY)) {
            throw ValidationException::withMessages(['objectCache' => "The agent of the server {$website->server->name} does not have Valkey. Update the agent, and try again."]);
        }

        return DB::transaction(function () use ($site, $website, $user) {
            // A transfer of the website can give it a different customer at the same time
            // (WebsiteTransfer). The Valkey database server must be of the customer of the
            // website, and so must the job.
            WebsiteTransfer::lockCustomerOf($website, 'objectCache');
            $locked = WordPressSite::lockForUpdate()->findOrFail($site->id);
            if ($locked->object_cache || $locked->object_cache_database_id !== null) {
                throw ValidationException::withMessages(['objectCache' => 'The object cache is on.']);
            }
            $server = DatabaseServers::checkSpace(self::databaseServer($website, $user), field: 'objectCache');
            $name = self::databaseName($website);
            $database = $website->databases()->create(['engine' => Database::VALKEY, 'name' => $name, 'database_server_id' => $server->id]);
            $valkeyUser = $website->databaseUsers()->create(['engine' => Database::VALKEY, 'name' => $name, 'access' => 'website', 'database_server_id' => $server->id]);
            $valkeyUser->databases()->attach($database->id, ['privileges' => 'readwrite']);
            $locked->update(['object_cache_database_id' => $database->id]);

            return app(JobDispatcher::class)->dispatch($website->server, AgentAction::SetWordPressObjectCache, [
                'websiteId' => $website->id,
                'unixUser' => $website->unix_user,
                'on' => true,
                'database' => $database->name,
                'password' => Input::databasePassword(),
                // The agent makes the database server when it does not have it.
                'databaseServer' => $server->forAgent(),
            ], "Turn on the object cache of WordPress on {$website->name}", $website, databaseServer: $server);
        });
    }

    /**
     * Turns the object cache off. The agent removes the drop-in, deactivates the plugin, removes
     * the connection from wp-config.php and removes the Valkey database. A site with no Valkey
     * database, for example after a failed job, also gets the job: the agent removes the rest.
     * After a move of the website to a different server, the Valkey database is on the old
     * server. The job then does not remove it: when the job succeeds, the panel sends the job
     * DeleteDatabase to the agent of the old server (jobFinished).
     *
     * @throws ValidationException
     */
    public static function turnOff(WordPressSite $site): AgentJob
    {
        if (! $site->object_cache && $site->object_cache_database_id === null) {
            throw ValidationException::withMessages(['objectCache' => 'The object cache is off.']);
        }
        $website = $site->website;
        $database = $site->objectCacheDatabase()->with('databaseServer')->first();
        $server = $database?->databaseServer;
        if ($server) {
            DatabaseServers::refuseMoving($server, 'objectCache');
        }
        if ($server && $server->server_id !== $website->server_id) {
            [$database, $server] = [null, null];
        }
        $job = app(JobDispatcher::class)->dispatch($website->server, AgentAction::SetWordPressObjectCache, array_filter([
            'websiteId' => $website->id,
            'unixUser' => $website->unix_user,
            'on' => false,
            'database' => $database?->name,
            'databaseServer' => $server?->forAgent(),
        ], fn ($v) => $v !== null), "Turn off the object cache of WordPress on {$website->name}", $website, databaseServer: $server);
        $job->update(['steps' => self::OFF_STEPS]);

        return $job;
    }

    /**
     * The panel applies the result of a job (WordPress::jobFinished). After a failed job to turn
     * it on, the agent removed the Valkey database. After a failed job to turn it off, the
     * object cache stays on, and the owner can turn it off again. The exception is a job that
     * removed the object cache and then found that WordPress does not load (removed in the
     * result): the object cache is off.
     *
     * @param  array<string, mixed>  $result
     */
    public static function jobFinished(AgentJob $job, ?WordPressSite $site, bool $succeeded, array $result): void
    {
        $p = $job->payload ?? [];
        $on = (bool) ($p['on'] ?? false);
        if ($site && is_array($result['wordpress'] ?? null)) {
            WordPress::apply($site, $result['wordpress']);
        }
        $database = $job->website?->databases()->where(['engine' => Database::VALKEY, 'name' => (string) ($p['database'] ?? '')])->first();
        if ($on && $succeeded) {
            $number = $result['number'] ?? null;
            if ($database && is_int($number) && $number > 0) {
                $database->update(['number' => $number]);
            }
            $site?->update(['object_cache' => true, 'object_cache_database_id' => $database?->id]);

            return;
        }
        if ($on || $succeeded || ($result['removed'] ?? false) === true) {
            if ($database) {
                DatabaseUser::where(['website_id' => $database->website_id, 'engine' => Database::VALKEY, 'name' => $database->name])->delete();
                $database->delete();
            } elseif (! $on && $site?->object_cache_database_id !== null) {
                self::removeOnOldServer($site);
            }
            $site?->update(['object_cache' => false, 'object_cache_database_id' => null]);
        }
    }

    /**
     * Removes the Valkey database of the object cache on the old server of a website that
     * moved, with the job DeleteDatabase. The panel removes the rows of the database and its user
     * when that job succeeds (JobOutcome::databaseRemoved).
     */
    private static function removeOnOldServer(WordPressSite $site): void
    {
        $database = $site->objectCacheDatabase()->with(['databaseServer.server', 'users'])->first();
        $website = $site->website;
        if (! $database?->databaseServer) {
            return;
        }
        app(JobDispatcher::class)->dispatch($database->databaseServer->server, AgentAction::DeleteDatabase, [
            'websiteId' => $website->id,
            'unixUser' => $website->unix_user,
            'engine' => Database::VALKEY,
            'name' => $database->name,
            'users' => $database->users->pluck('name')->sort()->values()->all(),
            'databaseServer' => $database->database_server_id,
            // The agent of a different server has no record of the website.
            'customer' => $website->customer_id,
        ], "Remove database {$database->name}", $website, databaseServer: $database->databaseServer);
    }

    /**
     * The Valkey database of the object cache of a staging copy: the copy of the Valkey
     * database of the source (WebsiteController::copyDatabases), or null.
     *
     * @param  list<array{engine: string, name: string, password: string, databaseServer: string}>  $users  The database users of the copy.
     */
    public static function copyOf(WordPressSite $site, Website $source, Website $copy, array $users): ?Database
    {
        $database = $site->object_cache ? $site->objectCacheDatabase : null;
        if (! $database) {
            return null;
        }
        $name = DatabaseNames::prefix($copy).substr($database->name, strlen(DatabaseNames::prefix($source)));
        $user = collect($users)->first(fn (array $u) => $u['engine'] === Database::VALKEY && $u['name'] === $name);

        return $user ? $copy->databases()->where(['engine' => Database::VALKEY, 'name' => $name])->first() : null;
    }

    /**
     * Refuses to deactivate or delete the plugin of the object cache while the object cache is
     * on. Without the plugin, WordPress does not use Valkey, and the panel would show the object
     * cache on.
     *
     * @throws ValidationException
     */
    public static function refusePluginChange(WordPressSite $site, string $kind, string $name): void
    {
        if ($kind === 'plugin' && $name === self::PLUGIN && ($site->object_cache || $site->object_cache_database_id !== null)) {
            throw ValidationException::withMessages(['name' => 'WordPress uses this plugin for the object cache. Turn off the object cache on the WordPress tab first.']);
        }
    }

    /**
     * Refuses a change of a database or a database user that the object cache uses. A new
     * password breaks the connection of WordPress, and a removal removes the object cache.
     */
    public static function refuseChange(string $databaseName, string $engine, string $websiteId): void
    {
        $used = $engine === Database::VALKEY && WordPressSite::where('website_id', $websiteId)->whereHas('objectCacheDatabase', fn ($q) => $q->where('name', $databaseName))->exists();
        abort_if($used, 409, 'WordPress uses this Valkey database for its object cache. Turn off the object cache on the WordPress tab first. To get a new password, turn the object cache off and on again.');
    }

    /**
     * A Valkey database server of the customer on the server of the website with space for one
     * more database. With none, the panel makes one. Only an administrator makes one on a
     * server that does not accept new websites (docs/server-groups.md).
     *
     * @throws ValidationException
     */
    private static function databaseServer(Website $website, User $user): DatabaseServer
    {
        $local = DatabaseServer::with('plan')->withCount('databases')
            ->where(['customer_id' => $website->customer_id, 'server_id' => $website->server_id, 'engine' => Database::VALKEY])
            ->whereNotIn('status', [DatabaseServer::REMOVING, DatabaseServer::MOVING])
            ->orderBy('port')->get()
            ->first(fn (DatabaseServer $s) => $s->databases_count < $s->plan->databases);
        if ($local) {
            return $local;
        }
        if (! $website->server->accepts_websites && ! $user->isAdministrator()) {
            throw ValidationException::withMessages(['objectCache' => "The website has no Valkey database server with space for the object cache, and the server {$website->server->name} does not accept new database servers now. Ask an administrator to turn on the object cache."]);
        }

        return DatabaseServers::make($website->customer, $website->server, Database::VALKEY, field: 'objectCache');
    }

    /** The first free name of the form <unix user>_wpcache, <unix user>_wpcache2 and so on. */
    private static function databaseName(Website $website): string
    {
        for ($n = 1; $n < 100; $n++) {
            $name = DatabaseNames::full($website, 'objectCache', $n === 1 ? self::NAME : self::NAME.$n);
            $used = Database::where(['engine' => Database::VALKEY, 'name' => $name])->exists()
                || DatabaseUser::where(['engine' => Database::VALKEY, 'name' => $name])->exists();
            if (! $used) {
                return $name;
            }
        }
        throw ValidationException::withMessages(['objectCache' => 'The website has no free name for the Valkey database of the object cache.']);
    }
}
