<?php

namespace App\Services\Apps;

use App\Enums\AgentAction;
use App\Enums\WebsiteStatus;
use App\Http\Controllers\Api\CronJobController;
use App\Http\Resources\JobResource;
use App\Models\AgentJob;
use App\Models\CronJob;
use App\Models\Customer;
use App\Models\Database;
use App\Models\DatabaseServer;
use App\Models\DatabaseUser;
use App\Models\Image;
use App\Models\Pack;
use App\Models\Plan;
use App\Models\Server;
use App\Models\User;
use App\Models\Website;
use App\Models\WebsiteApp;
use App\Services\DatabaseEngines;
use App\Services\DatabaseNames;
use App\Services\DatabaseServers;
use App\Services\JobDispatcher;
use App\Services\Packs\AppManifest;
use App\Services\Packs\PackManifest;
use App\Services\WebsiteEdge;
use App\Validation\Input;
use App\Validation\InputRules;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The install of an app from an app pack (docs/packs.md#the-app-contract-cf-app1).
 *
 * The panel makes the website with the runtime, the document root, the PHP extensions and the
 * environment variables of the app, in maintenance mode. Then a chain of jobs installs the app:
 *
 * 1. CreateWebsite makes the website.
 * 2. CreateDatabase makes the database and its user, when the engine is not "none".
 * 3. InstallApp downloads and unpacks the archives and runs the commands of the app. The agent
 *    takes the app from the pack that it checked, not from the panel.
 *
 * When the install succeeds, the panel turns the maintenance mode off and adds the cron jobs of
 * the app. The passwords stay encrypted in the panel only until the panel sends the install job.
 * When the panel could not make the website, they stay until "Try again" on the website.
 */
final class Apps
{
    /** The agent feature of an agent that installs apps. */
    public const FEATURE = 'apps';

    /** The plan limit of the websites with an app (App\Plans\Features\Apps). */
    public const LIMIT = 'apps';

    /** The keys of the input "app" of a new website. */
    public const INPUT = ['pack', 'engine', 'title', 'adminUser', 'adminEmail', 'locale', 'timezone'];

    /** The names of the runtimes of an app for people. */
    public const RUNTIME_NAMES = ['frankenphp' => 'FrankenPHP', 'apache-php-fpm' => 'Apache + PHP-FPM', 'node' => 'Node.js', 'python' => 'Python'];

    /** The name of the engine "none" for people. */
    public const NO_DATABASE = 'No database';

    /** The length of the password of the first administrator. */
    private const ADMIN_PASSWORD_LENGTH = 24;

    /**
     * The characters that the title of a site cannot have: the Unicode control characters,
     * U+2028, U+2029 and the bidirectional controls. The agent refuses them too.
     */
    private const TITLE_CONTROLS = '/[\p{Cc}\x{2028}\x{2029}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    /** A placeholder of an environment variable (AppManifest). */
    private const PLACEHOLDER = '/\{([a-z]+(?:\.[a-z]+)*)\}/';

    /**
     * The error of a build or setup command of the app that failed: the name of the step, then
     * the exit status and the end of the output of the command (commandFailed in
     * agent/internal/actions/appinstall.go). The agent gives a different text when podman or
     * systemd-run failed, because that text comes from the host.
     */
    private const COMMAND_FAILED = '/^(Build the app: the build|Set up the app: the setup) command \d+ failed with the exit status \d+(:|$)/';

    // The catalogue (GET /v1/apps).

    /**
     * The installed app packs, sorted by name, as the catalogue gives them.
     *
     * @return list<array<string, mixed>>
     */
    public static function catalogue(): array
    {
        $images = self::images();

        return Pack::where('kind', PackManifest::KIND_APP)->orderBy('name')->orderBy('slug')->get()
            ->map(fn (Pack $pack) => self::entry($pack, $images))->values()->all();
    }

    /**
     * One app of the catalogue. Each runtime has only the versions that the panel has as an
     * image, with the ID of the image of a new website. The databases are only the engines
     * that the panel can make, and "none".
     *
     * @param  Collection<int, Image>|null  $images
     * @return array<string, mixed>
     */
    public static function entry(Pack $pack, ?Collection $images = null): array
    {
        $app = $pack->spec()['app'];
        $images ??= self::images();
        $runtimes = [];
        foreach ($app['runtimes'] as $runtime) {
            $versions = [];
            foreach ($runtime['versions'] as $version) {
                $image = $images->first(fn (Image $i) => $i->family === $runtime['runtime'] && self::versionOf($i) === $version);
                if ($image !== null) {
                    $versions[] = ['version' => $version, 'imageId' => $image->id];
                }
            }
            if ($versions !== []) {
                $runtimes[] = ['runtime' => $runtime['runtime'], 'label' => self::RUNTIME_NAMES[$runtime['runtime']] ?? $runtime['runtime'], 'versions' => $versions];
            }
        }
        $databases = self::databases($app);

        return [
            'slug' => $pack->slug,
            'name' => $pack->name,
            'description' => $pack->description,
            'publisher' => $pack->publisher,
            'packVersion' => $pack->version,
            'version' => $app['version'],
            'runtimes' => $runtimes,
            'databases' => $databases,
            'fields' => $app['fields'],
            'minMemory' => $app['minMemory'],
            'minDisk' => $app['minDisk'],
            'phpExtensions' => $app['phpExtensions'],
            'adminPath' => $app['adminPath'],
            'available' => $runtimes !== [] && $databases !== [],
        ];
    }

    /**
     * The plan values of a customer for the catalogue: the limit of the plan and the websites
     * with an app that count against it. For a reseller, these are also the websites of its
     * customers, as in checkLimit().
     *
     * @return array{appsLimit: int, appsUsed: int}
     */
    public static function usage(Customer $customer): array
    {
        $customers = $customer->role === 'reseller' ? $customer->treeIds() : [$customer->id];

        return [
            'appsLimit' => $customer->plan->limit(self::LIMIT),
            'appsUsed' => WebsiteApp::whereIn('website_id', Website::whereIn('customer_id', $customers)->select('id'))->count(),
        ];
    }

    /**
     * The engines of an app that the panel can make, and "none".
     *
     * @param  array<string, mixed>  $app
     * @return list<array{engine: string, name: string}>
     */
    private static function databases(array $app): array
    {
        $engines = DatabaseEngines::all();
        $out = [];
        foreach (array_column($app['databases'], 'engine') as $engine) {
            if ($engine === AppManifest::ENGINE_NONE) {
                $out[] = ['engine' => $engine, 'name' => self::NO_DATABASE];
            } elseif (in_array($engine, $engines, true)) {
                $out[] = ['engine' => $engine, 'name' => DatabaseEngines::label($engine)];
            }
        }

        return $out;
    }

    /**
     * The images of the built-in runtimes that a new website can use: the images of the New
     * website page, with no image that an administrator added.
     *
     * @return Collection<int, Image>
     */
    private static function images(): Collection
    {
        return Image::whereNull('customer_id')->where('custom', false)->whereIn('family', InputRules::APP_RUNTIMES)->orderBy('name')->orderBy('id')->get();
    }

    /** The version of the runtime of an image, for example "8.5" or "24". */
    private static function versionOf(Image $image): ?string
    {
        return $image->isPhp() ? $image->php_version : $image->runtime_version;
    }

    /**
     * The installed app pack with the slug and its app, or null.
     *
     * @return array{0: Pack, 1: array<string, mixed>}|null
     */
    private static function find(mixed $slug): ?array
    {
        $pack = is_string($slug) ? Pack::where('kind', PackManifest::KIND_APP)->where('slug', $slug)->first() : null;

        return $pack ? [$pack, $pack->spec()['app']] : null;
    }

    // A new website with an app (POST /v1/websites).

    /**
     * The validation rules of the input "app". The app gives the fields that the customer
     * types: each field of the app is necessary, and each other field is not permitted.
     *
     * @return array<string, mixed>
     */
    public static function rules(mixed $input): array
    {
        $found = self::find(is_array($input) ? ($input['pack'] ?? null) : null);
        $rules = ['app.pack' => ['required', 'string', fn (string $attribute, mixed $value, Closure $fail) => $found ? null : $fail('Select an app that is installed in the panel.')]];
        if ($found === null) {
            return $rules;
        }
        [, $app] = $found;
        $engines = array_column(self::databases($app), 'engine');
        $field = fn (string $key, array $more) => in_array($key, $app['fields'], true) ? ['required', 'string', ...$more] : ['prohibited'];

        return $rules + [
            'app.engine' => ['required', 'string', fn (string $attribute, mixed $value, Closure $fail) => in_array($value, $engines, true)
                ? null : $fail($engines === [] ? 'The panel has no database engine for this app.' : 'Select a database engine of the app: '.implode(', ', $engines).'.')],
            'app.title' => $field('title', [Input::rule('appTitle'), fn (string $attribute, mixed $value, Closure $fail) => self::cleanTitle($value)
                ? null : $fail('Enter a title with no control characters, no line separators and no bidirectional controls.')]),
            'app.adminUser' => $field('adminUser', [Input::rule('appAdminUser')]),
            'app.adminEmail' => $field('adminEmail', ['max:254', fn (string $attribute, mixed $value, Closure $fail) => Input::valid('mailAddress', Str::lower((string) $value))
                ? null : $fail(InputRules::MESSAGES['mailAddress'])]),
            'app.locale' => $field('locale', [Input::rule('appLocale')]),
            'app.timezone' => $field('timezone', [Input::rule('appTimezone')]),
        ];
    }

    /** True when a title has no Unicode control characters, separators or bidirectional controls. */
    public static function cleanTitle(mixed $title): bool
    {
        return is_string($title) && preg_match(self::TITLE_CONTROLS, $title) === 0 && ! str_starts_with($title, '-');
    }

    /**
     * Refuses a new website with an app that cannot work: the website, the image, the server
     * or the plan does not agree with the app. The plan limit of the apps is in prepare().
     *
     * @param  array<string, mixed>  $input  The checked input "app" (rules()).
     *
     * @throws ValidationException
     */
    public static function check(Request $request, array $input, string $kind, Image $image, Plan $plan, Server $server): void
    {
        [$pack, $app] = self::find($input['pack']) ?? throw ValidationException::withMessages(['app.pack' => 'Select an app that is installed in the panel.']);
        if ($kind !== Website::PUBLIC) {
            throw ValidationException::withMessages(['kind' => 'An app needs a website with a domain.']);
        }
        if (! self::fits($app, $image)) {
            throw ValidationException::withMessages(['imageId' => "The app {$pack->name} needs ".self::runtimeList($app).'.']);
        }
        // Only an administrator selects the server. Placement selected a server for the app
        // when one can install it (placement()).
        $administrator = (bool) $request->user()?->isAdministrator();
        if (! $server->hasAgentFeature(self::FEATURE)) {
            throw ValidationException::withMessages(['app' => $administrator
                ? "The agent on the server {$server->name} cannot install apps. Update the agent of the server, or select a different server."
                : "The agent on the server {$server->name} cannot install apps yet. Ask your provider."]);
        }
        if (! $server->hasPack($pack->slug, $pack->version)) {
            throw ValidationException::withMessages(['app' => "The agent on the server {$server->name} does not have the pack {$pack->slug} yet. The panel sends the packs to each web server: wait for the server to load the pack, or "
                .($administrator ? 'select a different server.' : 'ask your provider.')]);
        }
        foreach (['minMemory' => ['memoryBytes', 'memory limit'], 'minDisk' => ['diskBytes', 'disk limit']] as $key => [$limit, $what]) {
            $given = (int) ($plan->limits[$limit] ?? 0);
            if ($app[$key] !== null && (int) $app[$key] * 1024 ** 2 > $given) {
                throw ValidationException::withMessages(['app' => "The app {$pack->name} needs a {$what} of {$app[$key]} MiB. The {$plan->name} plan gives ".intdiv($given, 1024 ** 2).' MiB.']);
            }
        }
        $missing = array_values(array_diff($app['phpExtensions'], $plan->php_extensions ?? []));
        if ($missing !== []) {
            throw ValidationException::withMessages(['app' => "The app {$pack->name} needs the PHP ".(count($missing) === 1 ? 'extension ' : 'extensions ').implode(', ', $missing).". The {$plan->name} plan does not include ".(count($missing) === 1 ? 'it.' : 'them.')]);
        }
        if ($input['engine'] !== AppManifest::ENGINE_NONE) {
            $token = $request->user()?->currentAccessToken();
            abort_if($token && ! $token->can('databases:write'), 403, 'The token does not have the databases:write scope. The app needs a database.');
        }
    }

    /**
     * The preference of Placement for a new website with the input "app": a server whose agent
     * installs apps and has the version of the app pack that the panel has. Null for an
     * unknown app.
     *
     * @return (Closure(Server): bool)|null
     */
    public static function placement(mixed $input): ?Closure
    {
        $pack = self::find(is_array($input) ? ($input['pack'] ?? null) : null)[0] ?? null;

        return $pack ? fn (Server $server) => $server->hasAgentFeature(self::FEATURE) && $server->hasPack($pack->slug, $pack->version) : null;
    }

    /**
     * True when the image is an image of a runtime of the app, with a version of the app.
     *
     * @param  array<string, mixed>  $app
     */
    private static function fits(array $app, Image $image): bool
    {
        if ($image->custom || $image->ofCustomer()) {
            return false;
        }
        foreach ($app['runtimes'] as $runtime) {
            if ($runtime['runtime'] === $image->family && in_array(self::versionOf($image), $runtime['versions'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The runtimes and versions of an app for a message, for example "FrankenPHP 8.5 or 8.4".
     *
     * @param  array<string, mixed>  $app
     */
    private static function runtimeList(array $app): string
    {
        return implode(', or ', array_map(fn (array $r) => (self::RUNTIME_NAMES[$r['runtime']] ?? $r['runtime']).' '.Str::replaceLast(', ', ' or ', implode(', ', $r['versions'])), $app['runtimes']));
    }

    /**
     * CF-09: the plan of the customer limits the number of its websites with an app. As for the
     * websites, the websites with an app of the customers below a reseller count against the
     * plan of the reseller. The caller runs this in the transaction that makes the website.
     *
     * @throws ValidationException
     */
    public static function checkLimit(Customer $customer): void
    {
        $customer = Customer::lockForLimits($customer->id);
        $count = fn (array $customers) => WebsiteApp::whereIn('website_id', Website::whereIn('customer_id', $customers)->select('id'))->count();
        $allowed = $customer->plan->limit(self::LIMIT);
        if ($count([$customer->id]) >= $allowed) {
            throw ValidationException::withMessages(['app' => "The {$customer->plan->name} plan allows {$allowed} ".self::websites($allowed).' with an app.']);
        }
        if ($customer->role === 'reseller' && $count($customer->treeIds()) >= $allowed) {
            throw ValidationException::withMessages(['app' => "The {$customer->plan->name} plan allows {$allowed} ".self::websites($allowed).' with an app in total, for you and your customers.']);
        }
        // Only the direct reseller is the provider of the customer. The message does not show the
        // plan of a reseller above it.
        foreach ($customer->ancestors()->load('plan') as $reseller) {
            $total = $reseller->plan->limit(self::LIMIT);
            if ($count($reseller->treeIds()) >= $total) {
                throw ValidationException::withMessages(['app' => $reseller->id === $customer->reseller_id
                    ? "The {$reseller->plan->name} plan of your provider allows {$total} ".self::websites($total).' with an app in total.'
                    : 'Your provider has no space for more websites with an app.']);
            }
        }
    }

    private static function websites(int $count): string
    {
        return $count === 1 ? 'website' : 'websites';
    }

    /**
     * Prepares the install of the app in a new website: the settings of the website, the
     * database and its user, the secrets, the password of the administrator and the record of
     * the app with the install job. The caller runs this in the transaction that makes the
     * website, after check().
     *
     * @param  array<string, mixed>  $input  The checked input "app".
     * @return array{user: ?string, email: ?string, password: string, url: string}|null The sign-in of the administrator, or null when the app has none.
     *
     * @throws ValidationException
     */
    public static function prepare(Website $website, array $input, User $user): ?array
    {
        self::checkLimit($website->customer);
        [$pack, $app] = self::find($input['pack']) ?? throw ValidationException::withMessages(['app.pack' => 'Select an app that is installed in the panel.']);
        $engine = (string) $input['engine'];
        $value = fn (string $key) => in_array($key, $app['fields'], true) ? trim((string) ($input[$key] ?? '')) : '';
        $admin = array_intersect(['adminUser', 'adminEmail'], $app['fields']) !== [];
        $values = [
            'title' => $value('title'),
            'locale' => $value('locale'),
            'timezone' => $value('timezone'),
            'adminUser' => $value('adminUser'),
            'adminEmail' => Str::lower($value('adminEmail')),
            'adminPassword' => $admin ? self::adminPassword() : '',
            'secret' => bin2hex(random_bytes(32)),
            'secrets' => [],
            'databaseHost' => '',
            'databasePort' => 0,
            'databaseName' => '',
            'databaseUser' => '',
            'databasePassword' => '',
        ];
        foreach ($app['secrets'] as $name) {
            $values['secrets'][$name] = bin2hex(random_bytes(32));
        }
        $database = null;
        if ($engine !== AppManifest::ENGINE_NONE) {
            $server = DatabaseServers::checkSpace(self::databaseServer($website, $engine, $user), 1, 'app');
            $name = self::databaseName($website, $engine);
            $database = $website->databases()->create(['engine' => $engine, 'name' => $name, 'database_server_id' => $server->id]);
            $databaseUser = $website->databaseUsers()->create(['engine' => $engine, 'name' => $name, 'access' => 'website', 'database_server_id' => $server->id]);
            $databaseUser->databases()->attach($database->id, ['privileges' => 'readwrite']);
            $connection = DatabaseServers::connection($website, $server);
            $values = [...$values, 'databaseHost' => $connection['host'], 'databasePort' => $connection['port'], 'databaseName' => $name, 'databaseUser' => $name,
                'databasePassword' => Input::databasePassword()];
        }
        $php = $website->image->isPhp();
        $website->update([
            'document_root' => $php ? $app['documentRoot'] : '.',
            'extensions' => $php ? array_values(array_unique([...($website->extensions ?? []), ...$app['phpExtensions']])) : $website->extensions,
            'environment' => self::environment($website, $app, $engine, $values),
            // The edge proxy gives the maintenance page from the first job, until the app is ready.
            'edge' => WebsiteEdge::change($website, ['enabled' => true, 'allow' => []]),
        ]);
        WebsiteApp::create([
            'website_id' => $website->id,
            'pack_id' => $pack->id,
            'slug' => $pack->slug,
            'name' => $pack->name,
            'pack_version' => $pack->version,
            'app_version' => $app['version'],
            'manifest_sha256' => hash('sha256', $pack->manifest),
            'runtime' => $website->image->family,
            'engine' => $engine,
            'database_id' => $database?->id,
            'status' => WebsiteApp::INSTALLING,
            'admin_user' => $values['adminUser'] !== '' ? $values['adminUser'] : null,
            'admin_path' => $app['adminPath'],
            'start' => $php ? null : $app['start'],
            'cron' => $app['cron'],
            'backup' => $app['backup'],
            'restore' => $app['restore'],
            'secrets' => ['secret' => $values['secret'], 'named' => $values['secrets']],
            // The install job, with the passwords. An empty map is not in the job: the agent
            // reads a JSON list as a different type.
            'pending_install' => [
                'websiteId' => $website->id,
                // The agent does not have a domain that is not verified (CF-03). The app gets the
                // address of the website from the job, as WordPress does.
                'domain' => $website->name,
                'pack' => $pack->slug,
                'manifestSha256' => hash('sha256', $pack->manifest),
                'engine' => $engine,
                'values' => $values['secrets'] === [] ? array_diff_key($values, ['secrets' => true]) : $values,
            ],
        ]);

        return $admin ? [
            'user' => $values['adminUser'] !== '' ? $values['adminUser'] : null,
            'email' => $values['adminEmail'] !== '' ? $values['adminEmail'] : null,
            'password' => $values['adminPassword'],
            'url' => "https://{$website->name}{$app['adminPath']}",
        ] : null;
    }

    /**
     * The environment variables of the website: the variables of the app and of the engine
     * (the engine wins), with the placeholders replaced.
     *
     * @param  array<string, mixed>  $app
     * @param  array<string, mixed>  $values
     * @return array<string, string>
     *
     * @throws ValidationException
     */
    private static function environment(Website $website, array $app, string $engine, array $values): array
    {
        $engineEnvironment = collect($app['databases'])->firstWhere('engine', $engine)['environment'] ?? [];
        $none = $engine === AppManifest::ENGINE_NONE;
        $replace = [
            'url' => "https://{$website->name}",
            'domain' => $website->name,
            'secret' => $values['secret'],
            'locale' => $values['locale'],
            'timezone' => $values['timezone'],
            'database.engine' => $engine,
            'database.host' => $values['databaseHost'],
            'database.port' => $none ? '' : (string) $values['databasePort'],
            'database.name' => $values['databaseName'],
            'database.user' => $values['databaseUser'],
            'database.password' => $values['databasePassword'],
        ];
        foreach ($values['secrets'] as $name => $secret) {
            $replace["secret.{$name}"] = $secret;
        }
        $environment = [];
        foreach ([...$app['environment'], ...$engineEnvironment] as $name => $text) {
            $text = (string) preg_replace_callback(self::PLACEHOLDER, fn (array $m) => array_key_exists($m[1], $replace) ? $replace[$m[1]] : $m[0], (string) $text);
            if (! Input::valid('envValue', $text)) {
                throw ValidationException::withMessages(['app' => "The variable {$name} of the app is too long with this website name. Use a shorter name."]);
            }
            $environment[(string) $name] = $text;
        }
        ksort($environment);

        return $environment;
    }

    /**
     * A password of 24 letters and digits, with a minimum of one capital letter, one small
     * letter and one digit.
     */
    private static function adminPassword(): string
    {
        do {
            $password = Str::password(self::ADMIN_PASSWORD_LENGTH, symbols: false);
        } while (! preg_match('/[A-Z]/', $password) || ! preg_match('/[a-z]/', $password) || ! preg_match('/[0-9]/', $password));

        return $password;
    }

    /**
     * A database server of the engine of the customer on the server of the website, with space
     * for one more database. With none, the panel makes one. The commands of the app connect to
     * it from the containers of the website. Only an administrator makes one on a server that
     * does not accept new websites (docs/server-groups.md).
     *
     * @throws ValidationException
     */
    private static function databaseServer(Website $website, string $engine, User $user): DatabaseServer
    {
        $local = DatabaseServer::with('plan')->withCount('databases')
            ->where(['customer_id' => $website->customer_id, 'server_id' => $website->server_id, 'engine' => $engine])
            ->whereNotIn('status', [DatabaseServer::REMOVING, DatabaseServer::MOVING])
            ->orderBy('port')->get()
            ->first(fn (DatabaseServer $s) => $s->databases_count < $s->plan->databases);
        if ($local) {
            return $local;
        }
        if (! $website->server->accepts_websites && ! $user->isAdministrator()) {
            throw ValidationException::withMessages(['app' => 'The website has no '.DatabaseEngines::label($engine)." database server with space for the app, and the server {$website->server->name} does not accept new database servers now. Ask an administrator to install the app."]);
        }

        return DatabaseServers::make($website->customer, $website->server, $engine, field: 'app');
    }

    /** The first free name of the form <unix user>_app, <unix user>_app2 and so on. */
    private static function databaseName(Website $website, string $engine): string
    {
        for ($n = 1; $n < 100; $n++) {
            $name = DatabaseNames::full($website, 'app', $n === 1 ? 'app' : "app{$n}");
            $used = Database::where(['engine' => $engine, 'name' => $name])->exists()
                || DatabaseUser::where(['engine' => $engine, 'name' => $name])->exists();
            if (! $used) {
                return $name;
            }
        }
        throw ValidationException::withMessages(['app' => 'The website has no free database name for the app.']);
    }

    // The chain of jobs.

    /**
     * The panel applies the result of a job of the install. The JobOutcome transaction runs
     * this.
     *
     * @param  array<string, mixed>  $result
     */
    public static function jobFinished(AgentJob $job, bool $succeeded, array $result): void
    {
        if (! $job->website_id || ! in_array($job->action, [AgentAction::CreateWebsite, AgentAction::CreateDatabase, AgentAction::InstallApp], true)) {
            return;
        }
        $app = WebsiteApp::with('website')->where('website_id', $job->website_id)->where('status', WebsiteApp::INSTALLING)->first();
        if ($app === null || $app->website === null) {
            return;
        }
        $pending = $app->pending_install;
        match ($job->action) {
            // The install job stays for "Try again" on the website (madeAgain()).
            AgentAction::CreateWebsite => $pending !== null && ($succeeded ? self::next($app) : self::failed($app, $job, keepJob: true)),
            // Only the job of the database of the app.
            AgentAction::CreateDatabase => $pending !== null && ($job->payload['name'] ?? null) === ($pending['values']['databaseName'] ?? '')
                && ($succeeded ? self::install($app) : self::failed($app, $job)),
            // The agent stops the website only after a job that it ran. A job that the agent
            // refused, or that did not get to the agent, did not start.
            AgentAction::InstallApp => $succeeded ? self::installed($app, $result) : self::failed($app, $job, stopped: $job->started_at !== null),
        };
    }

    /**
     * The panel makes a failed website again (WebsiteController::createAgain). An install that
     * stopped because the website was not made continues when the website is made: the next
     * jobs of the chain have the database and the passwords that prepare() made.
     */
    public static function madeAgain(Website $website): void
    {
        $app = WebsiteApp::where(['website_id' => $website->id, 'status' => WebsiteApp::FAILED])->whereNotNull('pending_install')->first();
        if ($app === null) {
            return;
        }
        if (! self::canContinue($app)) {
            $app->update(['error' => 'The app pack changed after the panel could not make the website. Remove the website, then install the app again.', 'pending_install' => null]);

            return;
        }
        $app->update(['status' => WebsiteApp::INSTALLING, 'error' => null]);
    }

    /**
     * True when the panel continues the failed install of the app when it makes the website again
     * (madeAgain). The agent installs only the pack with the hash of the job.
     */
    private static function canContinue(WebsiteApp $app): bool
    {
        return $app->status === WebsiteApp::FAILED && $app->pending_install !== null && $app->pack !== null
            && hash('sha256', $app->pack->manifest) === $app->pending_install['manifestSha256'];
    }

    /** The website runs: the panel makes the database, or installs an app with no database. */
    private static function next(WebsiteApp $app): bool
    {
        if ($app->engine === AppManifest::ENGINE_NONE) {
            return self::install($app);
        }
        $database = $app->database()->with('databaseServer.server')->first();
        $server = $database?->databaseServer;
        if ($server === null || $server->server === null) {
            return $app->update(['status' => WebsiteApp::FAILED, 'error' => 'The panel did not install the app, because the database of the app is gone.', 'pending_install' => null]);
        }
        $website = $app->website;
        $values = $app->pending_install['values'];
        // As DatabaseController::store. The panel removes the password from the job when the job ends.
        app(JobDispatcher::class)->dispatch($server->server, AgentAction::CreateDatabase, [
            'websiteId' => $website->id,
            'unixUser' => $website->unix_user,
            'engine' => $database->engine,
            'name' => $database->name,
            'user' => $values['databaseUser'],
            'password' => $values['databasePassword'],
            'access' => 'website',
            'databaseServer' => $server->forAgent(),
        ], "Create database {$database->name}", $website, databaseServer: $server);

        return true;
    }

    /** Sends the install job to the agent, and removes the passwords from the panel. */
    private static function install(WebsiteApp $app): bool
    {
        $website = $app->website;
        app(JobDispatcher::class)->dispatch($website->server, AgentAction::InstallApp, $app->pending_install, "Install {$app->name} on {$website->name}", $website);

        return $app->update(['pending_install' => null]);
    }

    /**
     * The app is ready: a Node.js or Python website gets the start command of the app, the edge
     * proxy serves the website, and the website gets the cron jobs of the app.
     *
     * @param  array<string, mixed>  $result
     */
    private static function installed(WebsiteApp $app, array $result): bool
    {
        $version = $result['app']['version'] ?? null;
        $app->update([
            'status' => WebsiteApp::READY,
            'error' => null,
            'pending_install' => null,
            'installed_at' => now(),
            'app_version' => is_string($version) && Input::valid('packImageVersion', $version) ? $version : $app->app_version,
        ]);
        $website = $app->website;
        $jobs = app(JobDispatcher::class);
        // The agent started the website with the start command of the app (step "Start the app").
        $website->update([
            ...($app->start !== null ? ['command' => $app->start, 'install_command' => null] : []),
            'edge' => WebsiteEdge::change($website, ['enabled' => false]),
        ]);
        $jobs->dispatch($website->server, AgentAction::SetWebsiteEdge, ['websiteId' => $website->id, 'unixUser' => $website->unix_user],
            'Turn off maintenance mode', $website);
        foreach ($app->cron ?? [] as $cron) {
            $website->cronJobs()->create(['schedule' => (string) $cron['schedule'], 'command' => (string) $cron['command'], 'enabled' => true]);
        }
        if (($app->cron ?? []) !== []) {
            $jobs->dispatch($website->server, AgentAction::SetCronJobs, [
                'websiteId' => $website->id,
                'cronJobs' => $website->cronJobs()->get()->map(fn (CronJob $c) => CronJobController::payload($c))->all(),
            ], "Add the cron jobs of {$app->name}", $website);
        }

        return true;
    }

    /**
     * A job of the install failed. The edge proxy keeps the maintenance page. After a failed
     * install job that the agent ran, the agent stopped the container of the website.
     */
    private static function failed(WebsiteApp $app, AgentJob $job, bool $stopped = false, bool $keepJob = false): bool
    {
        $app->update(['status' => WebsiteApp::FAILED, 'error' => self::errorOf($job), ...($keepJob ? [] : ['pending_install' => null])]);
        if ($stopped) {
            $app->website->moveTo(WebsiteStatus::Stopped);
        }

        return true;
    }

    /**
     * The error of a job for the customer. The error of a build or setup command of the app
     * ends with the end of its output, which comes from the container of the website and has
     * no secrets. Each other error is the public error of the job (JobResource).
     */
    private static function errorOf(AgentJob $job): ?string
    {
        $error = trim((string) $job->error);
        if ($job->action === AgentAction::InstallApp && preg_match(self::COMMAND_FAILED, $error)) {
            return Str::limit($error, 4000);
        }

        return JobResource::publicError($job);
    }

    // The other rules of an app website.

    /**
     * The app of a website as the API gives it, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function forWebsite(Website $website): ?array
    {
        $app = $website->app;
        if ($app === null) {
            return null;
        }

        return [
            'slug' => $app->slug,
            'name' => $app->name,
            'version' => $app->app_version,
            'packVersion' => $app->pack_version,
            'engine' => $app->engine,
            'status' => $app->status,
            'error' => $app->error,
            'canContinue' => self::canContinue($app),
            'adminUser' => $app->admin_user,
            'adminUrl' => "https://{$website->name}{$app->admin_path}",
        ];
    }

    /**
     * The panel does not make a staging copy of an app website.
     *
     * @throws ValidationException
     */
    public static function refuseStaging(Website $website): void
    {
        if ($website->app()->exists()) {
            throw ValidationException::withMessages(['website' => 'The panel does not make a staging copy of an app website.']);
        }
    }

    /**
     * The panel refuses a new version and the removal of an app pack while an install of the
     * app runs.
     *
     * @throws ValidationException
     */
    public static function refuseBusyPack(Pack $pack, string $field = 'pack'): void
    {
        if ($pack->isApp() && WebsiteApp::where(['slug' => $pack->slug, 'status' => WebsiteApp::INSTALLING])->exists()) {
            throw ValidationException::withMessages([$field => 'An install of this app runs now. Try again when it ends.']);
        }
    }

    /**
     * A website with an app changes only to a runtime and a version of the app, when its pack
     * is installed.
     *
     * @throws ValidationException
     */
    public static function checkImage(Website $website, Image $image): void
    {
        $pack = $website->app?->pack;
        if ($pack === null || ! $pack->isApp()) {
            return;
        }
        $app = $pack->spec()['app'];
        if (! self::fits($app, $image)) {
            throw ValidationException::withMessages(['imageId' => "The app {$pack->name} needs ".self::runtimeList($app).'.']);
        }
    }
}
