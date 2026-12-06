<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\GitHubApp as GitHubAppRecord;
use App\Models\GitSource;
use App\Services\Audit;
use App\Services\Git\GitHubApp;
use App\Services\Git\GitHubException;
use App\Services\Git\GitHubSources;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The GitHub App of the panel (docs/github-app.md). Only an administrator makes, changes or
 * removes it. The administrator makes the app with the app manifest of GitHub: the panel gives
 * the manifest and a state, GitHub makes the app and sends the browser back with a code, and
 * the panel converts the code into the app and its keys. No answer has a key or a secret.
 */
class GitHubAppController extends Controller
{
    /** The permissions that the app asks for. */
    public const PERMISSIONS = ['contents' => 'read', 'deployments' => 'write', 'metadata' => 'read', 'pull_requests' => 'write', 'statuses' => 'write'];

    /** The events that the app gets. GitHub sends "installation" and "installation_repositories" to each app. */
    public const EVENTS = ['pull_request', 'push'];

    public function __construct(private GitHubApp $github) {}

    public function show(): JsonResponse
    {
        return response()->json(self::answer(GitHubAppRecord::current()));
    }

    /** Starts the manifest flow: gives the address of GitHub and the manifest for the form. */
    public function manifest(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:1', 'max:34', 'regex:/^[\pL\pN ._-]+$/u'],
            'organization' => ['nullable', 'string', 'regex:/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,38})$/'],
        ]);
        abort_if(GitHubAppRecord::current() !== null, 409, 'The panel has a GitHub App. Remove it first.');
        $state = Str::random(43);
        // For one use, for 10 minutes, and for this administrator only.
        Cache::put(self::stateKey($state), ['user' => $request->user()->id, 'organization' => $data['organization'] ?? null], now()->addMinutes(GitHubApp::STATE_MINUTES));
        $panel = GitHubApp::panelUrl();
        $manifest = [
            'name' => trim($data['name']),
            'url' => $panel,
            'description' => 'Deploys repositories to websites on '.config('cloudfactory.panel_domain').', and reports the result on GitHub.',
            'hook_attributes' => ['url' => $panel.'/api/v1/hooks/github', 'active' => true],
            'redirect_url' => $panel.'/settings/github',
            'callback_urls' => [$panel.'/github/connected'],
            // The customers install the app on their own GitHub accounts.
            'public' => true,
            // GitHub gives a user authorisation code with each installation, so that the panel can
            // verify that the user controls the account of the installation.
            'request_oauth_on_install' => true,
            'setup_on_update' => true,
            'default_permissions' => self::PERMISSIONS,
            'default_events' => self::EVENTS,
        ];
        $organization = $data['organization'] ?? null;
        $url = GitHubApp::WEB.($organization ? '/organizations/'.rawurlencode($organization) : '').'/settings/apps/new?state='.rawurlencode($state);

        return response()->json(['url' => $url, 'manifest' => json_encode($manifest, JSON_UNESCAPED_SLASHES)]);
    }

    /** GitHub made the app and sent the browser back with a code: the panel converts the code. */
    public function callback(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{1,100}$/'],
            'state' => ['required', 'string', 'max:100'],
        ]);
        $saved = Cache::pull(self::stateKey($data['state']));
        if (! is_array($saved) || ($saved['user'] ?? null) !== $request->user()->id) {
            throw ValidationException::withMessages(['state' => 'The request is too old, or it is not yours. Start again.']);
        }
        abort_if(GitHubAppRecord::current() !== null, 409, 'The panel has a GitHub App. Remove it first.');
        try {
            $app = $this->github->convertManifest($data['code']);
        } catch (GitHubException $e) {
            GitHubSources::refuse('code', $e);
        }
        $values = self::appValues($app);
        $record = GitHubAppRecord::create($values + ['created_by' => $request->user()->id]);
        Audit::record($request, 'Made GitHub App', $record->name);

        return response()->json(self::answer($record), 201);
    }

    /** New keys of the app. An empty or missing field keeps its current value. */
    public function update(Request $request): JsonResponse
    {
        $app = GitHubAppRecord::current();
        abort_unless($app !== null, 404, 'The panel has no GitHub App.');
        $data = $request->validate([
            'privateKey' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'clientSecret' => ['sometimes', 'nullable', 'string', 'min:20', 'max:255'],
            'webhookSecret' => ['sometimes', 'nullable', 'string', 'min:20', 'max:255'],
        ]);
        $values = [];
        $pem = trim((string) ($data['privateKey'] ?? ''));
        if ($pem !== '') {
            GitHubApp::checkPrivateKey($pem);
            // The key must be for this app: GitHub gives the app of a JWT of the key.
            $candidate = (clone $app)->forceFill(['private_key' => $pem]);
            try {
                $described = $this->github->describeApp($candidate);
            } catch (GitHubException $e) {
                if ($e->reason === 'app_key') {
                    throw ValidationException::withMessages(['privateKey' => 'GitHub refused this key. Generate a new private key on the page of the app.']);
                }
                GitHubSources::refuse('privateKey', $e);
            }
            if (($described['id'] ?? null) !== $app->app_id) {
                throw ValidationException::withMessages(['privateKey' => 'This key is for a different GitHub App.']);
            }
            $values['private_key'] = $pem."\n";
        }
        foreach (['clientSecret' => 'client_secret', 'webhookSecret' => 'webhook_secret'] as $field => $column) {
            if (trim((string) ($data[$field] ?? '')) !== '') {
                $values[$column] = trim((string) $data[$field]);
            }
        }
        if ($values) {
            $app->update($values);
            $this->github->forgetJwt();
            foreach ($app->installations()->pluck('installation_id') as $id) {
                $this->github->forgetTokens((int) $id);
            }
            $names = ['private_key' => 'private key', 'client_secret' => 'client secret', 'webhook_secret' => 'webhook secret'];
            Audit::record($request, 'Changed GitHub App', $app->name.': '.implode(', ', array_map(fn (string $c) => $names[$c], array_keys($values))));
        }

        return response()->json(self::answer($app->refresh()));
    }

    /** Forgets the app and its keys. The administrator deletes the app on GitHub also. */
    public function destroy(Request $request): JsonResponse
    {
        $app = GitHubAppRecord::current();
        abort_unless($app !== null, 404, 'The panel has no GitHub App.');
        $count = GitSource::whereIn('github_installation_id', $app->installations()->select('id'))->count();
        abort_if($count > 0, 409, "{$count} websites deploy with the GitHub App. Change their repository first.");
        foreach ($app->installations()->get() as $installation) {
            $this->github->forgetTokens($installation->installation_id);
            $this->github->forgetRepositories($installation);
        }
        $this->github->forgetJwt();
        $name = $app->name;
        // The installations go with the app.
        $app->delete();
        Audit::record($request, 'Removed GitHub App', $name);

        return response()->json(null, 204);
    }

    /**
     * The answer of GET github/app. It never has the private key, the client secret or the
     * webhook secret.
     *
     * @return array<string, mixed>
     */
    public static function answer(?GitHubAppRecord $app): array
    {
        $panel = GitHubApp::panelUrl();

        return [
            'app' => $app ? [
                'appId' => $app->app_id,
                'slug' => $app->slug,
                'name' => $app->name,
                'owner' => $app->owner_login,
                'ownerType' => $app->owner_type,
                'htmlUrl' => $app->html_url,
                'settingsUrl' => $app->settingsUrl(),
                'installUrl' => $app->installUrl(),
                'clientId' => $app->client_id,
                'permissions' => (object) ($app->permissions ?? []),
                'events' => array_values($app->events ?? []),
                'installations' => $app->installations()->count(),
                'websites' => GitSource::whereIn('github_installation_id', $app->installations()->select('id'))->count(),
                'createdAt' => $app->created_at?->toIso8601String(),
            ] : null,
            'webhookUrl' => $panel.'/api/v1/hooks/github',
            'redirectUrl' => $panel.'/settings/github',
            'callbackUrl' => $panel.'/github/connected',
        ];
    }

    /**
     * The columns of the app from the conversion of the manifest. The panel checks each value,
     * and the keys. The error has no part of the answer.
     *
     * @param  array<string, mixed>  $app
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private static function appValues(array $app): array
    {
        $noKeys = ValidationException::withMessages(['code' => 'GitHub gave an app with no keys. Remove the app on GitHub, and make it again.']);
        foreach (['pem', 'webhook_secret', 'client_id', 'client_secret'] as $key) {
            if (! is_string($app[$key] ?? null) || trim($app[$key]) === '') {
                throw $noKeys;
            }
        }
        try {
            GitHubApp::checkPrivateKey($app['pem'], 'code');
        } catch (ValidationException) {
            throw $noKeys;
        }
        $slug = $app['slug'] ?? null;
        $login = data_get($app, 'owner.login');
        $permissions = is_array($app['permissions'] ?? null) ? array_filter($app['permissions'], fn ($v, $k) => is_string($k) && in_array($v, ['read', 'write', 'admin'], true), ARRAY_FILTER_USE_BOTH) : [];
        ksort($permissions);
        $events = is_array($app['events'] ?? null) ? array_values(array_filter($app['events'], fn ($e) => is_string($e) && preg_match('/^[a-z_]{1,50}$/', $e))) : [];
        sort($events);
        if (! is_int($app['id'] ?? null) || $app['id'] < 1 || ! is_string($slug) || ! preg_match('/^[a-z0-9][a-z0-9-]{0,99}$/', $slug)
            || ! is_string($app['name'] ?? null) || mb_strlen($app['name']) > 100
            || ! is_string($login) || ! preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,38})$/', $login)
            || ! in_array(data_get($app, 'owner.type'), ['User', 'Organization'], true)
            || ! preg_match('/^[A-Za-z0-9._-]{1,100}$/', $app['client_id'])) {
            throw ValidationException::withMessages(['code' => GitHubApp::TEXTS['unexpected']]);
        }

        return [
            'app_id' => $app['id'],
            'slug' => $slug,
            'name' => $app['name'],
            'owner_login' => $login,
            'owner_type' => data_get($app, 'owner.type'),
            // The address comes from the slug, not from the answer.
            'html_url' => GitHubApp::WEB.'/apps/'.$slug,
            'client_id' => $app['client_id'],
            'client_secret' => $app['client_secret'],
            'private_key' => $app['pem'],
            'webhook_secret' => $app['webhook_secret'],
            'permissions' => $permissions,
            'events' => $events,
        ];
    }

    private static function stateKey(string $state): string
    {
        return 'github:state:manifest:'.hash('sha256', $state);
    }
}
