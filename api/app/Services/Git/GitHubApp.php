<?php

namespace App\Services\Git;

use App\Models\GitHubApp as GitHubAppRecord;
use App\Models\GitHubInstallation;
use App\Models\GitSource;
use App\Providers\DemoServiceProvider;
use App\Services\Deploys\Webhook;
use App\Validation\Input;
use Firebase\JWT\JWT;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * The requests of the panel to GitHub for the GitHub App (docs/github-app.md): the JWT of the
 * app, the installation tokens, the repositories, the branches, the commit statuses and the
 * comments on pull requests.
 *
 * The panel calls only https://api.github.com and https://github.com, with a time limit, and
 * follows no redirect. Each token is limited to the repositories and the permissions that its
 * use needs. The panel never writes a token, a key, a JWT or a code to a log, a job or an
 * exception message. The demonstration mode uses App\Demo\DemoGitHubApp, which makes no request.
 */
class GitHubApp
{
    public const API = 'https://api.github.com';

    public const WEB = 'https://github.com';

    /** The version of the REST API that the code and the tests use. */
    public const API_VERSION = '2022-11-28';

    /** The time limit of one request, in seconds. */
    public const TIMEOUT = 10;

    public const CONNECT_TIMEOUT = 5;

    /** "exp" of the JWT: 9 minutes after now. GitHub permits at most 10 minutes. */
    public const JWT_SECONDS = 540;

    /** "iat" of the JWT: 60 seconds in the past, for a clock that is a little late. */
    public const JWT_EARLY = 60;

    /** The object keeps its JWT for at most this number of seconds. */
    private const JWT_KEEP = 300;

    /** The panel uses a kept token only while it has 5 more minutes. */
    public const TOKEN_MARGIN = 300;

    /**
     * The format of an installation token. The agent checks the same format. "\z" is the end of
     * the text: in PHP, "$" also agrees with a final line break, which the agent refuses.
     */
    public const TOKEN = '/^ghs_[A-Za-z0-9_]{20,251}\z/';

    /** The format of a user token of a GitHub App. */
    private const USER_TOKEN = '/^gh[ou]_[A-Za-z0-9_]{20,251}\z/';

    /** "owner/name". GitHub user and organisation names have at most 39 characters. */
    public const REPOSITORY = '#^[A-Za-z0-9](?:[A-Za-z0-9-]{0,38})/[A-Za-z0-9._-]{1,100}\z#';

    /** The repository list has at most 5 pages of 100. */
    public const MAX_REPOSITORIES = 500;

    /** The pages of GET /user/installations that the panel reads at most. */
    private const MAX_USER_PAGES = 10;

    /** The list of repositories stays in the cache for this number of seconds. */
    public const LIST_SECONDS = 60;

    /** The context of the commit status of a website, and of a preview. */
    public const CONTEXT = 'Cloudfactory';

    public const PREVIEW_CONTEXT = 'Cloudfactory preview';

    /** A state value (manifest, connection) is good for 10 minutes, and for one use. */
    public const STATE_MINUTES = 10;

    /** The states of a commit status. */
    public const STATES = ['pending', 'success', 'failure', 'error'];

    /** The states of a deployment status. */
    public const DEPLOYMENT_STATES = ['error', 'failure', 'in_progress', 'inactive', 'queued', 'success'];

    /** The name of a GitHub environment of a deployment: the name of a website, or "preview/pr-<number>". */
    public const ENVIRONMENT = '#^[A-Za-z0-9][A-Za-z0-9._/-]{0,254}\z#';

    /** The permission of the token of the deployments. */
    private const DEPLOYMENTS = ['deployments' => 'write'];

    /** The texts of the errors that have no value in them (docs/github-app.md#messages). */
    public const TEXTS = [
        'app_key' => 'The GitHub App of the panel does not operate. Speak to your provider.',
        'bad_code' => 'The code from GitHub is too old, or the panel used it already. Start again in the panel.',
        'demo' => 'The demonstration mode makes no request to GitHub.',
        'no_app' => 'The panel has no GitHub App. Speak to your provider.',
        'no_user_access' => 'Your GitHub user does not control this GitHub account. Sign in to GitHub as the user of the account, or as a user with admin access to each repository of the app.',
        'rate_limit' => 'GitHub refused the request because of its rate limit. Try again later.',
        'unavailable' => 'GitHub did not answer. Try again in a few minutes.',
        'unexpected' => 'GitHub gave an answer that the panel does not expect. Try again later.',
        'wrong_customer' => 'The GitHub account of this website belongs to a different customer. Select a GitHub account of the customer of the website.',
    ];

    /** @var array<string, array{token: string, expiresAt: int}> the tokens that this object got, by cache key */
    private array $tokens = [];

    /** @var array{key: string, value: string, until: int}|null */
    private ?array $jwt = null;

    /** A request to GitHub. $base is self::API or self::WEB. The panel follows no redirect. */
    public static function http(string $base): PendingRequest
    {
        if (! in_array($base, [self::API, self::WEB], true)) {
            throw new \LogicException('The panel calls only api.github.com and github.com.');
        }

        return Http::baseUrl($base)
            ->timeout(self::TIMEOUT)
            ->connectTimeout(self::CONNECT_TIMEOUT)
            ->withOptions(['allow_redirects' => false])
            ->withHeaders([
                'Accept' => 'application/vnd.github+json',
                'X-GitHub-Api-Version' => self::API_VERSION,
                // A generic name: no data of the panel or of a customer.
                'User-Agent' => 'Cloudfactory-Panel',
            ]);
    }

    /** The address of the panel, for the links in a commit status and in a comment. */
    public static function panelUrl(): string
    {
        return 'https://'.config('cloudfactory.panel_domain');
    }

    /** True for "owner/name" in the format of GitHub. */
    public static function validFullName(mixed $fullName): bool
    {
        return is_string($fullName) && preg_match(self::REPOSITORY, $fullName) === 1
            && ! in_array(substr($fullName, strpos($fullName, '/') + 1), ['.', '..'], true);
    }

    /**
     * The JWT of the app, signed with its private key (RS256). The object keeps it for at most
     * 5 minutes. It never goes to the cache, a log or an exception.
     *
     * @throws GitHubException
     */
    public function jwt(GitHubAppRecord $app): string
    {
        $now = Carbon::now()->getTimestamp();
        $key = hash('sha256', $app->app_id.' '.$app->client_id.' '.$app->private_key);
        if ($this->jwt !== null && $this->jwt['key'] === $key && $this->jwt['until'] > $now) {
            return $this->jwt['value'];
        }
        try {
            $value = JWT::encode([
                'iat' => $now - self::JWT_EARLY,
                'exp' => $now + self::JWT_SECONDS,
                // GitHub accepts the client ID as the issuer.
                'iss' => $app->client_id,
            ], (string) $app->private_key, 'RS256');
        } catch (\Throwable) {
            throw new GitHubException('app_key', self::TEXTS['app_key']);
        }
        $this->jwt = ['key' => $key, 'value' => $value, 'until' => $now + self::JWT_KEEP];

        return $value;
    }

    /** Forgets the JWT of this object, for example after a change of the key. */
    public function forgetJwt(): void
    {
        $this->jwt = null;
    }

    /**
     * Checks a private key of an app: an RSA key of 2048 bits or more. The message never has a
     * part of the key.
     *
     * @throws ValidationException
     */
    public static function checkPrivateKey(mixed $pem, string $field = 'privateKey'): void
    {
        $key = is_string($pem) && $pem !== '' ? @openssl_pkey_get_private($pem) : false;
        $details = $key !== false ? openssl_pkey_get_details($key) : false;
        // OpenSSL keeps its errors in a queue. The next call must not read them.
        while (openssl_error_string() !== false) {
        }
        if (! is_array($details) || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA || ($details['bits'] ?? 0) < 2048) {
            throw ValidationException::withMessages([$field => 'Paste the private key of the app: the .pem file that GitHub gave.']);
        }
    }

    /**
     * Converts the code of the manifest flow into the app (POST /app-manifests/{code}/conversions).
     * The answer has the private key, the client secret and the webhook secret.
     *
     * @return array<string, mixed>
     *
     * @throws GitHubException
     */
    public function convertManifest(string $code): array
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,100}$/', $code) !== 1) {
            throw new GitHubException('bad_code', 'The code from GitHub is too old, or the panel used it already. Make the app again.');
        }
        $template = 'POST /app-manifests/{code}/conversions';
        $response = $this->request(self::API, 'POST', '/app-manifests/'.rawurlencode($code).'/conversions', $template);
        if (in_array($response->status(), [404, 422], true)) {
            self::log($response, $template);

            throw new GitHubException('bad_code', 'The code from GitHub is too old, or the panel used it already. Make the app again.');
        }
        if ($response->status() !== 201 || ! is_array($response->json())) {
            throw $this->failure($response, $template);
        }

        return $response->json();
    }

    /**
     * The app of a private key (GET /app with a JWT of the key). The panel checks that a new
     * key is for its app.
     *
     * @return array<string, mixed>
     *
     * @throws GitHubException
     */
    public function describeApp(GitHubAppRecord $app): array
    {
        $template = 'GET /app';
        $response = $this->request(self::API, 'GET', '/app', $template, bearer: $this->jwt($app));
        if ($response->status() === 401) {
            self::log($response, $template);
            $this->forgetJwt();

            throw new GitHubException('app_key', self::TEXTS['app_key']);
        }
        if ($response->status() !== 200 || ! is_array($response->json())) {
            throw $this->failure($response, $template);
        }

        return $response->json();
    }

    /**
     * Verifies that the GitHub user who connected an account controls the account of the
     * installation. The code is the user authorisation that GitHub gives with the installation.
     * The panel gets a user token, finds the installation in the installations of the user, does
     * the checks of controlInstallation(), and revokes the token. It never keeps the token. Gives
     * the entry of the installation from GET /user/installations.
     *
     * @return array<string, mixed>
     *
     * @throws GitHubException "no_access" when the user does not control the account of the installation
     */
    public function userInstallation(GitHubAppRecord $app, string $code, int $installationId): array
    {
        $template = 'POST /login/oauth/access_token';
        $response = $this->request(self::WEB, 'POST', '/login/oauth/access_token', $template, form: [
            'client_id' => $app->client_id,
            'client_secret' => (string) $app->client_secret,
            'code' => $code,
            'redirect_uri' => self::panelUrl().'/github/connected',
        ], accept: 'application/json');
        if ($response->status() !== 200) {
            throw $this->failure($response, $template);
        }
        $token = $response->json('access_token');
        if (! is_string($token) || preg_match(self::USER_TOKEN, $token) !== 1) {
            // GitHub gives status 200 with "error" for a code that is too old or used.
            self::log($response, $template);

            throw new GitHubException('bad_code', self::TEXTS['bad_code']);
        }
        try {
            $entry = $this->findUserInstallation($app, $token, $installationId);
            $this->controlInstallation($app, $token, $installationId, $entry);

            return $entry;
        } finally {
            $this->revokeUserToken($app, $token);
        }
    }

    /**
     * The entry of the installation in GET /user/installations of a user token. GitHub lists an
     * installation when the user can access one or more of its repositories, so the entry alone
     * does not show that the user controls the account.
     *
     * @return array<string, mixed>
     *
     * @throws GitHubException "no_access" when the installation is not in the list
     */
    private function findUserInstallation(GitHubAppRecord $app, string $token, int $installationId): array
    {
        $template = 'GET /user/installations';
        for ($page = 1; $page <= self::MAX_USER_PAGES; $page++) {
            $list = $this->request(self::API, 'GET', '/user/installations', $template, bearer: $token, query: ['per_page' => 100, 'page' => $page]);
            $items = $list->json('installations');
            if ($list->status() !== 200 || ! is_array($items)) {
                throw $this->failure($list, $template);
            }
            foreach ($items as $item) {
                if (is_array($item) && ($item['id'] ?? null) === $installationId && ($item['app_id'] ?? null) === $app->app_id) {
                    return $item;
                }
            }
            if (count($items) < 100) {
                break;
            }
        }

        throw new GitHubException('no_access', self::TEXTS['no_user_access']);
    }

    /**
     * Verifies that the user of the token controls the account of the installation, and not only
     * one repository of it. A collaborator on one repository of an organisation must not get the
     * other repositories of the organisation.
     *
     * - A user account: the GitHub user is the account (GET /user).
     * - An organisation: the user has admin access to each repository of the installation. The
     *   list of the user (GET /user/installations/{id}/repositories) has each repository of the
     *   installation (the total of GET /installation/repositories), and each one with "admin".
     *
     * @param  array<string, mixed>  $entry
     *
     * @throws GitHubException
     */
    private function controlInstallation(GitHubAppRecord $app, string $token, int $installationId, array $entry): void
    {
        $account = $entry['account'] ?? null;
        $login = is_array($account) ? ($account['login'] ?? null) : null;
        if (! is_array($account) || ! is_int($account['id'] ?? null) || ! is_string($login) || preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,38})\z/', $login) !== 1
            || ! in_array($account['type'] ?? null, ['User', 'Organization'], true)) {
            throw new GitHubException('unexpected', self::TEXTS['unexpected']);
        }
        if ($account['type'] === 'User') {
            $template = 'GET /user';
            $response = $this->request(self::API, 'GET', '/user', $template, bearer: $token);
            if ($response->status() !== 200 || ! is_int($response->json('id'))) {
                throw $this->failure($response, $template);
            }
            if ($response->json('id') !== $account['id']) {
                throw new GitHubException('no_access', self::TEXTS['no_user_access']);
            }

            return;
        }
        // GitHub gives no token for a suspended installation, so the panel cannot count its repositories.
        if (($entry['suspended_at'] ?? null) !== null) {
            throw new GitHubException('suspended', "The GitHub App is suspended on the GitHub account {$login}. Unsuspend it on GitHub, then connect the account again.");
        }
        $total = $this->installationRepositoryCount($app, $installationId, $login);
        if ($total < 1) {
            throw new GitHubException('no_access', "The GitHub App has no access to the repositories of the GitHub account {$login}. Give the app access on GitHub.");
        }
        if ($total > self::MAX_USER_PAGES * 100) {
            throw new GitHubException('no_access', 'The panel can verify at most '.(self::MAX_USER_PAGES * 100).' repositories of an organisation. Give the app access to fewer repositories on GitHub.');
        }
        $template = 'GET /user/installations/{id}/repositories';
        $ids = [];
        for ($page = 1; $page <= self::MAX_USER_PAGES; $page++) {
            $response = $this->request(self::API, 'GET', '/user/installations/'.$installationId.'/repositories', $template,
                bearer: $token, query: ['per_page' => 100, 'page' => $page]);
            $items = $response->json('repositories');
            if ($response->status() !== 200 || ! is_array($items)) {
                throw $this->failure($response, $template, notFound: new GitHubException('no_access', self::TEXTS['no_user_access']));
            }
            foreach ($items as $item) {
                if (! is_array($item) || ! is_int($item['id'] ?? null)) {
                    throw $this->failure($response, $template);
                }
                // A user with read or write access to a repository cannot manage the app on it.
                if (($item['permissions']['admin'] ?? null) !== true) {
                    throw new GitHubException('no_access', self::TEXTS['no_user_access']);
                }
                $ids[$item['id']] = true;
            }
            if (count($items) < 100) {
                break;
            }
        }
        // The user cannot access each repository of the installation.
        if (count($ids) < $total) {
            throw new GitHubException('no_access', self::TEXTS['no_user_access']);
        }
    }

    /**
     * The number of repositories that an installation can read (GET /installation/repositories),
     * with a new token that reads only the metadata. The panel does not keep the token.
     *
     * @throws GitHubException
     */
    private function installationRepositoryCount(GitHubAppRecord $app, int $installationId, string $login): int
    {
        // The installation is not in the panel yet.
        $installation = new GitHubInstallation(['installation_id' => $installationId, 'account_login' => $login, 'state' => GitHubInstallation::ACTIVE]);
        $installation->setRelation('app', $app);
        $token = $this->installationToken($installation, [], ['metadata' => 'read'], false);
        $template = 'GET /installation/repositories';
        $response = $this->request(self::API, 'GET', '/installation/repositories', $template, bearer: $token, query: ['per_page' => 1]);
        $total = $response->json('total_count');
        if ($response->status() !== 200 || ! is_int($total) || $total < 0) {
            throw $this->failure($response, $template);
        }

        return $total;
    }

    /**
     * A token of the installation, limited to the repositories and the permissions. $reuse false
     * makes a new token and does not keep it (the token of a deploy). A kept token is encrypted
     * in the cache.
     *
     * @param  list<int>  $repositoryIds  empty: all repositories of the installation
     * @param  array<string, 'read'|'write'>  $permissions
     *
     * @throws GitHubException
     */
    public function installationToken(GitHubInstallation $installation, array $repositoryIds, array $permissions, bool $reuse = true, ?string $repository = null): string
    {
        if (! $installation->isActive()) {
            throw self::stateError($installation);
        }
        $app = $installation->app;
        if (! $app) {
            throw new GitHubException('no_app', self::TEXTS['no_app']);
        }
        $ids = array_values(array_unique(array_map('intval', $repositoryIds)));
        sort($ids);
        ksort($permissions);
        $key = self::tokenKey($installation->installation_id, $ids, $permissions);
        if ($reuse && ($kept = $this->kept($key)) !== null) {
            return $kept;
        }
        $template = 'POST /app/installations/{id}/access_tokens';
        $response = $this->request(self::API, 'POST', '/app/installations/'.$installation->installation_id.'/access_tokens', $template,
            bearer: $this->jwt($app), json: ($ids ? ['repository_ids' => $ids] : []) + ['permissions' => $permissions]);
        $status = $response->status();
        if ($status >= 500 || self::rateLimited($response)) {
            throw $this->failure($response, $template);
        }
        if ($status === 401) {
            self::log($response, $template);
            $this->forgetJwt();

            throw new GitHubException('app_key', self::TEXTS['app_key']);
        }
        if ($status === 403 && str_contains(strtolower((string) $response->json('message')), 'suspended')) {
            self::log($response, $template);
            $installation->update(['state' => GitHubInstallation::SUSPENDED]);
            $this->forgetTokens($installation->installation_id);

            throw self::stateError($installation);
        }
        if ($status === 404) {
            self::log($response, $template);
            $installation->update(['state' => GitHubInstallation::REMOVED]);
            $this->forgetTokens($installation->installation_id);

            throw self::stateError($installation);
        }
        if ($status === 422) {
            self::log($response, $template);

            throw $repository !== null ? self::noAccess($repository) : new GitHubException('no_access',
                "The GitHub App has no access to the repositories of the GitHub account {$installation->account_login}. Give the app access on GitHub.");
        }
        $token = $response->json('token');
        $expiresAt = self::time($response->json('expires_at'));
        if ($status !== 201 || ! is_string($token) || preg_match(self::TOKEN, $token) !== 1 || $expiresAt === null || $expiresAt <= Carbon::now()->getTimestamp()
            || ! self::samePermissions($permissions, $response->json('permissions')) || ! self::sameRepositories($ids, $response->json('repositories'))) {
            // A token with more access than the panel asked for is not used.
            throw $this->failure($response, $template);
        }
        if ($reuse) {
            $this->keep($installation, $key, $token, $expiresAt);
        }

        return $token;
    }

    /**
     * A new token for one deploy: it can only read the contents of the repository of the
     * source. The panel makes it when it sends the job to the agent, and does not keep it.
     *
     * @throws GitHubException
     */
    public function deployToken(GitSource $source): string
    {
        $installation = $this->installationOf($source);

        return $this->installationToken($installation, [(int) $source->github_repository_id], ['contents' => 'read'], false, $source->github_repository);
    }

    /**
     * The repositories that the app can read on the account of an installation. The list (with
     * no token) stays in the cache for LIST_SECONDS. Gives the repositories that agree with the
     * search, and true when the account has more than MAX_REPOSITORIES repositories.
     *
     * @return array{0: list<array{id: int, fullName: string, private: bool, defaultBranch: string, htmlUrl: string}>, 1: bool}
     *
     * @throws GitHubException
     */
    public function repositories(GitHubInstallation $installation, string $search = ''): array
    {
        $key = 'github:repositories:'.$installation->id;
        $cached = Cache::get($key);
        if (! is_array($cached) || ! is_array($cached['repositories'] ?? null)) {
            $list = [];
            $fetched = 0;
            $total = 0;
            for ($page = 1; $page <= self::MAX_REPOSITORIES / 100; $page++) {
                $response = $this->withToken($installation, [], ['metadata' => 'read'], null, 'GET', '/installation/repositories', 'GET /installation/repositories', query: ['per_page' => 100, 'page' => $page]);
                $items = $response->json('repositories');
                $total = $response->json('total_count');
                if ($response->status() !== 200 || ! is_array($items) || ! is_int($total)) {
                    throw $this->failure($response, 'GET /installation/repositories');
                }
                $fetched += count($items);
                foreach ($items as $item) {
                    if (($repository = self::repositoryOf($item)) !== null) {
                        $list[] = $repository;
                    }
                }
                if (count($items) < 100 || $fetched >= $total) {
                    break;
                }
            }
            usort($list, fn (array $a, array $b) => strcasecmp($a['fullName'], $b['fullName']));
            $cached = ['repositories' => $list, 'truncated' => $total > $fetched];
            Cache::put($key, $cached, self::LIST_SECONDS);
        }
        $search = trim($search);
        $repositories = $search === '' ? $cached['repositories']
            : array_values(array_filter($cached['repositories'], fn (array $r) => stripos($r['fullName'], $search) !== false));

        return [$repositories, (bool) $cached['truncated']];
    }

    /**
     * One repository of the account of an installation: its ID, its full name as GitHub gives
     * it, its default branch and whether it is private.
     *
     * @return array{id: int, fullName: string, private: bool, defaultBranch: string, htmlUrl: string}
     *
     * @throws GitHubException "no_access" when the app cannot read the repository
     */
    public function repository(GitHubInstallation $installation, string $fullName): array
    {
        $template = 'GET /repos/{owner}/{repo}';
        $response = $this->withToken($installation, [], ['metadata' => 'read'], $fullName, 'GET', self::repoPath($fullName), $template);
        if ($response->status() === 404) {
            self::log($response, $template);

            throw self::noAccess($fullName);
        }
        $repository = $response->status() === 200 ? self::repositoryOf($response->json()) : null;
        if ($repository === null) {
            throw $this->failure($response, $template);
        }
        // The repository must belong to the account of the installation.
        if ($response->json('owner.id') !== $installation->account_id) {
            throw self::noAccess($fullName);
        }

        return $repository;
    }

    /**
     * The first 100 branches of a repository of an installation. Gives the branches, and true
     * when the repository has more.
     *
     * @return array{0: list<array{name: string, protected: bool}>, 1: bool}
     *
     * @throws GitHubException
     */
    public function branches(GitHubInstallation $installation, int $repositoryId, string $fullName): array
    {
        $template = 'GET /repos/{owner}/{repo}/branches';
        $response = $this->withToken($installation, [$repositoryId], ['contents' => 'read'], $fullName, 'GET', self::repoPath($fullName).'/branches', $template, query: ['per_page' => 100]);
        if ($response->status() === 404) {
            self::log($response, $template);

            throw self::noAccess($fullName);
        }
        $items = $response->json();
        if ($response->status() !== 200 || ! is_array($items) || ! array_is_list($items)) {
            throw $this->failure($response, $template);
        }
        $branches = [];
        foreach ($items as $item) {
            if (is_array($item) && Input::valid('gitBranch', $item['name'] ?? null)) {
                $branches[] = ['name' => $item['name'], 'protected' => ($item['protected'] ?? false) === true];
            }
        }

        return [$branches, str_contains((string) $response->header('Link'), 'rel="next"')];
    }

    /**
     * The commit of the head of the branch of a Git source (the default is its branch), or null
     * when the repository has no such branch.
     *
     * @throws GitHubException
     */
    public function branchHead(GitSource $source, ?string $branch = null): ?string
    {
        return $this->head($this->installationOf($source), (int) $source->github_repository_id, (string) $source->github_repository, $branch ?? $source->branch);
    }

    /**
     * The commit of the head of a branch of a repository of an installation, or null when the
     * repository has no such branch.
     *
     * @throws GitHubException
     */
    public function head(GitHubInstallation $installation, int $repositoryId, string $fullName, string $branch): ?string
    {
        if (! Input::valid('gitBranch', $branch)) {
            return null;
        }
        $template = 'GET /repos/{owner}/{repo}/branches/{branch}';
        $path = self::repoPath($fullName).'/branches/'.implode('/', array_map('rawurlencode', explode('/', $branch)));
        $response = $this->withToken($installation, [$repositoryId], ['contents' => 'read'], $fullName, 'GET', $path, $template);
        if ($response->status() === 404) {
            return null;
        }
        $commit = $response->json('commit.sha');
        if ($response->status() !== 200 || ! is_string($commit) || preg_match(Webhook::COMMIT, $commit) !== 1) {
            throw $this->failure($response, $template);
        }

        return $commit;
    }

    /**
     * Sets a commit status on a commit of the repository of a Git source. The token can only
     * write the statuses of that repository.
     *
     * @throws GitHubException
     */
    public function setCommitStatus(GitSource $source, string $sha, string $state, string $description, string $targetUrl, string $context): void
    {
        if (preg_match(Webhook::COMMIT, $sha) !== 1 || ! in_array($state, self::STATES, true)) {
            throw new \InvalidArgumentException('The commit or the state of the status is not correct.');
        }
        $installation = $this->installationOf($source);
        $template = 'POST /repos/{owner}/{repo}/statuses/{sha}';
        $response = $this->withToken($installation, [(int) $source->github_repository_id], ['statuses' => 'write'], $source->github_repository,
            'POST', self::repoPath((string) $source->github_repository).'/statuses/'.$sha, $template,
            json: ['state' => $state, 'target_url' => $targetUrl, 'description' => mb_substr($description, 0, 140), 'context' => $context]);
        if ($response->status() !== 201) {
            throw $this->failure($response, $template, notFound: self::noAccess((string) $source->github_repository));
        }
    }

    /**
     * A token that can only write the deployments of the repository of a Git source. The panel
     * keeps it encrypted in the cache, as the token of the commit statuses.
     *
     * @throws GitHubException
     */
    public function deploymentToken(GitSource $source): string
    {
        return $this->installationToken($this->installationOf($source), [(int) $source->github_repository_id], self::DEPLOYMENTS, true, $source->github_repository);
    }

    /**
     * Makes a GitHub deployment of a commit of the repository of a Git source, and gives its
     * ID. GitHub does not merge the default branch into the commit, and does not wait for the
     * commit statuses: the deploy of the panel already started.
     *
     * @throws GitHubException
     */
    public function createDeployment(GitSource $source, string $sha, string $environment, string $description, bool $production, bool $transient): int
    {
        if (preg_match(Webhook::COMMIT, $sha) !== 1 || preg_match(self::ENVIRONMENT, $environment) !== 1) {
            throw new \InvalidArgumentException('The commit or the environment of the deployment is not correct.');
        }
        $installation = $this->installationOf($source);
        $fullName = (string) $source->github_repository;
        $template = 'POST /repos/{owner}/{repo}/deployments';
        $response = $this->withToken($installation, [(int) $source->github_repository_id], self::DEPLOYMENTS, $fullName,
            'POST', self::repoPath($fullName).'/deployments', $template, json: [
                'ref' => $sha,
                'environment' => $environment,
                'description' => mb_substr($description, 0, 140),
                'auto_merge' => false,
                // Else GitHub refuses the deployment while the commit status of the panel is "pending".
                'required_contexts' => [],
                'production_environment' => $production,
                'transient_environment' => $transient,
            ]);
        if ($response->status() !== 201) {
            throw $this->failure($response, $template, notFound: self::noAccess($fullName));
        }

        return self::answerId($response, $template);
    }

    /**
     * Sets the state of a GitHub deployment of the repository of a Git source. A final state
     * makes the earlier deployments of the environment inactive.
     *
     * @throws GitHubException
     */
    public function setDeploymentStatus(GitSource $source, int $deploymentId, string $state, string $description, ?string $environmentUrl, ?string $logUrl): void
    {
        if ($deploymentId < 1 || ! in_array($state, self::DEPLOYMENT_STATES, true)) {
            throw new \InvalidArgumentException('The deployment or the state of the deployment status is not correct.');
        }
        $installation = $this->installationOf($source);
        $fullName = (string) $source->github_repository;
        $template = 'POST /repos/{owner}/{repo}/deployments/{id}/statuses';
        $response = $this->withToken($installation, [(int) $source->github_repository_id], self::DEPLOYMENTS, $fullName,
            'POST', self::repoPath($fullName).'/deployments/'.$deploymentId.'/statuses', $template, json: [
                'state' => $state,
                'description' => mb_substr($description, 0, 140),
                'auto_inactive' => true,
            ] + array_filter(['environment_url' => $environmentUrl, 'log_url' => $logUrl], fn (?string $url) => $url !== null));
        if ($response->status() !== 201) {
            throw $this->failure($response, $template, notFound: self::noAccess($fullName));
        }
    }

    /**
     * Writes the comment of the panel on a pull request: changes the comment with the ID, or
     * makes a new comment when there is no ID or when a user deleted the comment. Gives the ID
     * of the comment. The token can only write the pull requests of the repository.
     *
     * @throws GitHubException
     */
    public function writeComment(GitSource $source, int $number, ?int $commentId, string $body): int
    {
        $installation = $this->installationOf($source);
        $repositoryId = (int) $source->github_repository_id;
        $fullName = (string) $source->github_repository;
        $permissions = ['pull_requests' => 'write'];
        if ($commentId !== null && $commentId > 0) {
            $template = 'PATCH /repos/{owner}/{repo}/issues/comments/{id}';
            $response = $this->withToken($installation, [$repositoryId], $permissions, $fullName, 'PATCH', self::repoPath($fullName).'/issues/comments/'.$commentId, $template, json: ['body' => $body]);
            if ($response->status() === 200) {
                return self::answerId($response, $template);
            }
            if ($response->status() !== 404) {
                throw $this->failure($response, $template);
            }
        }
        if ($number < 1) {
            throw new \InvalidArgumentException('The number of the pull request is not correct.');
        }
        $template = 'POST /repos/{owner}/{repo}/issues/{number}/comments';
        $response = $this->withToken($installation, [$repositoryId], $permissions, $fullName, 'POST', self::repoPath($fullName).'/issues/'.$number.'/comments', $template, json: ['body' => $body]);
        if ($response->status() !== 201) {
            throw $this->failure($response, $template, notFound: self::noAccess($fullName));
        }

        return self::answerId($response, $template);
    }

    /** Forgets the kept tokens of an installation (GitHub number). */
    public function forgetTokens(int $installationId): void
    {
        $list = 'github:tokens:'.$installationId;
        foreach ((array) Cache::get($list, []) as $key) {
            if (is_string($key)) {
                Cache::forget($key);
            }
        }
        Cache::forget($list);
        foreach (array_keys($this->tokens) as $key) {
            if (str_starts_with($key, 'github:token:'.$installationId.':')) {
                unset($this->tokens[$key]);
            }
        }
    }

    /** Forgets the kept repository list of an installation. */
    public function forgetRepositories(GitHubInstallation $installation): void
    {
        Cache::forget('github:repositories:'.$installation->id);
    }

    /** The error of an installation that is not active. */
    public static function stateError(GitHubInstallation $installation): GitHubException
    {
        return $installation->state === GitHubInstallation::SUSPENDED
            ? new GitHubException('suspended', "The GitHub App is suspended on the GitHub account {$installation->account_login}. Unsuspend it on GitHub.")
            : new GitHubException('removed', "The GitHub App is not installed on the GitHub account {$installation->account_login} now. Connect the account again.");
    }

    public static function noAccess(string $fullName): GitHubException
    {
        return new GitHubException('no_access', "The GitHub App has no access to the repository {$fullName}. Give the app access to it on GitHub.");
    }

    /**
     * The installation of a Git source, after the checks: the source has an installation and
     * a repository, the installation belongs to the customer of the website, it is active, and
     * it is of the app of the panel.
     *
     * @throws GitHubException
     */
    protected function installationOf(GitSource $source): GitHubInstallation
    {
        $installation = $source->github_installation_id ? GitHubInstallation::with('app')->find($source->github_installation_id) : null;
        if (! $installation || ! $source->github_repository_id || ! self::validFullName($source->github_repository)) {
            throw new GitHubException('unexpected', self::TEXTS['unexpected']);
        }
        // A source never uses an installation of a different customer.
        $website = $source->website;
        if (! $website || $installation->customer_id !== $website->customer_id) {
            throw new GitHubException('wrong_customer', self::TEXTS['wrong_customer']);
        }
        if (! $installation->isActive()) {
            throw self::stateError($installation);
        }
        if (! $installation->app || GitHubAppRecord::current()?->id !== $installation->github_app_id) {
            throw new GitHubException('no_app', self::TEXTS['no_app']);
        }

        return $installation;
    }

    /**
     * A request with a kept token of the installation. A 401 answer makes a new token and tries
     * one more time.
     *
     * @param  list<int>  $repositoryIds
     * @param  array<string, string>  $permissions
     * @param  array<string, mixed>|null  $json
     * @param  array<string, mixed>  $query
     *
     * @throws GitHubException
     */
    private function withToken(GitHubInstallation $installation, array $repositoryIds, array $permissions, ?string $repository, string $method, string $path, string $template, ?array $json = null, array $query = []): Response
    {
        for ($attempt = 1; ; $attempt++) {
            $token = $this->installationToken($installation, $repositoryIds, $permissions, true, $repository);
            $response = $this->request(self::API, $method, $path, $template, bearer: $token, json: $json, query: $query);
            if ($response->status() !== 401 || $attempt > 1) {
                return $response;
            }
            $ids = array_values(array_unique(array_map('intval', $repositoryIds)));
            sort($ids);
            ksort($permissions);
            $this->forgetToken(self::tokenKey($installation->installation_id, $ids, $permissions));
        }
    }

    /**
     * Sends one request to GitHub. $template is the path with the names of the values, for the
     * log. The panel never calls an address from an answer of GitHub.
     *
     * @param  array<string, mixed>|null  $json
     * @param  array<string, mixed>  $query
     * @param  array<string, string>|null  $form
     * @param  array{0: string, 1: string}|null  $basic
     *
     * @throws GitHubException "unavailable" when GitHub does not answer
     */
    private function request(string $base, string $method, string $path, string $template, ?string $bearer = null, ?array $json = null, array $query = [], ?array $form = null, ?array $basic = null, ?string $accept = null): Response
    {
        if (! str_starts_with($path, '/') || str_contains($path, '//')) {
            throw new \LogicException('The path of a request to GitHub must be a path of the panel.');
        }
        // DemoGitHubApp replaces each request. This check also stops a request that it does not replace.
        if (DemoServiceProvider::enabled()) {
            throw new GitHubException('demo', self::TEXTS['demo']);
        }
        $request = self::http($base);
        if ($bearer !== null) {
            $request = $request->withToken($bearer);
        }
        if ($basic !== null) {
            $request = $request->withBasicAuth($basic[0], $basic[1]);
        }
        if ($accept !== null) {
            $request = $request->accept($accept);
        }
        try {
            if ($form !== null) {
                return $request->asForm()->post($path, $form);
            }
            $options = [];
            if ($query !== []) {
                $options['query'] = $query;
            }
            if ($json !== null) {
                $options['json'] = $json;
            }

            return $request->send($method, $path, $options);
        } catch (ConnectionException) {
            Log::warning('GitHub did not answer.', ['request' => $template]);

            throw new GitHubException('unavailable', self::TEXTS['unavailable'], true);
        }
    }

    /** Revokes a user token (DELETE /applications/{client_id}/token). A failure goes to the log, with no token. */
    private function revokeUserToken(GitHubAppRecord $app, string $token): void
    {
        $template = 'DELETE /applications/{client_id}/token';
        try {
            $response = $this->request(self::API, 'DELETE', '/applications/'.rawurlencode($app->client_id).'/token', $template,
                json: ['access_token' => $token], basic: [$app->client_id, (string) $app->client_secret]);
            if ($response->status() !== 204) {
                self::log($response, $template);
            }
        } catch (GitHubException) {
            // The token stops by itself after 8 hours.
        }
    }

    /**
     * The error of an answer that the panel does not accept (docs/github-app.md#messages). The
     * log line has the path template, the status and the request ID of GitHub, and no body
     * and no header.
     */
    private function failure(Response $response, string $template, ?GitHubException $notFound = null): GitHubException
    {
        self::log($response, $template);
        $status = $response->status();

        return match (true) {
            $status >= 500 => new GitHubException('unavailable', self::TEXTS['unavailable'], true),
            self::rateLimited($response) => new GitHubException('rate_limit', self::TEXTS['rate_limit'], true),
            $status === 404 && $notFound !== null => $notFound,
            default => new GitHubException('unexpected', self::TEXTS['unexpected']),
        };
    }

    private static function log(Response $response, string $template): void
    {
        $id = (string) $response->header('X-GitHub-Request-Id');
        Log::warning('GitHub refused a request.', [
            'request' => $template,
            'status' => $response->status(),
            'githubRequestId' => preg_match('/^[A-Za-z0-9:]{1,64}$/', $id) ? $id : null,
        ]);
    }

    private static function rateLimited(Response $response): bool
    {
        return in_array($response->status(), [403, 429], true)
            && ($response->header('x-ratelimit-remaining') === '0' || $response->header('retry-after') !== '');
    }

    /** "/repos/<owner>/<name>", with each part encoded. */
    private static function repoPath(string $fullName): string
    {
        if (! self::validFullName($fullName)) {
            throw new GitHubException('unexpected', self::TEXTS['unexpected']);
        }
        [$owner, $name] = explode('/', $fullName, 2);

        return '/repos/'.rawurlencode($owner).'/'.rawurlencode($name);
    }

    /**
     * A repository of an answer of GitHub, or null when a value is not correct. The address
     * comes from the full name, not from the answer.
     *
     * @return array{id: int, fullName: string, private: bool, defaultBranch: string, htmlUrl: string}|null
     */
    private static function repositoryOf(mixed $item): ?array
    {
        if (! is_array($item) || ! is_int($item['id'] ?? null) || $item['id'] < 1 || ! self::validFullName($item['full_name'] ?? null)) {
            return null;
        }
        $branch = $item['default_branch'] ?? null;

        return [
            'id' => $item['id'],
            'fullName' => $item['full_name'],
            'private' => ($item['private'] ?? true) !== false,
            'defaultBranch' => Input::valid('gitBranch', $branch) ? $branch : 'main',
            'htmlUrl' => self::WEB.'/'.$item['full_name'],
        ];
    }

    /** The ID of a comment or a deployment in an answer of GitHub. */
    private static function answerId(Response $response, string $template): int
    {
        $id = $response->json('id');
        if (! is_int($id) || $id < 1) {
            self::log($response, $template);

            throw new GitHubException('unexpected', self::TEXTS['unexpected']);
        }

        return $id;
    }

    /**
     * True when the token has the permissions that the panel asked for, and no more. Each token
     * can read the metadata, so GitHub can add "metadata: read".
     *
     * @param  array<string, string>  $asked
     */
    private static function samePermissions(array $asked, mixed $given): bool
    {
        if (! is_array($given)) {
            return false;
        }
        if (! isset($asked['metadata']) && ($given['metadata'] ?? null) === 'read') {
            unset($given['metadata']);
        }
        ksort($given);

        return $given === $asked;
    }

    /**
     * True when the token is for the repositories that the panel asked for, and no more.
     *
     * @param  list<int>  $asked
     */
    private static function sameRepositories(array $asked, mixed $given): bool
    {
        if ($asked === []) {
            return true;
        }
        if (! is_array($given)) {
            return false;
        }
        $ids = array_map(fn ($r) => is_array($r) && is_int($r['id'] ?? null) ? $r['id'] : 0, $given);
        sort($ids);

        return $ids === $asked;
    }

    /** A time of GitHub ("2026-11-29T11:00:00Z") as a Unix time, or null. */
    private static function time(mixed $value): ?int
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        try {
            return Carbon::parse($value)->getTimestamp();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The cache key of a kept token.
     *
     * @param  list<int>  $ids  sorted
     * @param  array<string, string>  $permissions  sorted by name
     */
    private static function tokenKey(int $installationId, array $ids, array $permissions): string
    {
        return 'github:token:'.$installationId.':'.hash('sha256', (string) json_encode([$ids, $permissions]));
    }

    /** A kept token that has TOKEN_MARGIN seconds or more, or null. */
    private function kept(string $key): ?string
    {
        $entry = $this->tokens[$key] ?? null;
        if ($entry === null) {
            $raw = Cache::get($key);
            if (is_string($raw)) {
                try {
                    $entry = json_decode(Crypt::decryptString($raw), true);
                } catch (DecryptException) {
                    $entry = null;
                }
            }
        }
        if (! is_array($entry) || ! is_string($entry['token'] ?? null) || ! is_int($entry['expiresAt'] ?? null)
            || $entry['expiresAt'] - Carbon::now()->getTimestamp() < self::TOKEN_MARGIN) {
            unset($this->tokens[$key]);

            return null;
        }
        $this->tokens[$key] = $entry;

        return $entry['token'];
    }

    /** Keeps a token in this object, and encrypted in the cache until TOKEN_MARGIN seconds before it stops. */
    private function keep(GitHubInstallation $installation, string $key, string $token, int $expiresAt): void
    {
        $this->tokens[$key] = ['token' => $token, 'expiresAt' => $expiresAt];
        $seconds = $expiresAt - Carbon::now()->getTimestamp() - self::TOKEN_MARGIN;
        if ($seconds <= 0) {
            return;
        }
        Cache::put($key, Crypt::encryptString((string) json_encode(['token' => $token, 'expiresAt' => $expiresAt])), $seconds);
        // The keys of the kept tokens of the installation, with no token, so that an event can forget them.
        $list = 'github:tokens:'.$installation->installation_id;
        $keys = array_values(array_filter((array) Cache::get($list, []), 'is_string'));
        if (! in_array($key, $keys, true)) {
            $keys[] = $key;
        }
        Cache::put($list, $keys, now()->addHours(2));
    }

    private function forgetToken(string $key): void
    {
        unset($this->tokens[$key]);
        Cache::forget($key);
    }
}
