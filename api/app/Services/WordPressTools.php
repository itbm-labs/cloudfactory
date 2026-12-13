<?php

namespace App\Services;

use App\Enums\AgentAction;
use App\Http\Resources\JobResource;
use App\Models\AgentJob;
use App\Models\WordPressCommand;
use App\Models\WordPressSite;
use App\Validation\Input;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The WordPress tools (docs/wordpress.md): the plugins, the themes, the users, the one-time
 * sign-in links and the debug mode of a WordPress site. The panel makes the WP-CLI commands,
 * and the agent runs them in the container of the website as the website user, with the job
 * ConfigureWordPress. A value that must not be in the arguments, for example a new password,
 * goes on stdin. The panel removes stdin from the job when the job ends (JobOutcome).
 *
 * A change that can stop WordPress, for example the activation of a plugin, has a check: the
 * agent then loads WordPress with its plugins and its theme. When WordPress does not load,
 * the agent runs the undo commands, for example "plugin deactivate", and the job fails.
 */
final class WordPressTools
{
    /** The parameter of the sign-in links (agent/internal/actions/wpmu/cloudfactory-sign-in.php). */
    public const SIGN_IN_PARAMETER = 'cloudfactory-sign-in';

    /** A sign-in link works one time, in the 5 minutes after the agent writes it. */
    public const SIGN_IN_SECONDS = 300;

    /** The kinds of items that the tools install, change and delete. */
    public const KINDS = ['plugin', 'theme'];

    /** The global options of WP-CLI for a command that must work when a plugin or a theme is broken. */
    private const SAFE = ['--skip-plugins', '--skip-themes'];

    /** The statuses of the plugins that WordPress loads from other directories. The tools do not change them. */
    private const FIXED = ['must-use', 'dropin'];

    /** The role of the WordPress users that can open wp-admin. */
    private const ADMINISTRATOR = 'administrator';

    /**
     * The validation rules of an install: a slug from WordPress.org or the https address of a
     * ZIP file, and the activation.
     *
     * @return array<string, mixed>
     */
    public static function installRules(): array
    {
        return [
            'source' => ['required', 'string', 'max:1000', function (string $attribute, mixed $value, \Closure $fail) {
                $valid = str_starts_with((string) $value, 'https://') ? Input::valid('wordpressPackageUrl', $value) : Input::valid('wordpressSlug', $value);
                if (! $valid) {
                    $fail('Enter a slug from WordPress.org, for example akismet, or the https:// address of a ZIP file.');
                }
            }],
            'activate' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Installs a plugin or a theme. A slug from WordPress.org can also activate it, with the
     * check that WordPress loads. An item from an address installs inactive, because the panel
     * does not know its name before the install.
     *
     * @throws ValidationException
     */
    public static function install(WordPressSite $site, string $kind, string $source, bool $activate, ?int $userId): AgentJob
    {
        $url = str_starts_with($source, 'https://');
        if ($activate && $url) {
            throw ValidationException::withMessages(['activate' => "A {$kind} from an address installs inactive. Activate it in the list after the install."]);
        }
        if (! $url && self::item($site, $kind, $source) !== null) {
            throw ValidationException::withMessages(['source' => "The site has the {$kind} {$source}."]);
        }
        $args = [$kind, 'install', $source];
        $options = ['purgeCache' => $activate];
        if ($activate) {
            $args[] = '--activate';
            $options += self::undoActivation($kind, $source);
        }
        $name = $url ? basename((string) parse_url($source, PHP_URL_PATH)) : $source;

        return self::dispatch($site, 'Install the WordPress '.$kind.' '.Str::limit($name, 60), [self::step($args)], $options, $userId);
    }

    /**
     * Activates or deactivates a plugin, or activates a theme. An activation has the check that
     * WordPress loads. A deactivation works also when the plugin is broken.
     *
     * @throws ValidationException
     */
    public static function setActive(WordPressSite $site, string $kind, string $name, bool $active, ?int $userId): AgentJob
    {
        $item = self::changeableItem($site, $kind, $name);
        // The parent of the active child theme has the status "parent": it is not the active theme.
        $on = $item['status'] === 'active';
        if ($kind === 'theme' && ! $active) {
            throw ValidationException::withMessages(['active' => 'Activate a different theme. WordPress always has one active theme.']);
        }
        if ($active === $on) {
            throw ValidationException::withMessages(['active' => "The {$kind} {$name} is ".($on ? 'active' : 'inactive').' already.']);
        }
        if (! $active) {
            WordPressObjectCache::refusePluginChange($site, $kind, $name);

            return self::dispatch($site, "Deactivate the WordPress plugin {$name}", self::deactivation($name), ['purgeCache' => true], $userId);
        }

        return self::dispatch($site, "Activate the WordPress {$kind} {$name}", [self::step([$kind, 'activate', $name])],
            ['purgeCache' => true, ...self::undoActivation($kind, $name)], $userId);
    }

    /**
     * Deletes a plugin or a theme. An active plugin deactivates first (deactivation). Then the
     * plugin uninstalls: WordPress runs its uninstall code, as "Delete" in wp-admin does. The
     * active theme and its parent theme stay.
     *
     * @throws ValidationException
     */
    public static function delete(WordPressSite $site, string $kind, string $name, ?int $userId): AgentJob
    {
        $item = self::changeableItem($site, $kind, $name);
        WordPressObjectCache::refusePluginChange($site, $kind, $name);
        if ($kind === 'theme' && in_array($item['status'], ['active', 'parent'], true)) {
            throw ValidationException::withMessages(['name' => "The site uses the theme {$name}. Activate a different theme first."]);
        }
        $steps = $kind === 'plugin'
            ? [...($item['status'] === 'active' ? self::deactivation($name) : []), self::step(['plugin', 'uninstall', $name, '--deactivate', ...self::SAFE])]
            : [self::step(['theme', 'delete', $name, ...self::SAFE])];

        return self::dispatch($site, "Delete the WordPress {$kind} {$name}", $steps, ['purgeCache' => $kind === 'plugin'], $userId);
    }

    /**
     * Gives a WordPress user a new password. The panel shows the password one time. It goes to
     * WP-CLI on stdin.
     *
     * @return array{0: AgentJob, 1: string} The job and the new password.
     *
     * @throws ValidationException
     */
    public static function setPassword(WordPressSite $site, int $wordpressUserId, ?int $userId): array
    {
        $user = self::user($site, $wordpressUserId);
        $password = Input::databasePassword();
        $job = self::dispatch($site, 'Set the password of the WordPress user '.$user['login'],
            [self::step(['user', 'update', (string) $user['id'], '--skip-email', '--prompt=user_pass', ...self::SAFE], $password."\n")], [], $userId);

        return [$job, $password];
    }

    /**
     * Makes a one-time sign-in link to wp-admin. The panel gives the token one time and does
     * not keep it. The agent writes the SHA-256 hash of the token, the user and the end time to
     * the option cloudfactory_sign_in, and the must-use plugin accepts the token one time. The
     * 5 minutes start when the agent writes the link, also when the job waits for a different
     * job of the site.
     *
     * @return array{job: AgentJob, url: string, expiresInSeconds: int, user: array{id: int|null, login: string}}
     *
     * @throws ValidationException
     */
    public static function signIn(WordPressSite $site, ?int $wordpressUserId): array
    {
        $user = $wordpressUserId !== null ? self::user($site, $wordpressUserId) : self::administrator($site);
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $link = ['tokenHash' => hash('sha256', $token), ...($user['id'] !== null ? ['userId' => $user['id']] : ['userLogin' => $user['login']]), 'seconds' => self::SIGN_IN_SECONDS];
        $job = self::dispatch($site, 'Make a sign-in link to WordPress', [], ['signIn' => $link, 'noCheck' => true, 'history' => false], null);

        return ['job' => $job, 'url' => self::signInBase($site).'/wp-login.php?'.self::SIGN_IN_PARAMETER.'='.$token, 'expiresInSeconds' => self::SIGN_IN_SECONDS, 'user' => $user];
    }

    /**
     * The start of a sign-in link: always https, with the host of the site address when the
     * website has that domain and the domain is verified, and the directory of a WordPress in a
     * directory. A site address with http or a different host must not get the token.
     */
    private static function signInBase(WordPressSite $site): string
    {
        $website = $site->website;
        $parts = parse_url((string) $site->site_url) ?: [];
        $host = Str::lower((string) ($parts['host'] ?? ''));
        $known = $host !== '' && ! isset($parts['port'])
            && ($host === $website->name || $website->domains()->where('name', $host)->whereNotNull('verified_at')->exists());
        $path = $known ? rtrim((string) ($parts['path'] ?? ''), '/') : '';

        return 'https://'.($known ? $host : $website->name).$path;
    }

    /**
     * Turns the debug mode of WordPress on or off: WP_DEBUG in wp-config.php. With debug on,
     * WordPress reports all PHP errors to the log of the website. WP_DEBUG_DISPLAY is false, so
     * that the visitors do not see the errors. WP_DEBUG_LOG is false, because each visitor can
     * read wp-content/debug.log.
     */
    public static function setDebug(WordPressSite $site, bool $on, ?int $userId): AgentJob
    {
        $steps = $on
            ? [
                self::step(['config', 'set', 'WP_DEBUG_DISPLAY', 'false', '--raw', '--type=constant']),
                self::step(['config', 'set', 'WP_DEBUG_LOG', 'false', '--raw', '--type=constant']),
                self::step(['config', 'set', 'WP_DEBUG', 'true', '--raw', '--type=constant']),
            ]
            : [self::step(['config', 'set', 'WP_DEBUG', 'false', '--raw', '--type=constant'])];

        return self::dispatch($site, 'Turn '.($on ? 'on' : 'off').' the debug mode of WordPress', $steps, [], $userId);
    }

    /**
     * The panel applies the result of a ConfigureWordPress job (WordPress::jobFinished). The
     * history of the WP-CLI commands gets the output.
     *
     * @param  array<string, mixed>  $result
     */
    public static function jobFinished(AgentJob $job, ?WordPressSite $site, bool $succeeded, array $result): void
    {
        $failed = array_values(array_filter((array) ($result['failed'] ?? []), 'is_array'));
        WordPressCommand::where('agent_job_id', $job->id)->update($succeeded
            ? ['status' => 'done', 'exit_code' => $failed === [] ? 0 : 1, 'output' => Str::limit((string) ($result['output'] ?? ''), 16000), 'ran_at' => now()]
            : ['status' => 'failed', 'output' => Str::limit(trim(((string) ($result['output'] ?? ''))."\n".JobResource::publicError($job)), 16000), 'ran_at' => now()]);
        if (! $site) {
            return;
        }
        // After a failed change, the agent reads the site again, so the panel shows the plugins
        // and the themes as they are now.
        if (is_array($result['wordpress'] ?? null)) {
            WordPress::apply($site, $result['wordpress'], ! $succeeded || $site->status === WordPressSite::FAILED ? [] : ['status' => WordPressSite::READY]);
        }
        if (! $succeeded) {
            return;
        }
        $website = $site->website;
        if (($job->payload['purgeCache'] ?? false) && $website && WebsiteCache::active($website)) {
            WebsiteCache::purge($website, app(JobDispatcher::class));
        }
    }

    /**
     * The users that the agent reports, with checked values.
     *
     * @return list<array{id: int, login: string, email: string, displayName: string, roles: list<string>}>
     */
    public static function users(mixed $users): array
    {
        $out = [];
        foreach (is_array($users) ? array_slice($users, 0, 500) : [] as $u) {
            if (! is_array($u) || ! is_int($u['id'] ?? null) || $u['id'] < 1 || ! is_string($u['login'] ?? null)) {
                continue;
            }
            $out[] = [
                'id' => $u['id'],
                'login' => Str::limit($u['login'], 60, ''),
                'email' => Str::limit((string) ($u['email'] ?? ''), 100, ''),
                'displayName' => Str::limit((string) ($u['displayName'] ?? ''), 250, ''),
                'roles' => array_values(array_map(fn ($r) => Str::limit((string) $r, 60, ''), array_slice(array_filter((array) ($u['roles'] ?? []), 'is_string'), 0, 10))),
            ];
        }

        return $out;
    }

    /**
     * Sends the job. The history of the WP-CLI commands gets the commands with no stdin.
     *
     * @param  list<array{args: list<string>, stdin?: string, optional?: bool}>  $steps
     * @param  array<string, mixed>  $options  checkLoads, undo, activatesTheme, signIn, noCheck, purgeCache and history.
     */
    private static function dispatch(WordPressSite $site, string $title, array $steps, array $options, ?int $userId): AgentJob
    {
        $website = $site->website;
        $history = $options['history'] ?? true;
        unset($options['history']);
        $job = app(JobDispatcher::class)->dispatch($website->server, AgentAction::ConfigureWordPress,
            ['websiteId' => $website->id, 'steps' => $steps, ...$options], $title, $website);
        if ($history) {
            $command = implode('; ', array_map(fn (array $s) => WordPress::redact($s['args']), $steps));
            $website->wordpressCommands()->create(['agent_job_id' => $job->id, 'user_id' => $userId, 'command' => Str::limit($command, 1990), 'status' => 'running']);
        }

        return $job;
    }

    /**
     * One WP-CLI command of a job.
     *
     * @param  list<string>  $args
     * @return array{args: list<string>, stdin?: string}
     */
    private static function step(array $args, string $stdin = ''): array
    {
        return ['args' => $args] + ($stdin !== '' ? ['stdin' => $stdin] : []);
    }

    /**
     * The check that WordPress loads after an activation, with the undo: the plugin goes
     * inactive, or the agent activates the theme that was active just before the change.
     *
     * @return array{checkLoads: true, undo?: list<array{args: list<string>}>, activatesTheme?: string}
     */
    private static function undoActivation(string $kind, string $name): array
    {
        return ['checkLoads' => true] + ($kind === 'plugin'
            ? ['undo' => [self::step(['plugin', 'deactivate', $name, ...self::SAFE])]]
            : ['activatesTheme' => $name]);
    }

    /**
     * The deactivation of a plugin. The first command loads the plugin, so its own deactivation
     * code runs, as in wp-admin. When the plugin or a different plugin stops WordPress, that
     * command fails, and the second command deactivates the plugin with no plugins loaded.
     * After the first command, the second only says that the plugin is not active.
     *
     * @return list<array{args: list<string>, optional?: bool}>
     */
    private static function deactivation(string $name): array
    {
        return [['args' => ['plugin', 'deactivate', $name], 'optional' => true], self::step(['plugin', 'deactivate', $name, ...self::SAFE])];
    }

    /**
     * A plugin or a theme of the last check, or null.
     *
     * @return array{name: string, title: string, status: string, version: string, update: string|null}|null
     */
    private static function item(WordPressSite $site, string $kind, string $name): ?array
    {
        foreach (($kind === 'plugin' ? $site->plugins : $site->themes) ?? [] as $item) {
            if (is_array($item) && ($item['name'] ?? null) === $name) {
                return $item;
            }
        }

        return null;
    }

    /**
     * A plugin or a theme that the tools can change.
     *
     * @return array{name: string, title: string, status: string, version: string, update: string|null}
     *
     * @throws ValidationException
     */
    private static function changeableItem(WordPressSite $site, string $kind, string $name): array
    {
        $item = self::item($site, $kind, $name);
        if ($item === null) {
            throw ValidationException::withMessages(['name' => "The site does not have the {$kind} {$name}. Check WordPress, then try again."]);
        }
        if (in_array($item['status'], self::FIXED, true)) {
            throw ValidationException::withMessages(['name' => "{$name} is a {$item['status']} plugin. WordPress always loads it, so the panel does not change it."]);
        }
        if ($item['status'] === 'active-network') {
            throw ValidationException::withMessages(['name' => "{$name} is active on the network of the multisite. Use WP-CLI with --network to change it."]);
        }

        return $item;
    }

    /**
     * A WordPress user of the last check.
     *
     * @return array{id: int, login: string}
     *
     * @throws ValidationException
     */
    private static function user(WordPressSite $site, int $id): array
    {
        if ($site->users === null) {
            throw ValidationException::withMessages(['user' => 'The panel does not know the users of this site. Check WordPress, then try again.']);
        }
        foreach ($site->users as $u) {
            if (($u['id'] ?? null) === $id) {
                return ['id' => $id, 'login' => (string) $u['login']];
            }
        }
        throw ValidationException::withMessages(['user' => "The site has no user with the ID {$id}. Check WordPress, then try again."]);
    }

    /**
     * The administrator of a sign-in link with no user: the first administrator that the panel
     * made, or else the first administrator of the last check.
     *
     * @return array{id: int|null, login: string}
     *
     * @throws ValidationException
     */
    private static function administrator(WordPressSite $site): array
    {
        $admins = array_values(array_filter($site->users ?? [], fn ($u) => in_array(self::ADMINISTRATOR, $u['roles'] ?? [], true)));
        foreach ($admins as $u) {
            if ($u['login'] === $site->admin_user) {
                return ['id' => $u['id'], 'login' => $u['login']];
            }
        }
        if ($admins !== []) {
            return ['id' => $admins[0]['id'], 'login' => $admins[0]['login']];
        }
        if ($site->users === null && $site->admin_user) {
            return ['id' => null, 'login' => $site->admin_user];
        }
        throw ValidationException::withMessages(['user' => 'The site has no administrator. Check WordPress, or select a user.']);
    }
}
