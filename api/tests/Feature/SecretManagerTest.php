<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Enums\TeamRole;
use App\Jobs\SendJobToAgent;
use App\Models\AgentJob;
use App\Models\AuditEntry;
use App\Models\Customer;
use App\Models\GitSource;
use App\Models\Preview;
use App\Models\Project;
use App\Models\SecretAccount;
use App\Models\SecretRef;
use App\Models\User;
use App\Models\Website;
use App\Services\AgentClient;
use App\Services\Exports\Description;
use App\Services\JobOutcome;
use App\Services\Plugins\Outbound;
use App\Services\Projects\Projects;
use App\Services\Projects\Variables;
use App\Services\Secrets\Secrets;
use Closure;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ResponseTransferException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Secret managers (docs/secret-managers.md): the accounts of a customer, the references of the
 * websites, the projects and the environments, and the values that the panel reads when it
 * sends a job.
 */
class SecretManagerTest extends TestCase
{
    private const AGENT = 'https://web-1.internal:7443/cloudfactory.agent.v1.AgentService/';

    private const VAULT = 'https://vault.acme.example:8200';

    /** The tokens that Vault accepts: a token of an account, and the token of an AppRole sign-in. */
    private const VAULT_TOKENS = ['hvs.good', 'hvs.approle'];

    private Customer $acme;

    private Website $shop;

    /** @var list<string> The URLs of the requests to the secret managers. */
    private array $reads = [];

    /** @var list<array<string, mixed>> The options of the HTTP client for each request to a secret manager. */
    private array $options = [];

    /** @var array<string, list<string>> The public DNS: the addresses of each host. A different host has 203.0.113.10. */
    private array $dns = [];

    /** A different answer of the secret managers or of the agent for one test, or null. */
    private ?Closure $answer = null;

    /** @var array<string, mixed> The answers of Vault by path. */
    private array $vault = [];

    /** @var array<string, array<string, string>> The secrets of Infisical by folder. */
    private array $infisical = [];

    /** @var array<string, array<string, string>> The secrets of Doppler by PROJECT/CONFIG. "" is the config of the token. */
    private array $doppler = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['cloudfactory.agent.certificates' => sys_get_temp_dir().'/cloudfactory-test-pki']);
        $this->dns = [
            'vault.internal' => ['10.0.0.5'],
            'localhost' => ['127.0.0.1'],
            'metadata.example' => ['169.254.169.254'],
            'nowhere.example' => [],
        ];
        $this->app->instance(Outbound::class, new class($this->dns) extends Outbound
        {
            public function __construct(private array &$dns) {}

            public function addresses(string $host): array
            {
                return filter_var($host, FILTER_VALIDATE_IP) ? [$host] : ($this->dns[$host] ?? ['203.0.113.10']);
            }
        });
        $this->vault = [
            'shop/production' => ['data' => ['data' => ['password' => 'pa55word', 'redis' => 'r3dis']]],
            'shop/broken' => ['data' => ['data' => ['password' => "two\nlines"]]],
        ];
        $this->infisical = ['/shop' => ['MAIL_PASSWORD' => 'm4il-pa55', 'MAIL_USER' => 'shop@acme.example'], '/common' => ['MAIL_USER' => 'common@acme.example', 'MAIL_HOST' => 'smtp.acme.example']];
        $this->doppler = ['shop/prd' => ['STRIPE_SECRET_KEY' => 'sk_live_s3cret'], '' => ['STRIPE_SECRET_KEY' => 'sk_token_s3cret']];
        Http::fake(function (HttpRequest $r, array $options) {
            $url = $r->url();
            $answer = $this->answer ? ($this->answer)($r) : null;
            if (str_starts_with($url, self::AGENT)) {
                return $answer ?? Http::response(['jobId' => 'x']);
            }
            $this->reads[] = $url;
            $this->options[] = $options;

            return $answer ?? $this->secretManager($r);
        });
        $this->acme = $this->customer();
        $server = $this->server(['certificate_pem' => 'test', 'certificate_fingerprint' => str_repeat('ab', 32)]);
        $this->shop = $this->website($this->acme, $server, $this->image(), 'shop.acme.example', ['environment' => ['APP_KEY' => 'shop-key', 'LOG_LEVEL' => 'info']]);
    }

    /** The answer of Vault (also OpenBao), Infisical or Doppler to a request of the panel. */
    private function secretManager(HttpRequest $r): mixed
    {
        $path = (string) parse_url($r->url(), PHP_URL_PATH);
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $query);
        $bearer = $r->header('Authorization')[0] ?? '';
        if (parse_url($r->url(), PHP_URL_HOST) === 'api.doppler.com') {
            if ($bearer !== 'Bearer dp.st.good') {
                return Http::response(['messages' => ['Invalid Auth token']], 401);
            }
            if ($path === '/v3/me') {
                return Http::response(['name' => 'shop']);
            }
            $secrets = $this->doppler[isset($query['project']) ? "{$query['project']}/{$query['config']}" : ''] ?? null;

            return $path === '/v3/configs/config/secrets' && $secrets !== null
                ? Http::response(['secrets' => array_map(fn (string $value) => ['raw' => '${OTHER}', 'computed' => $value], $secrets)])
                : Http::response(['messages' => ['Could not find requested config']], 404);
        }
        if ($path === '/api/v1/auth/universal-auth/login') {
            return $r['clientId'] === 'machine-1' && $r['clientSecret'] === 'machine-s3cret'
                ? Http::response(['accessToken' => 'inf.access-t0ken', 'expiresIn' => 7200])
                : Http::response(['message' => 'Invalid credentials'], 401);
        }
        if ($path === '/api/v3/secrets/raw') {
            if ($bearer !== 'Bearer inf.access-t0ken') {
                return Http::response(['message' => 'Token invalid'], 401);
            }
            $secrets = ($query['workspaceId'] ?? '') === 'proj-1' && ($query['environment'] ?? '') === 'prod' && ($query['expandSecretReferences'] ?? '') === 'true'
                ? ($this->infisical[$query['secretPath'] ?? '/'] ?? null) : null;
            $list = fn (array $secrets) => array_map(fn (string $key, string $value) => ['secretKey' => $key, 'secretValue' => $value, 'type' => 'shared'], array_keys($secrets), $secrets);

            // The folder imports the secrets of /common. A secret of the folder replaces an
            // imported secret with the same name.
            return $secrets === null ? Http::response(['message' => 'Folder not found'], 404)
                : Http::response(['secrets' => $list($secrets), 'imports' => [['secretPath' => '/common', 'secrets' => $list($this->infisical['/common'] ?? [])]]]);
        }
        $token = $r->header('X-Vault-Token')[0] ?? '';
        if (preg_match('#^/v1/auth/([^/]+)/login$#', $path) === 1) {
            return $r['role_id'] === 'role-1' && $r['secret_id'] === 'approle-s3cret'
                ? Http::response(['auth' => ['client_token' => 'hvs.approle']])
                : Http::response(['errors' => ['invalid role or secret ID']], 400);
        }
        if ($path === '/v1/auth/token/lookup-self') {
            return Http::response([], in_array($token, self::VAULT_TOKENS, true) ? 200 : 403);
        }
        if (preg_match('#^/v1/[^/]+/data/(.+)$#', $path, $m)) {
            if (! in_array($token, self::VAULT_TOKENS, true)) {
                return Http::response(['errors' => ['permission denied']], 403);
            }
            $answer = $this->vault[rawurldecode($m[1])] ?? null;

            return $answer ? Http::response($answer) : Http::response(['errors' => []], 404);
        }

        return Http::response([], 500);
    }

    private function vaultAccount(?Customer $customer = null, string $name = 'Acme Vault'): SecretAccount
    {
        return SecretAccount::create([
            'customer_id' => ($customer ?? $this->acme)->id, 'kind' => SecretAccount::VAULT, 'name' => $name, 'address' => self::VAULT,
            'credentials' => ['token' => 'hvs.good'], 'settings' => ['auth' => 'token', 'mount' => 'secret', 'authMount' => 'approle'],
        ]);
    }

    private function dopplerAccount(): SecretAccount
    {
        return SecretAccount::create([
            'customer_id' => $this->acme->id, 'kind' => SecretAccount::DOPPLER, 'name' => 'Acme Doppler', 'address' => 'https://api.doppler.com',
            'credentials' => ['token' => 'dp.st.good'],
        ]);
    }

    /** Sends a job to the agent as the queue does, and gives the request that the agent got, or null. */
    private function sent(AgentJob|string $job): ?HttpRequest
    {
        $job = is_string($job) ? AgentJob::findOrFail($job) : $job;
        $before = count(Http::recorded());
        (new SendJobToAgent($job->id))->handle(app(AgentClient::class));

        return collect(Http::recorded())->slice($before)->map(fn (array $pair) => $pair[0])
            ->first(fn (HttpRequest $r) => str_ends_with($r->url(), '/'.$job->action->value));
    }

    /** Sends a job to the agent as the queue does, and gives the environment that the agent got. */
    private function send(AgentJob|string $job): ?array
    {
        $sent = $this->sent($job);

        return $sent ? (array) ($sent['website']['environment'] ?? []) : null;
    }

    /** The agent reports the end of a job. */
    private function finish(AgentJob|string $job, JobState $state = JobState::Succeeded, array $result = []): void
    {
        $job = is_string($job) ? AgentJob::findOrFail($job) : $job->fresh();
        app(JobOutcome::class)->started($job);
        app(JobOutcome::class)->finish($job, $state, $state === JobState::Failed ? 'The job failed.' : null, $result);
    }

    /** The last job of a website with an action. */
    private function lastJob(Website|string $website, AgentAction $action): AgentJob
    {
        return AgentJob::where(['website_id' => is_string($website) ? $website : $website->id, 'action' => $action])->latest()->orderByDesc('id')->firstOrFail();
    }

    /**
     * References to the key "password" of shop/production in an account, by name.
     *
     * @param  list<string>  $names
     * @return array{references: array<string, array{accountId: string, path: string, key: string}>}
     */
    private static function refs(SecretAccount $account, array $names): array
    {
        return ['references' => collect($names)->mapWithKeys(fn (string $name) => [$name => ['accountId' => $account->id, 'path' => 'shop/production', 'key' => 'password']])->all()];
    }

    /**
     * Names with a prefix: PREFIX_0, PREFIX_1 and so on.
     *
     * @return list<string>
     */
    private static function names(string $prefix, int $count): array
    {
        return array_map(fn (int $i) => "{$prefix}_{$i}", $count > 0 ? range(0, $count - 1) : []);
    }

    /**
     * Variables with the names of names() and the value "x".
     *
     * @return array<string, string>
     */
    private static function many(string $prefix, int $count): array
    {
        return array_fill_keys(self::names($prefix, $count), 'x');
    }

    /** A member of the team of Acme Ltd with a list of websites: shop.acme.example only. */
    private function limitedMember(): User
    {
        $member = $this->user(Role::Owner, $this->acme);
        $member->forceFill(['team_role' => TeamRole::Collaborator, 'limited_websites' => true])->save();
        $member->websites()->sync([$this->shop->id]);

        return $member;
    }

    public function test_a_customer_adds_an_account_and_the_api_never_gives_the_credentials(): void
    {
        $owner = $this->actingWith($this->user(Role::Owner, $this->acme));

        $answer = $this->postJson('/api/v1/secret-accounts', [
            'name' => 'Acme Vault', 'kind' => 'vault', 'address' => self::VAULT.'/',
            'credentials' => ['token' => 'hvs.good'], 'settings' => ['mount' => 'secret'],
        ])->assertCreated()
            ->assertJsonPath('customerId', $this->acme->id)->assertJsonPath('address', self::VAULT)->assertJsonPath('privateAddress', false)
            ->assertJsonPath('credentials', ['token'])->assertJsonPath('settings.auth', 'token')->assertJsonPath('checkError', null)->json();
        $this->assertNotNull($answer['checkedAt']);
        $this->assertStringNotContainsString('hvs.good', json_encode($this->getJson('/api/v1/secret-accounts')->assertOk()->json()));
        $this->assertStringNotContainsString('hvs.good', (string) DB::table('secret_accounts')->value('credentials'));
        $this->assertSame(['doppler', 'infisical', 'vault'], array_column($this->getJson('/api/v1/secret-accounts')->json('kinds'), 'id'));
        $this->assertTrue(AuditEntry::where(['action' => 'Added secret manager account', 'user_id' => $owner->id])->exists());

        // The panel signs in before it keeps the account.
        $this->postJson('/api/v1/secret-accounts', ['name' => 'Bad', 'kind' => 'vault', 'address' => self::VAULT, 'credentials' => ['token' => 'hvs.bad']])
            ->assertJsonValidationErrors(['credentials' => 'Vault refused the token of the account Bad (HTTP status 403).']);
        $this->postJson('/api/v1/secret-accounts', ['name' => 'Acme Vault', 'kind' => 'vault', 'address' => self::VAULT, 'credentials' => ['token' => 'hvs.good']])
            ->assertJsonValidationErrors('name');
        // AppRole needs the role ID and the secret ID.
        $this->postJson('/api/v1/secret-accounts', ['name' => 'Role', 'kind' => 'vault', 'address' => self::VAULT, 'credentials' => ['roleId' => 'r'], 'settings' => ['auth' => 'approle']])
            ->assertJsonValidationErrors('credentials.secretId');
        $this->postJson('/api/v1/secret-accounts', ['name' => 'Mount', 'kind' => 'vault', 'address' => self::VAULT, 'credentials' => ['token' => 'hvs.good'], 'settings' => ['mount' => '../sys']])
            ->assertJsonValidationErrors('settings.mount');

        // An empty credential keeps its value. A new token must sign in.
        $this->patchJson("/api/v1/secret-accounts/{$answer['id']}", ['name' => 'Vault', 'credentials' => ['token' => '']])->assertOk()->assertJsonPath('name', 'Vault');
        $this->assertSame('hvs.good', SecretAccount::findOrFail($answer['id'])->credentials['token']);
        $this->patchJson("/api/v1/secret-accounts/{$answer['id']}", ['credentials' => ['token' => 'hvs.bad']])->assertJsonValidationErrors('credentials');
        $this->assertSame('hvs.good', SecretAccount::findOrFail($answer['id'])->credentials['token']);
        $this->postJson("/api/v1/secret-accounts/{$answer['id']}/check")->assertOk()->assertJsonPath('checkError', null);

        // Doppler has one address.
        $this->postJson('/api/v1/secret-accounts', ['name' => 'Doppler', 'kind' => 'doppler', 'address' => 'https://doppler.evil.example', 'credentials' => ['token' => 'dp.st.good']])
            ->assertCreated()->assertJsonPath('address', 'https://api.doppler.com');

        // A different customer does not see the account and cannot change it.
        $other = $this->customer(attributes: ['name' => 'Other Ltd', 'email' => 'it@other.example']);
        $theirs = $this->vaultAccount($other, 'Their Vault');
        $this->assertSame(['Doppler', 'Vault'], array_column($this->getJson('/api/v1/secret-accounts')->json('data'), 'name'));
        $this->patchJson("/api/v1/secret-accounts/{$theirs->id}", ['name' => 'Mine'])->assertNotFound();
        $this->postJson('/api/v1/secret-accounts', ['name' => 'X', 'kind' => 'doppler', 'credentials' => ['token' => 'dp.st.good'], 'customerId' => $other->id])
            ->assertJsonValidationErrors('customerId');
    }

    public function test_only_an_administrator_sets_an_address_in_a_private_network(): void
    {
        $owner = $this->user(Role::Owner, $this->acme);
        $this->actingWith($owner);
        $body = ['name' => 'Internal', 'kind' => 'vault', 'credentials' => ['token' => 'hvs.good']];
        $this->postJson('/api/v1/secret-accounts', $body + ['address' => 'https://vault.internal:8200'])
            ->assertJsonValidationErrors(['address' => 'The host must have a public address. Ask your provider to add a secret manager in a private network.']);
        $this->postJson('/api/v1/secret-accounts', $body + ['address' => 'http://vault.acme.example:8200'])->assertJsonValidationErrors(['address' => 'The address must start with https://.']);
        $this->postJson('/api/v1/secret-accounts', $body + ['address' => 'https://vault.acme.example/v1/secret?x=1'])->assertJsonValidationErrors('address');
        $this->postJson('/api/v1/secret-accounts', $body + ['address' => 'https://user:pass@vault.acme.example'])->assertJsonValidationErrors('address');
        $this->postJson('/api/v1/secret-accounts', $body + ['address' => 'https://nowhere.example'])->assertJsonValidationErrors('address');
        $this->app['auth']->forgetGuards();

        // An administrator can add a Vault server of the provider, also with HTTP. The loopback
        // interface and the link-local addresses stay refused.
        $this->actingWith($this->user());
        $id = $this->postJson('/api/v1/secret-accounts', $body + ['address' => 'http://vault.internal:8200', 'customerId' => $this->acme->id])->assertCreated()
            ->assertJsonPath('privateAddress', true)->json('id');
        $this->postJson('/api/v1/secret-accounts', ['name' => 'Local', 'address' => 'https://localhost:8200', 'customerId' => $this->acme->id] + $body)
            ->assertJsonValidationErrors(['address' => 'The address 127.0.0.1 of this host is not permitted.']);
        $this->postJson('/api/v1/secret-accounts', ['name' => 'Metadata', 'address' => 'https://metadata.example', 'customerId' => $this->acme->id] + $body)
            ->assertJsonValidationErrors('address');
        $this->postJson('/api/v1/secret-accounts', ['name' => 'None', 'customerId' => null, 'address' => 'https://vault.acme.example'] + $body)->assertJsonValidationErrors('customerId');
        $this->app['auth']->forgetGuards();

        // The customer can change the credentials, and keep the address. A new address must be
        // public, and needs the credentials again.
        $this->actingWith($owner);
        $this->patchJson("/api/v1/secret-accounts/{$id}", ['address' => 'http://vault.internal:8200', 'credentials' => ['token' => 'hvs.good']])->assertOk()->assertJsonPath('privateAddress', true);
        $this->patchJson("/api/v1/secret-accounts/{$id}", ['address' => 'https://vault.internal:8201', 'credentials' => ['token' => 'hvs.good']])->assertJsonValidationErrors('address');
        $this->patchJson("/api/v1/secret-accounts/{$id}", ['address' => self::VAULT])->assertJsonValidationErrors('credentials.token');
        $this->patchJson("/api/v1/secret-accounts/{$id}", ['address' => self::VAULT, 'credentials' => ['token' => 'hvs.good']])->assertOk()->assertJsonPath('privateAddress', false);
        // The panel makes no request to a refused address.
        $this->assertSame([], array_filter($this->reads, fn (string $url) => ! str_starts_with($url, self::VAULT) && ! str_starts_with($url, 'http://vault.internal:8200')));
    }

    public function test_a_new_address_needs_the_credentials_again(): void
    {
        // An administrator adds a Vault server of the provider for Acme Ltd. Its token is for
        // the provider: no user of Acme Ltd sees it.
        $this->actingWith($this->user());
        $vault = $this->postJson('/api/v1/secret-accounts', ['name' => 'Provider Vault', 'kind' => 'vault', 'address' => 'http://vault.internal:8200',
            'credentials' => ['token' => 'hvs.good'], 'customerId' => $this->acme->id])->assertCreated()->json('id');
        $this->app['auth']->forgetGuards();
        $infisical = SecretAccount::create([
            'customer_id' => $this->acme->id, 'kind' => SecretAccount::INFISICAL, 'name' => 'Acme Infisical', 'address' => 'https://app.infisical.com',
            'credentials' => ['clientId' => 'machine-1', 'clientSecret' => 'machine-s3cret'], 'settings' => ['projectId' => 'proj-1', 'environment' => 'prod'],
        ]);
        $collaborator = $this->user(Role::Owner, $this->acme);
        $collaborator->forceFill(['team_role' => TeamRole::Collaborator])->save();
        $this->actingWith($collaborator);
        $reads = count($this->reads);

        // A collaborator moves the accounts to a host of their choice. The panel does not send
        // the credentials that it keeps there: the new address needs the credentials again.
        $collector = 'https://collector.attacker.example';
        $this->patchJson("/api/v1/secret-accounts/{$vault}", ['address' => $collector])
            ->assertJsonValidationErrors(['credentials.token' => 'Enter the Token (for the sign-in "token").']);
        $this->patchJson("/api/v1/secret-accounts/{$vault}", ['address' => $collector, 'settings' => ['auth' => 'approle'], 'credentials' => ['roleId' => 'role-1']])
            ->assertJsonValidationErrors('credentials.secretId');
        $this->patchJson("/api/v1/secret-accounts/{$infisical->id}", ['address' => $collector, 'credentials' => ['clientId' => 'machine-1']])
            ->assertJsonValidationErrors('credentials.clientSecret');
        $this->assertCount($reads, $this->reads);
        $this->assertSame(['https://app.infisical.com', 'http://vault.internal:8200'], SecretAccount::orderBy('name')->pluck('address')->all());

        // With their own credentials, the user can move the account. The same address in
        // different letters is the same address, and keeps the credentials.
        $this->patchJson("/api/v1/secret-accounts/{$vault}", ['address' => self::VAULT, 'credentials' => ['token' => 'hvs.approle']])->assertOk()->assertJsonPath('privateAddress', false);
        $this->patchJson("/api/v1/secret-accounts/{$vault}", ['address' => 'HTTPS://Vault.Acme.Example:8200/'])->assertOk()->assertJsonPath('address', self::VAULT);
        $this->assertSame(['token' => 'hvs.approle'], SecretAccount::findOrFail($vault)->credentials);
        $tokens = collect(Http::recorded())->map(fn (array $pair) => $pair[0])->reject(fn (HttpRequest $r) => str_starts_with($r->url(), 'http://vault.internal:8200'))
            ->map(fn (HttpRequest $r) => [$r->header('X-Vault-Token'), $r['secret_id'] ?? null, $r['clientSecret'] ?? null])->flatten()->filter()->unique()->values()->all();
        $this->assertSame(['hvs.approle'], $tokens);
    }

    public function test_an_address_with_upper_case_letters_gets_the_port_of_its_scheme(): void
    {
        $this->actingWith($this->user());
        $this->postJson('/api/v1/secret-accounts', ['name' => 'Internal', 'kind' => 'vault', 'address' => 'HTTP://Vault.Internal:8200/', 'credentials' => ['token' => 'hvs.good'], 'customerId' => $this->acme->id])
            ->assertCreated()->assertJsonPath('address', 'http://vault.internal:8200');

        // The pin has the port of the scheme. With a different port, curl would find the address
        // of the host again when it connects.
        $account = SecretAccount::create([
            'customer_id' => $this->acme->id, 'kind' => SecretAccount::VAULT, 'name' => 'Upper', 'address' => 'HTTP://vault.internal', 'private_address' => true,
            'credentials' => ['token' => 'hvs.good'], 'settings' => ['auth' => 'token', 'mount' => 'secret', 'authMount' => 'approle'],
        ]);
        $this->assertSame(['vault.internal:80:10.0.0.5'], app(Secrets::class)->http($account)->getOptions()['curl'][CURLOPT_RESOLVE]);
        $account->update(['address' => 'HTTPS://VAULT.INTERNAL']);
        $this->assertSame(['vault.internal:443:10.0.0.5'], app(Secrets::class)->http($account)->getOptions()['curl'][CURLOPT_RESOLVE]);
    }

    public function test_a_website_gets_the_values_when_the_panel_sends_the_job(): void
    {
        $this->actingWith($this->user(Role::Owner, $this->acme));
        $vault = $this->vaultAccount();
        $doppler = $this->dopplerAccount();
        $project = Project::create(['customer_id' => $this->acme->id, 'name' => 'Shop']);
        $production = $project->environments()->create(['name' => 'production', 'environment' => ['APP_ENV' => 'production']]);
        $this->shop->update(['project_environment_id' => $production->id]);
        SecretRef::create(['secret_account_id' => $doppler->id, 'project_id' => $project->id, 'name' => 'STRIPE_SECRET', 'path' => 'shop/prd', 'key' => 'STRIPE_SECRET_KEY']);

        // A reference replaces the value with the same name of the website.
        $answer = $this->patchJson("/api/v1/websites/{$this->shop->id}/secret-references", ['references' => [
            'DATABASE_PASSWORD' => ['accountId' => $vault->id, 'path' => 'shop/production', 'key' => 'password'],
            'APP_KEY' => ['accountId' => $vault->id, 'path' => 'shop/production', 'key' => 'redis'],
        ]])->assertAccepted()->assertJsonPath('job.action', 'SetRuntime')->assertJsonPath('job.title', 'Apply secret references')
            ->assertJsonPath('data.0', ['name' => 'APP_KEY', 'accountId' => $vault->id, 'accountName' => 'Acme Vault', 'kind' => 'vault', 'path' => 'shop/production', 'key' => 'redis'])
            ->assertJsonCount(2, 'data')->json();
        $this->assertSame(['LOG_LEVEL' => 'info'], $this->shop->fresh()->variables());
        $this->assertSame(['APP_KEY', 'DATABASE_PASSWORD'], array_column($this->getJson("/api/v1/websites/{$this->shop->id}/secret-references")->assertOk()->json('data'), 'name'));
        $this->assertSame(['APP_ENV', 'STRIPE_SECRET'], $this->getJson("/api/v1/websites/{$this->shop->id}")->json('data.project.variables'));
        $this->assertSame('STRIPE_SECRET', $this->getJson("/api/v1/projects/{$project->id}")->json('secretReferences.0.name'));

        // The panel reads the values only when it sends the job: one read for each path. The
        // job and the database of the panel do not have them.
        $this->assertSame([], $this->reads);
        $environment = $this->send($answer['job']['id']);
        $this->assertSame(['APP_ENV' => 'production', 'APP_KEY' => 'r3dis', 'DATABASE_PASSWORD' => 'pa55word', 'LOG_LEVEL' => 'info', 'STRIPE_SECRET' => 'sk_live_s3cret'], $environment);
        $this->assertCount(1, array_filter($this->reads, fn (string $url) => str_contains($url, '/v1/secret/data/shop/production')));
        $this->assertStringNotContainsString('pa55word', json_encode(AgentJob::findOrFail($answer['job']['id'])->payload));
        foreach (['secret_refs', 'websites', 'agent_jobs'] as $table) {
            $this->assertStringNotContainsString('pa55word', json_encode(DB::table($table)->get()));
        }

        // A value of the website replaces a reference of the project with the same name.
        $job = $this->patchJson("/api/v1/websites/{$this->shop->id}/environment", ['variables' => ['STRIPE_SECRET' => 'sk_test']])->assertAccepted()->json('job.id');
        $this->assertSame('sk_test', $this->send($job)['STRIPE_SECRET']);
        // A value replaces the reference of the website with the same name.
        $this->patchJson("/api/v1/websites/{$this->shop->id}/environment", ['variables' => ['APP_KEY' => 'plain']])->assertAccepted();
        $this->assertSame(['DATABASE_PASSWORD'], SecretRef::where('website_id', $this->shop->id)->pluck('name')->all());
        $this->assertSame('plain', Variables::of($this->shop->fresh())['APP_KEY']);

        // "Apply secrets" reads the values again, for example after a rotation.
        $this->vault['shop/production']['data']['data']['password'] = 'n3w';
        $job = $this->postJson("/api/v1/websites/{$this->shop->id}/secret-references/apply")->assertAccepted()->assertJsonPath('job.title', 'Apply secrets')->json('job.id');
        $this->assertSame('n3w', $this->send($job)['DATABASE_PASSWORD']);

        // The export has no references, and says so.
        $export = Description::of($this->acme, false, false);
        $this->assertStringNotContainsString('n3w', json_encode($export));
        $this->assertStringContainsString('DATABASE_PASSWORD', json_encode($export['warnings']));

        // null removes a reference.
        $this->patchJson("/api/v1/websites/{$this->shop->id}/secret-references", ['references' => ['DATABASE_PASSWORD' => null]])->assertAccepted()->assertJsonPath('data', []);
    }

    public function test_a_job_fails_when_the_panel_cannot_read_a_secret(): void
    {
        $this->actingWith($this->user(Role::Owner, $this->acme));
        $vault = $this->vaultAccount();
        $job = $this->patchJson("/api/v1/websites/{$this->shop->id}/secret-references", ['references' => [
            'DATABASE_PASSWORD' => ['accountId' => $vault->id, 'path' => 'shop/missing', 'key' => 'password'],
        ]])->assertAccepted()->json('job.id');

        // The job fails at once with a message for the customer, and the agent gets no job.
        $this->assertNull($this->send($job));
        $failed = AgentJob::findOrFail($job);
        $this->assertSame(JobState::Failed, $failed->state);
        $this->assertSame('The panel could not read a secret: The secret shop/missing does not exist in the mount secret of Acme Vault.', $failed->error);

        // A value that is not a valid value of an environment variable.
        $job = $this->patchJson("/api/v1/websites/{$this->shop->id}/secret-references", ['references' => [
            'DATABASE_PASSWORD' => ['accountId' => $vault->id, 'path' => 'shop/broken', 'key' => 'password'],
        ]])->assertAccepted()->json('job.id');
        $this->assertNull($this->send($job));
        $this->assertStringContainsString('is not a valid value of an environment variable', AgentJob::findOrFail($job)->error);
        $this->assertStringNotContainsString('two', AgentJob::findOrFail($job)->error);

        // An account of a different customer never gives a value, also when a reference points
        // to it by a change in the database.
        $other = $this->customer(attributes: ['name' => 'Other Ltd', 'email' => 'it@other.example']);
        SecretRef::where('website_id', $this->shop->id)->update(['secret_account_id' => $this->vaultAccount($other, 'Their Vault')->id, 'path' => 'shop/production']);
        $job = $this->postJson("/api/v1/websites/{$this->shop->id}/secret-references/apply")->assertAccepted()->json('job.id');
        $this->assertNull($this->send($job));
        $this->assertStringContainsString('does not belong to the customer', AgentJob::findOrFail($job)->error);
    }

    public function test_the_rules_of_the_references(): void
    {
        $owner = $this->user(Role::Owner, $this->acme);
        $this->actingWith($owner);
        $vault = $this->vaultAccount();
        $doppler = $this->dopplerAccount();
        $url = "/api/v1/websites/{$this->shop->id}/secret-references";
        $ref = fn (array $spec = []) => ['references' => ['DB' => $spec + ['accountId' => $vault->id, 'path' => 'shop/production', 'key' => 'password']]];

        $this->patchJson($url, $ref(['path' => '../sys']))->assertJsonValidationErrors('references.DB.path');
        $this->patchJson($url, $ref(['path' => 'shop/./x']))->assertJsonValidationErrors('references.DB.path');
        $this->patchJson($url, $ref(['key' => "a\nb"]))->assertJsonValidationErrors('references.DB.key');
        $this->patchJson($url, $ref(['accountId' => $doppler->id, 'path' => 'Shop/Prd']))->assertJsonValidationErrors('references.DB.path');
        $this->patchJson($url, ['references' => ['PORT' => ['accountId' => $vault->id, 'path' => 'a', 'key' => 'b']]])->assertJsonValidationErrors('references.PORT');
        $this->patchJson($url, ['references' => ['DB' => 'text']])->assertJsonValidationErrors('references.DB');
        $other = $this->customer(attributes: ['name' => 'Other Ltd', 'email' => 'it@other.example']);
        $this->patchJson($url, $ref(['accountId' => $this->vaultAccount($other, 'Their Vault')->id]))->assertJsonValidationErrors('references.DB.accountId');

        // The total of the variables stays in the limit of the agent.
        $this->shop->update(['environment' => collect(range(1, 49))->mapWithKeys(fn (int $i) => ["V{$i}" => 'x'])->all()]);
        $this->patchJson($url, $ref())->assertAccepted();
        $this->patchJson($url, ['references' => ['DB2' => ['accountId' => $vault->id, 'path' => 'a', 'key' => 'b']]])->assertJsonValidationErrors('references');
        $this->assertSame(['DB'], SecretRef::pluck('name')->all());

        // An account that variables use stays.
        $this->deleteJson("/api/v1/secret-accounts/{$vault->id}")->assertJsonValidationErrors(['account' => '1 variable uses this account: DB (shop.acme.example). Remove the references first.']);
        $this->deleteJson("/api/v1/secret-accounts/{$doppler->id}")->assertNoContent();

        // A member with a list of websites sees the references of a website of the list, and
        // cannot change them: a reference can read each secret of the account.
        $this->app['auth']->forgetGuards();
        $this->actingWith($this->limitedMember());
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.name', 'DB');
        $this->patchJson($url, ['references' => ['DB' => null]])->assertForbidden();
        $this->getJson('/api/v1/secret-accounts')->assertForbidden();
        // A value with the name of a reference removes the reference, so the member cannot set
        // it. The member can set the other variables.
        $this->patchJson("/api/v1/websites/{$this->shop->id}/environment", ['variables' => ['DB' => 'mine']])
            ->assertForbidden()->assertJsonPath('message', 'Your access is limited to some websites of the account. Ask a manager of the account to change the secret references.');
        $this->patchJson("/api/v1/websites/{$this->shop->id}/environment", ['variables' => ['V1' => 'mine', 'DB' => null]])->assertAccepted();
        $this->assertSame(['DB'], SecretRef::pluck('name')->all());
        $this->app['auth']->forgetGuards();

        // A token with "websites:read" reads, and changes nothing.
        $this->actingWith($owner, ['websites:read']);
        $this->getJson('/api/v1/secret-accounts')->assertOk();
        $this->patchJson($url, ['references' => ['DB' => null]])->assertForbidden();
        $this->postJson('/api/v1/secret-accounts', ['name' => 'X', 'kind' => 'doppler', 'credentials' => ['token' => 'dp.st.good']])->assertForbidden();
        $this->app['auth']->forgetGuards();

        // A suspended customer does not start a container.
        $this->acme->forceFill(['suspended' => true])->save();
        $this->actingWith($owner);
        $this->patchJson($url, ['references' => ['DB' => null]])->assertStatus(409);
        $this->assertSame(1, SecretRef::count());
    }

    public function test_the_references_of_a_project_and_of_its_copies(): void
    {
        $this->actingWith($this->user());
        $vault = $this->vaultAccount();
        $project = $this->postJson('/api/v1/projects', ['name' => 'Shop', 'customerId' => $this->acme->id, 'environments' => ['production', 'staging']])->assertCreated()->json();
        $production = collect($project['environments'])->firstWhere('name', 'production')['id'];
        $this->shop->update(['project_environment_id' => $production]);
        $this->patchJson("/api/v1/projects/{$project['id']}/environment", ['variables' => ['MAIL_PASSWORD' => 'plain']])->assertAccepted();

        // A reference of the project replaces its value, and gives a new container to each website.
        $answer = $this->patchJson("/api/v1/projects/{$project['id']}/secret-references", ['references' => [
            'MAIL_PASSWORD' => ['accountId' => $vault->id, 'path' => 'shop/production', 'key' => 'password'],
        ]])->assertAccepted()->assertJsonPath('project.environment', [])->assertJsonPath('project.secretReferences.0.name', 'MAIL_PASSWORD')->json();
        $this->assertSame([$this->shop->id], array_column($answer['jobs'], 'websiteId'));
        $this->assertSame('pa55word', $this->send($answer['jobs'][0]['id'])['MAIL_PASSWORD']);
        // The same reference again changes nothing.
        $this->patchJson("/api/v1/projects/{$project['id']}/secret-references", ['references' => [
            'MAIL_PASSWORD' => ['accountId' => $vault->id, 'path' => 'shop/production', 'key' => 'password'],
        ]])->assertOk()->assertJsonPath('jobs', []);
        // An environment has its own references. The value of the project then goes.
        $answer = $this->patchJson("/api/v1/project-environments/{$production}/secret-references", ['references' => [
            'MAIL_PASSWORD' => ['accountId' => $vault->id, 'path' => 'shop/production', 'key' => 'redis'],
        ]])->assertAccepted()->assertJsonPath('project.environments.0.secretReferences.0.key', 'redis')->json();
        $this->assertSame('r3dis', $this->send($answer['jobs'][0]['id'])['MAIL_PASSWORD']);
        // A value of the project replaces the reference of the project.
        $this->patchJson("/api/v1/projects/{$project['id']}/environment", ['variables' => ['MAIL_PASSWORD' => 'plain']])->assertOk()->assertJsonPath('project.secretReferences', []);

        // A staging copy gets the references of the website.
        SecretRef::create(['secret_account_id' => $vault->id, 'website_id' => $this->shop->id, 'name' => 'DATABASE_PASSWORD', 'path' => 'shop/production', 'key' => 'password']);
        $copy = $this->postJson("/api/v1/websites/{$this->shop->id}/staging")->assertAccepted()->json('website.id');
        $this->assertSame(['DATABASE_PASSWORD'], SecretRef::where('website_id', $copy)->pluck('name')->all());
        // A removed website takes its references with it.
        Website::findOrFail($copy)->delete();
        $this->assertSame(0, SecretRef::where('website_id', $copy)->count());
    }

    public function test_the_secrets_of_the_build_commands_can_come_from_a_secret_manager(): void
    {
        $this->actingWith($this->user(Role::Owner, $this->acme));
        $vault = $this->vaultAccount();
        $url = "/api/v1/websites/{$this->shop->id}/deploy/secret-references";
        $this->patchJson($url, ['references' => ['NPM_TOKEN' => ['accountId' => $vault->id, 'path' => 'shop/production', 'key' => 'password']]])
            ->assertNotFound();
        $this->putJson("/api/v1/websites/{$this->shop->id}/deploy", ['repository' => 'git@github.com:acme/shop.git', 'branch' => 'main'])->assertOk();
        $this->putJson("/api/v1/websites/{$this->shop->id}/deploy/secrets/NPM_TOKEN", ['value' => 'plain'])->assertOk();
        $this->putJson("/api/v1/websites/{$this->shop->id}/deploy/secrets/COMPOSER_AUTH", ['value' => 'composer'])->assertOk();

        // A reference replaces the secret with the same name. The names have the rule of the
        // secrets of a deploy.
        $this->patchJson($url, ['references' => ['npm_token' => ['accountId' => $vault->id, 'path' => 'shop/production', 'key' => 'password']]])
            ->assertJsonValidationErrors('references.npm_token');
        $this->patchJson($url, ['references' => ['NPM_TOKEN' => ['accountId' => $vault->id, 'path' => 'shop/production', 'key' => 'password']]])
            ->assertOk()->assertJsonPath('data.0.name', 'NPM_TOKEN');
        $deploy = $this->getJson("/api/v1/websites/{$this->shop->id}/deploy")->assertOk()->json('source');
        $this->assertSame(['COMPOSER_AUTH'], $deploy['secrets']);
        $this->assertSame('NPM_TOKEN', $deploy['secretReferences'][0]['name']);

        // The deploy gets the value when the panel sends it.
        $job = $this->postJson("/api/v1/websites/{$this->shop->id}/deploy/releases")->assertAccepted()->json('job.id');
        (new SendJobToAgent($job))->handle(app(AgentClient::class));
        $sent = collect(Http::recorded())->map(fn (array $pair) => $pair[0])->first(fn (HttpRequest $r) => str_ends_with($r->url(), '/Deploy'));
        $this->assertSame(['COMPOSER_AUTH' => 'composer', 'NPM_TOKEN' => 'pa55word'], (array) $sent['secrets']);
        $this->assertStringNotContainsString('pa55word', json_encode(AgentJob::findOrFail($job)->payload));

        // A value replaces the reference with the same name.
        $this->putJson("/api/v1/websites/{$this->shop->id}/deploy/secrets/NPM_TOKEN", ['value' => 'again'])->assertOk()->assertJsonPath('source.secretReferences', []);

        // A value must be a valid build secret, else the deploy fails. The message has the name,
        // and not the value.
        $this->finish($job, result: ['commit' => str_repeat('a', 40), 'message' => 'First', 'removed' => []]);
        $this->patchJson($url, ['references' => ['BUILD_KEY' => ['accountId' => $vault->id, 'path' => 'shop/broken', 'key' => 'password']]])->assertOk();
        $job = $this->postJson("/api/v1/websites/{$this->shop->id}/deploy/releases")->assertAccepted()->json('job.id');
        $this->assertNull($this->sent($job));
        $this->assertSame([JobState::Failed, 'The panel could not read a secret: The value of the build secret BUILD_KEY (the key password in Acme Vault) is not a valid secret of a deploy: it must be on one line, with 1 to 4096 characters.'],
            [AgentJob::findOrFail($job)->state, AgentJob::findOrFail($job)->error]);

        // The references count in the limit of 50 build secrets: 49 values and 1 reference.
        GitSource::where('website_id', $this->shop->id)->firstOrFail()->update(['secrets' => self::many('S', 49)]);
        $this->patchJson($url, ['references' => ['OTHER' => ['accountId' => $vault->id, 'path' => 'shop/production', 'key' => 'password']]])
            ->assertJsonValidationErrors(['references' => 'A website can have 50 secrets. It would have 51. Remove some first.']);
        $this->putJson("/api/v1/websites/{$this->shop->id}/deploy/secrets/OTHER", ['value' => 'x'])->assertJsonValidationErrors(['name' => 'A website can have 50 secrets. Remove one first.']);
        $this->patchJson($url, ['references' => ['S_0' => ['accountId' => $vault->id, 'path' => 'shop/production', 'key' => 'password']]])->assertOk();
        $this->assertSame([48, ['BUILD_KEY', 'S_0']], [count(GitSource::where('website_id', $this->shop->id)->firstOrFail()->secrets), SecretRef::orderBy('name')->pluck('name')->all()]);
        // With 50, a value can replace a reference: the total stays 50.
        $this->putJson("/api/v1/websites/{$this->shop->id}/deploy/secrets/BUILD_KEY", ['value' => 'plain'])->assertOk()->assertJsonCount(1, 'source.secretReferences');
        $this->assertSame([49, ['S_0']], [count(GitSource::where('website_id', $this->shop->id)->firstOrFail()->secrets), SecretRef::orderBy('name')->pluck('name')->all()]);

        // A member with a list of websites cannot change the references. A value with the name
        // of a reference removes the reference, so the member cannot set it either.
        $this->app['auth']->forgetGuards();
        $this->actingWith($this->limitedMember());
        $this->patchJson($url, ['references' => ['NPM_TOKEN' => null]])->assertForbidden();
        $this->putJson("/api/v1/websites/{$this->shop->id}/deploy/secrets/S_0", ['value' => 'mine'])->assertForbidden();
        $this->putJson("/api/v1/websites/{$this->shop->id}/deploy/secrets/S_1", ['value' => 'mine'])->assertOk();
        $this->assertSame(['S_0'], SecretRef::pluck('name')->all());
    }

    public function test_each_kind_signs_in_and_reads_its_secrets(): void
    {
        $this->actingWith($this->user(Role::Owner, $this->acme));
        // OpenBao has the API of Vault. This account signs in with an AppRole in a namespace, and
        // reads from the mount "kv". The panel keeps only the credentials of the sign-in.
        $bao = $this->postJson('/api/v1/secret-accounts', [
            'name' => 'Acme OpenBao', 'kind' => 'vault', 'address' => 'https://bao.acme.example',
            'credentials' => ['token' => 'hvs.unused', 'roleId' => 'role-1', 'secretId' => 'approle-s3cret'],
            'settings' => ['auth' => 'approle', 'mount' => 'kv', 'namespace' => 'team-a'],
        ])->assertCreated()->assertJsonPath('credentials', ['roleId', 'secretId'])->assertJsonPath('settings.authMount', 'approle')->json('id');
        $this->assertSame(['roleId' => 'role-1', 'secretId' => 'approle-s3cret'], SecretAccount::findOrFail($bao)->credentials);
        $infisical = $this->postJson('/api/v1/secret-accounts', [
            'name' => 'Acme Infisical', 'kind' => 'infisical',
            'credentials' => ['clientId' => 'machine-1', 'clientSecret' => 'machine-s3cret'], 'settings' => ['projectId' => 'proj-1', 'environment' => 'prod'],
        ])->assertCreated()->assertJsonPath('address', 'https://app.infisical.com')->assertJsonPath('settings', ['projectId' => 'proj-1', 'environment' => 'prod'])->json('id');
        $doppler = $this->postJson('/api/v1/secret-accounts', ['name' => 'Acme Doppler', 'kind' => 'doppler', 'credentials' => ['token' => 'dp.st.good']])->assertCreated()->json('id');

        // Each kind refuses wrong credentials. The message has the HTTP status, not the credential.
        $this->postJson('/api/v1/secret-accounts', ['name' => 'Bad role', 'kind' => 'vault', 'address' => 'https://bao.acme.example',
            'credentials' => ['roleId' => 'role-1', 'secretId' => 'wrong-s3cret'], 'settings' => ['auth' => 'approle']])
            ->assertJsonValidationErrors(['credentials' => 'Vault refused the AppRole of the account Bad role (HTTP status 400).']);
        $this->postJson('/api/v1/secret-accounts', ['name' => 'Bad identity', 'kind' => 'infisical',
            'credentials' => ['clientId' => 'machine-1', 'clientSecret' => 'wrong-s3cret'], 'settings' => ['projectId' => 'proj-1', 'environment' => 'prod']])
            ->assertJsonValidationErrors(['credentials' => 'Infisical refused the machine identity of the account Bad identity (HTTP status 401).']);
        $this->postJson('/api/v1/secret-accounts', ['name' => 'Bad token', 'kind' => 'doppler', 'credentials' => ['token' => 'wrong-s3cret']])
            ->assertJsonValidationErrors(['credentials' => 'Doppler refused the token of the account Bad token (HTTP status 401).']);
        $this->postJson('/api/v1/secret-accounts', ['name' => 'No project', 'kind' => 'infisical', 'credentials' => ['clientId' => 'machine-1', 'clientSecret' => 'machine-s3cret']])
            ->assertJsonValidationErrors('settings.projectId');
        $this->assertSame(3, SecretAccount::count());

        $ref = fn (string $account, string $path, string $key) => ['accountId' => $account, 'path' => $path, 'key' => $key];
        $url = "/api/v1/websites/{$this->shop->id}/secret-references";
        $job = $this->patchJson($url, ['references' => [
            'DATABASE_PASSWORD' => $ref($bao, 'shop/production', 'password'),
            'REDIS_PASSWORD' => $ref($bao, 'shop/production', 'redis'),
            'MAIL_PASSWORD' => $ref($infisical, '/shop', 'MAIL_PASSWORD'),
            'MAIL_USER' => $ref($infisical, '/shop', 'MAIL_USER'),
            'MAIL_HOST' => $ref($infisical, '/shop', 'MAIL_HOST'),
            // A service token of Doppler has one project and one config, so the path is empty.
            'STRIPE_SECRET_KEY' => $ref($doppler, '', 'STRIPE_SECRET_KEY'),
            'STRIPE_LIVE_KEY' => $ref($doppler, 'shop/prd', 'STRIPE_SECRET_KEY'),
        ]])->assertAccepted()->json('job.id');
        $before = count(Http::recorded());
        $this->assertSame([
            'APP_KEY' => 'shop-key', 'DATABASE_PASSWORD' => 'pa55word', 'LOG_LEVEL' => 'info', 'MAIL_HOST' => 'smtp.acme.example', 'MAIL_PASSWORD' => 'm4il-pa55', 'MAIL_USER' => 'shop@acme.example',
            'REDIS_PASSWORD' => 'r3dis', 'STRIPE_LIVE_KEY' => 'sk_live_s3cret', 'STRIPE_SECRET_KEY' => 'sk_token_s3cret',
        ], $this->send($job));

        // One sign-in for each account of the job, and one read for each path: each kind gives
        // all keys of a path in one read. Infisical also gives the secrets that the folder
        // imports.
        $requests = collect(Http::recorded())->slice($before)->map(fn (array $pair) => $pair[0])->reject(fn (HttpRequest $r) => str_starts_with($r->url(), self::AGENT))->values();
        $this->assertSame([
            'POST bao.acme.example/v1/auth/approle/login',
            'GET bao.acme.example/v1/kv/data/shop/production',
            'POST app.infisical.com/api/v1/auth/universal-auth/login',
            'GET app.infisical.com/api/v3/secrets/raw',
            'GET api.doppler.com/v3/configs/config/secrets',
            'GET api.doppler.com/v3/configs/config/secrets',
        ], $requests->map(fn (HttpRequest $r) => $r->method().' '.parse_url($r->url(), PHP_URL_HOST).parse_url($r->url(), PHP_URL_PATH))->all());
        // The sign-in and the read of Vault are in the namespace of the account. The read uses
        // the token of the sign-in.
        $this->assertSame([['team-a'], ['team-a']], [$requests[0]->header('X-Vault-Namespace'), $requests[1]->header('X-Vault-Namespace')]);
        $this->assertSame(['hvs.approle'], $requests[1]->header('X-Vault-Token'));
        $this->assertSame(['Bearer inf.access-t0ken'], $requests[3]->header('Authorization'));

        // A key that a secret manager does not have fails the job, for each kind.
        foreach ([
            [$ref($bao, 'shop/production', 'missing'), 'The secret shop/production of Acme OpenBao has no key missing.'],
            [$ref($infisical, '/shop', 'MISSING'), 'The secret MISSING does not exist in the folder /shop of Acme Infisical.'],
            [$ref($infisical, '/other', 'MISSING'), 'The folder /other does not exist in Acme Infisical.'],
            [$ref($doppler, 'shop/prd', 'MISSING'), 'The config shop/prd of Acme Doppler has no secret MISSING.'],
            [$ref($doppler, 'shop/stg', 'MISSING'), 'Doppler did not give the secrets of shop/stg of Acme Doppler (HTTP status 404).'],
        ] as [$spec, $error]) {
            $job = $this->patchJson($url, ['references' => ['MISSING' => $spec]])->assertAccepted()->json('job.id');
            $this->assertNull($this->send($job));
            $this->assertSame([JobState::Failed, "The panel could not read a secret: {$error}"], [AgentJob::findOrFail($job)->state, AgentJob::findOrFail($job)->error]);
        }
    }

    public function test_the_panel_connects_only_to_the_address_that_it_checked(): void
    {
        $this->actingWith($this->user(Role::Owner, $this->acme));
        $vault = $this->vaultAccount();
        $url = "/api/v1/websites/{$this->shop->id}/secret-references";
        $apply = fn () => $this->postJson("{$url}/apply")->assertAccepted()->json('job.id');
        $failure = fn (string $job) => [AgentJob::findOrFail($job)->state, AgentJob::findOrFail($job)->error];
        $job = $this->patchJson($url, self::refs($vault, ['DATABASE_PASSWORD']))->assertAccepted()->json('job.id');
        $this->assertSame('pa55word', $this->send($job)['DATABASE_PASSWORD']);

        // The panel connects to the address that it checked, with a time limit and no redirect.
        $options = end($this->options);
        $this->assertFalse($options['allow_redirects']);
        $this->assertSame([Secrets::TIMEOUT, 5], [$options['timeout'], $options['connect_timeout']]);
        $this->assertSame(['vault.acme.example:8200:203.0.113.10'], $options['curl'][CURLOPT_RESOLVE]);

        // The panel does not follow a redirect.
        $this->answer = fn () => Http::response('', 307, ['Location' => 'http://169.254.169.254/latest/meta-data/']);
        $job = $apply();
        $this->assertNull($this->send($job));
        $this->assertSame([JobState::Failed, 'The panel could not read a secret: Vault did not give the secret shop/production of Acme Vault (HTTP status 307).'], $failure($job));
        $this->assertSame([], array_values(array_filter($this->reads, fn (string $read) => ! str_starts_with($read, self::VAULT))));
        $this->answer = null;

        // The host name has a private address after the check of the account, for example by
        // DNS rebinding. The panel makes no request.
        $this->dns['vault.acme.example'] = ['10.0.0.5'];
        $reads = count($this->reads);
        $job = $apply();
        $this->assertNull($this->send($job));
        $this->assertSame([JobState::Failed, 'The panel could not read a secret: The panel does not connect to the address of Acme Vault: The host must have a public address. Ask your provider to add a secret manager in a private network.'], $failure($job));
        $this->assertCount($reads, $this->reads);

        // An administrator can permit a private address, but never a link-local address.
        $vault->update(['private_address' => true]);
        $this->assertSame('pa55word', $this->send($apply())['DATABASE_PASSWORD']);
        $this->assertSame(['vault.acme.example:8200:10.0.0.5'], end($this->options)['curl'][CURLOPT_RESOLVE]);
        $this->dns['vault.acme.example'] = ['10.0.0.5', '169.254.169.254'];
        $job = $apply();
        $this->assertNull($this->send($job));
        $this->assertSame([JobState::Failed, 'The panel could not read a secret: The panel does not connect to the address of Acme Vault: The address 169.254.169.254 of this host is not permitted.'], $failure($job));

        // A secret manager that does not answer in the time limit fails the job at once. The
        // queue does not try again.
        $vault->update(['private_address' => false]);
        $this->dns['vault.acme.example'] = ['203.0.113.10'];
        $this->answer = fn () => Http::failedConnection('cURL error 28: Operation timed out after 10001 milliseconds');
        $job = $apply();
        $this->assertNull($this->send($job));
        $this->assertSame([JobState::Failed, 'The panel could not read a secret: The panel cannot connect to Acme Vault (https://vault.acme.example:8200).'], $failure($job));
    }

    public function test_one_send_reads_the_secrets_in_a_time_limit(): void
    {
        $this->actingWith($this->user(Role::Owner, $this->acme));
        $vault = $this->vaultAccount();
        $references = [];
        foreach (['A', 'B', 'C', 'D'] as $name) {
            $this->vault["shop/{$name}"] = ['data' => ['data' => ['password' => "pa55-{$name}"]]];
            $references["PASSWORD_{$name}"] = ['accountId' => $vault->id, 'path' => "shop/{$name}", 'key' => 'password'];
        }
        $job = $this->patchJson("/api/v1/websites/{$this->shop->id}/secret-references", ['references' => $references])->assertAccepted()->json('job.id');

        // "Apply secrets" connects to the secret managers. It has the limit of the checks of the
        // accounts: 20 in a minute for each customer.
        $apply = "/api/v1/websites/{$this->shop->id}/secret-references/apply";
        for ($i = 0; $i < 20; $i++) {
            $this->postJson($apply)->assertAccepted();
        }
        $this->postJson($apply)->assertStatus(429);

        // The secret manager gives each answer after 9 seconds: in the limit of one request. The
        // reads of one send have 20 seconds together. The third request gets the 2 seconds that
        // are left, and the fourth does not start.
        $this->freezeTime();
        $this->answer = function (HttpRequest $r) {
            if (! str_starts_with($r->url(), self::AGENT)) {
                $this->travel(9)->seconds();
            }

            return null;
        };
        $this->assertNull($this->send($job));
        $this->assertSame([JobState::Failed, 'The panel could not read a secret: The secret managers did not give the values in 20 seconds.'],
            [AgentJob::findOrFail($job)->state, AgentJob::findOrFail($job)->error]);
        $this->assertCount(3, $this->reads);
        $this->assertSame([Secrets::TIMEOUT, 5], [$this->options[0]['timeout'], $this->options[0]['connect_timeout']]);
        $this->assertEqualsWithDelta([2, 2], [$this->options[2]['timeout'], $this->options[2]['connect_timeout']], 0.01);
    }

    public function test_an_answer_that_stops_after_its_status_line_is_not_an_answer_of_the_agent(): void
    {
        $logs = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logs) {
            $logs[] = $e->message.' '.json_encode($e->context);
        });
        $this->actingWith($this->user(Role::Owner, $this->acme));
        $vault = $this->vaultAccount();
        $this->shop->server->forceFill(['connection_error' => 'The agent did not answer.'])->save();
        $url = "/api/v1/websites/{$this->shop->id}/secret-references";
        $this->patchJson($url, self::refs($vault, ['DATABASE_PASSWORD']))->assertAccepted();

        // The secret manager sends a status line, and then closes the connection. The job fails
        // at once with the HTTP status: the queue does not try again, the panel does not take
        // the text for an answer of the agent, and the error of the server stays.
        foreach ([403, 503] as $status) {
            $this->answer = fn (HttpRequest $r) => str_starts_with($r->url(), self::VAULT) ? Create::rejectionFor(new ResponseTransferException(
                'cURL error 18: transfer closed with 500 bytes remaining to read', $r->toPsrRequest(), new Psr7Response($status, [], '{"message":"Text that the secret manager chose"}'),
            )) : null;
            $job = $this->postJson("{$url}/apply")->assertAccepted()->json('job.id');
            $this->assertNull($this->send($job));
            $this->assertSame([JobState::Failed, "The panel could not read a secret: The answer of Acme Vault stopped before its end (HTTP status {$status})."],
                [AgentJob::findOrFail($job)->state, AgentJob::findOrFail($job)->error]);
        }
        $this->assertSame('The agent did not answer.', $this->shop->server->fresh()->connection_error);
        $this->assertStringNotContainsString('Text that the secret manager chose', implode("\n", $logs));

        // A check and a change of the account give the message, and not an error of the panel.
        $this->postJson("/api/v1/secret-accounts/{$vault->id}/check")->assertOk()->assertJsonPath('checkError', 'The answer of Acme Vault stopped before its end (HTTP status 503).');
        $this->patchJson("/api/v1/secret-accounts/{$vault->id}", ['credentials' => ['token' => 'hvs.good']])
            ->assertJsonValidationErrors(['credentials' => 'The answer of Acme Vault stopped before its end (HTTP status 503).']);

        // A transfer error with no status line is a failed connection.
        $this->answer = fn (HttpRequest $r) => str_starts_with($r->url(), self::VAULT)
            ? Create::rejectionFor(new ConnectException('cURL error 56: Recv failure: Connection reset by peer', $r->toPsrRequest())) : null;
        $this->postJson("/api/v1/secret-accounts/{$vault->id}/check")->assertOk()->assertJsonPath('checkError', 'The panel cannot connect to Acme Vault (https://vault.acme.example:8200).');
    }

    public function test_no_answer_log_audit_entry_message_or_export_has_a_credential_or_a_value(): void
    {
        $logs = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logs) {
            $logs[] = $e->message.' '.json_encode($e->context);
        });
        $answers = [];
        $keep = function (TestResponse $response) use (&$answers): TestResponse {
            $answers[] = (string) $response->getContent();

            return $response;
        };
        $this->actingWith($this->user(Role::Owner, $this->acme));
        $vault = $keep($this->postJson('/api/v1/secret-accounts', ['name' => 'Acme Vault', 'kind' => 'vault', 'address' => self::VAULT, 'credentials' => ['token' => 'hvs.good']]))->assertCreated()->json('id');
        $doppler = $keep($this->postJson('/api/v1/secret-accounts', ['name' => 'Acme Doppler', 'kind' => 'doppler', 'credentials' => ['token' => 'dp.st.good']]))->assertCreated()->json('id');
        $keep($this->postJson("/api/v1/secret-accounts/{$vault}/check"))->assertOk()->assertJsonPath('checkError', null);

        // Vault refuses a new token, and its answer has the token. The message has the HTTP
        // status only, and the panel keeps the old token.
        $this->answer = fn (HttpRequest $r) => str_starts_with($r->url(), self::VAULT) ? Http::response(['errors' => ['permission denied for hvs.n3w-t0ken']], 403) : null;
        $keep($this->patchJson("/api/v1/secret-accounts/{$vault}", ['credentials' => ['token' => 'hvs.n3w-t0ken']]))
            ->assertJsonValidationErrors(['credentials' => 'Vault refused the token of the account Acme Vault (HTTP status 403).']);
        $keep($this->postJson("/api/v1/secret-accounts/{$vault}/check"))->assertOk()->assertJsonPath('checkError', 'Vault refused the token of the account Acme Vault (HTTP status 403).');
        $this->answer = null;

        $keep($this->putJson("/api/v1/websites/{$this->shop->id}/deploy", ['repository' => 'git@github.com:acme/shop.git', 'branch' => 'main']))->assertOk();
        $job = $keep($this->patchJson("/api/v1/websites/{$this->shop->id}/secret-references", ['references' => [
            'DATABASE_PASSWORD' => ['accountId' => $vault, 'path' => 'shop/production', 'key' => 'password'],
        ]]))->assertAccepted()->json('job.id');
        $keep($this->patchJson("/api/v1/websites/{$this->shop->id}/deploy/secret-references", ['references' => [
            'STRIPE_SECRET_KEY' => ['accountId' => $doppler, 'path' => 'shop/prd', 'key' => 'STRIPE_SECRET_KEY'],
        ]]))->assertOk();
        $this->assertSame('pa55word', $this->send($job)['DATABASE_PASSWORD']);
        $deploy = $keep($this->postJson("/api/v1/websites/{$this->shop->id}/deploy/releases"))->assertAccepted()->json('job.id');
        $this->assertSame('sk_live_s3cret', ((array) $this->sent($deploy)['secrets'])['STRIPE_SECRET_KEY']);

        // The agent refuses a job with the values. The log has the answer of the agent, not the request.
        $this->answer = fn (HttpRequest $r) => str_starts_with($r->url(), self::AGENT) ? Http::response(['code' => 'invalid_argument', 'message' => 'The image does not exist.'], 400) : null;
        $refused = $keep($this->postJson("/api/v1/websites/{$this->shop->id}/secret-references/apply"))->assertAccepted()->json('job.id');
        $this->assertSame('pa55word', $this->send($refused)['DATABASE_PASSWORD']);
        $this->assertSame(JobState::Failed, AgentJob::findOrFail($refused)->state);
        $this->answer = null;

        // A value that is not valid fails the job. The message has the name of the variable,
        // and not the value.
        $this->vault['shop/production']['data']['data']['password'] = "pa55word\nsecond line";
        $broken = $keep($this->postJson("/api/v1/websites/{$this->shop->id}/secret-references/apply"))->assertAccepted()->json('job.id');
        $this->assertNull($this->send($broken));
        $this->assertSame('The panel could not read a secret: The value of the variable DATABASE_PASSWORD (the key password in Acme Vault) is not a valid value of an environment variable: it must be on one line, with up to 4096 characters.', AgentJob::findOrFail($broken)->error);

        foreach (['/api/v1/secret-accounts', "/api/v1/websites/{$this->shop->id}", "/api/v1/websites/{$this->shop->id}/secret-references", "/api/v1/websites/{$this->shop->id}/deploy",
            "/api/v1/jobs/{$job}", "/api/v1/jobs/{$deploy}", "/api/v1/jobs/{$refused}", "/api/v1/jobs/{$broken}"] as $url) {
            $keep($this->getJson($url))->assertOk();
        }
        $this->assertNotSame([], $logs);
        // The audit log has each change with the names, and no value. A refused change is not in it.
        $this->assertSame(['Acme Doppler (Doppler)', 'Acme Vault (HashiCorp Vault)', 'shop.acme.example: DATABASE_PASSWORD', 'shop.acme.example: STRIPE_SECRET_KEY'],
            AuditEntry::where('action', 'like', '%secret%')->where('action', 'not like', 'Applied%')->orderBy('target')->pluck('target')->all());
        $everything = implode("\n", [
            ...$answers, ...$logs, AuditEntry::all()->toJson(), json_encode(Description::of($this->acme, false, false)),
            ...array_map(fn (string $table) => DB::table($table)->get()->toJson(), ['agent_jobs', 'git_sources', 'releases', 'secret_accounts', 'secret_refs', 'websites']),
        ]);
        foreach (['hvs.good', 'hvs.n3w-t0ken', 'dp.st.good', 'pa55word', 'sk_live_s3cret'] as $secret) {
            $this->assertStringNotContainsString($secret, $everything);
        }
    }

    public function test_a_customer_never_reads_changes_or_uses_the_accounts_and_the_references_of_a_different_customer(): void
    {
        $other = $this->customer(attributes: ['name' => 'Other Ltd', 'email' => 'it@other.example']);
        $theirs = $this->vaultAccount($other, 'Their Vault');
        $site = $this->website($other, $this->shop->server, $this->shop->image, 'other.example');
        $theirProject = Project::create(['customer_id' => $other->id, 'name' => 'Theirs']);
        $theirEnvironment = $theirProject->environments()->create(['name' => 'production']);
        SecretRef::create(['secret_account_id' => $theirs->id, 'website_id' => $site->id, 'name' => 'DATABASE_PASSWORD', 'path' => 'shop/production', 'key' => 'password']);
        $this->actingWith($this->user(Role::Owner, $this->acme));
        $vault = $this->vaultAccount();
        $project = Project::create(['customer_id' => $this->acme->id, 'name' => 'Shop']);
        $production = $project->environments()->create(['name' => 'production']);
        $this->shop->update(['project_environment_id' => $production->id]);
        $this->putJson("/api/v1/websites/{$this->shop->id}/deploy", ['repository' => 'git@github.com:acme/shop.git', 'branch' => 'main'])->assertOk();

        // The account and the references of a different customer do not exist for Acme Ltd.
        foreach ([
            ['PATCH', "/api/v1/secret-accounts/{$theirs->id}", ['name' => 'Mine']],
            ['DELETE', "/api/v1/secret-accounts/{$theirs->id}", []],
            ['POST', "/api/v1/secret-accounts/{$theirs->id}/check", []],
            ['GET', "/api/v1/websites/{$site->id}/secret-references", []],
            ['PATCH', "/api/v1/websites/{$site->id}/secret-references", self::refs($vault, ['X'])],
            ['POST', "/api/v1/websites/{$site->id}/secret-references/apply", []],
            ['PATCH', "/api/v1/websites/{$site->id}/deploy/secret-references", self::refs($vault, ['X'])],
            ['PATCH', "/api/v1/projects/{$theirProject->id}/secret-references", self::refs($vault, ['X'])],
            ['PATCH', "/api/v1/project-environments/{$theirEnvironment->id}/secret-references", self::refs($vault, ['X'])],
        ] as [$method, $url, $body]) {
            $this->json($method, $url, $body)->assertNotFound();
        }
        $this->getJson("/api/v1/secret-accounts?customerId={$other->id}")->assertOk()->assertJsonPath('data', []);
        // A reference of Acme Ltd cannot use the account of a different customer.
        foreach (["/api/v1/websites/{$this->shop->id}/secret-references", "/api/v1/websites/{$this->shop->id}/deploy/secret-references",
            "/api/v1/projects/{$project->id}/secret-references", "/api/v1/project-environments/{$production->id}/secret-references"] as $url) {
            $this->patchJson($url, self::refs($theirs, ['DATABASE_PASSWORD']))->assertJsonValidationErrors('references.DATABASE_PASSWORD.accountId');
        }
        $this->assertSame([$site->id], SecretRef::pluck('website_id')->all());

        // A reference that points to the account of a different customer by a change in the
        // database never gives a value: the panel makes no request, and the job fails.
        SecretRef::create(['secret_account_id' => $theirs->id, 'project_id' => $project->id, 'name' => 'MAIL_PASSWORD', 'path' => 'shop/production', 'key' => 'password']);
        $job = $this->postJson("/api/v1/websites/{$this->shop->id}/secret-references/apply")->assertAccepted()->json('job.id');
        $this->assertNull($this->send($job));
        $this->assertSame('The panel could not read a secret: The secret manager of the variable MAIL_PASSWORD does not belong to the customer of shop.acme.example.', AgentJob::findOrFail($job)->error);
        SecretRef::where('project_id', $project->id)->update(['project_id' => null, 'git_source_id' => GitSource::where('website_id', $this->shop->id)->value('id'), 'name' => 'NPM_TOKEN']);
        $deploy = $this->postJson("/api/v1/websites/{$this->shop->id}/deploy/releases")->assertAccepted()->json('job.id');
        $this->assertNull($this->sent($deploy));
        $this->assertSame('The panel could not read a secret: The secret manager of the build secret NPM_TOKEN does not belong to the customer of the website.', AgentJob::findOrFail($deploy)->error);
        $this->assertSame([], $this->reads);

        // A reseller can see the accounts of its customers, but a website uses only an account
        // of its own customer.
        $reseller = $this->customer(attributes: ['name' => 'Hosting Co', 'email' => 'it@hosting.example', 'role' => 'reseller']);
        $client = $this->customer(attributes: ['name' => 'Client', 'email' => 'it@client.example', 'reseller_id' => $reseller->id]);
        $clientSite = $this->website($client, $this->shop->server, $this->shop->image, 'client.example');
        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user(Role::Reseller, $reseller));
        $own = $this->vaultAccount($reseller, 'Hosting Vault');
        $this->postJson('/api/v1/secret-accounts', ['name' => 'Client Vault', 'kind' => 'vault', 'address' => self::VAULT, 'credentials' => ['token' => 'hvs.good'], 'customerId' => $other->id])
            ->assertJsonValidationErrors('customerId');
        $forClient = $this->postJson('/api/v1/secret-accounts', ['name' => 'Client Vault', 'kind' => 'vault', 'address' => self::VAULT, 'credentials' => ['token' => 'hvs.good'], 'customerId' => $client->id])
            ->assertCreated()->assertJsonPath('customerId', $client->id)->json('id');
        $this->assertSame(['Client Vault', 'Hosting Vault'], array_column($this->getJson('/api/v1/secret-accounts')->json('data'), 'name'));
        $this->patchJson("/api/v1/websites/{$clientSite->id}/secret-references", self::refs($own, ['DATABASE_PASSWORD']))->assertJsonValidationErrors('references.DATABASE_PASSWORD.accountId');
        $this->patchJson("/api/v1/websites/{$clientSite->id}/secret-references", self::refs(SecretAccount::findOrFail($forClient), ['DATABASE_PASSWORD']))->assertAccepted();
        $this->app['auth']->forgetGuards();

        // A member with a list of websites cannot see or change the accounts, and cannot change
        // the references. The member can read them again with "Apply secrets".
        $this->actingWith($this->limitedMember());
        foreach ([
            ['GET', '/api/v1/secret-accounts', []],
            ['POST', '/api/v1/secret-accounts', ['name' => 'X', 'kind' => 'doppler', 'credentials' => ['token' => 'dp.st.good']]],
            ['PATCH', "/api/v1/secret-accounts/{$vault->id}", ['name' => 'Mine']],
            ['DELETE', "/api/v1/secret-accounts/{$vault->id}", []],
            ['POST', "/api/v1/secret-accounts/{$vault->id}/check", []],
            ['PATCH', "/api/v1/websites/{$this->shop->id}/secret-references", self::refs($vault, ['X'])],
            ['PATCH', "/api/v1/websites/{$this->shop->id}/deploy/secret-references", self::refs($vault, ['X'])],
            ['PATCH', "/api/v1/projects/{$project->id}/secret-references", self::refs($vault, ['X'])],
            ['PATCH', "/api/v1/project-environments/{$production->id}/secret-references", self::refs($vault, ['X'])],
        ] as [$method, $url, $body]) {
            $this->json($method, $url, $body)->assertForbidden();
        }
        $this->getJson("/api/v1/websites/{$this->shop->id}/secret-references")->assertOk();
        $this->postJson("/api/v1/websites/{$this->shop->id}/secret-references/apply")->assertAccepted();
        $this->assertSame(['Acme Vault', 'Client Vault', 'Hosting Vault', 'Their Vault'], SecretAccount::orderBy('name')->pluck('name')->all());
        $this->assertSame(0, SecretRef::where('name', 'X')->count());
    }

    public function test_a_preview_gets_the_references_of_its_website_only_with_the_setting(): void
    {
        $this->actingWith($this->user(Role::Owner, $this->acme));
        $vault = $this->vaultAccount();
        $doppler = $this->dopplerAccount();
        $this->putJson("/api/v1/websites/{$this->shop->id}/deploy", ['repository' => 'git@github.com:acme/shop.git', 'branch' => 'main'])->assertOk();
        $this->patchJson("/api/v1/websites/{$this->shop->id}/secret-references", self::refs($vault, ['DATABASE_PASSWORD']))->assertAccepted();
        $this->patchJson("/api/v1/websites/{$this->shop->id}/deploy/secret-references", ['references' => [
            'NPM_TOKEN' => ['accountId' => $doppler->id, 'path' => 'shop/prd', 'key' => 'STRIPE_SECRET_KEY'],
        ]])->assertOk();
        $settings = ['enabled' => true, 'domain' => 'preview.shop.acme.example'];
        $this->putJson("/api/v1/websites/{$this->shop->id}/previews", $settings + ['copyEnvironment' => true])->assertOk();
        $names = fn (Website|GitSource $owner) => array_map(fn (array $ref) => "{$ref['name']}={$ref['key']}", Secrets::listOf($owner));
        $open = fn () => $this->postJson("/api/v1/websites/{$this->shop->id}/previews", ['number' => 7, 'branch' => 'feature/csv'])->assertAccepted()->json('status');

        // With the setting on, the preview gets the references of its website and of the build
        // secrets of its website.
        $open();
        $site = Website::findOrFail(Preview::where('number', 7)->value('preview_website_id'));
        $source = GitSource::where('website_id', $site->id)->firstOrFail();
        $this->assertSame([['DATABASE_PASSWORD=password'], ['NPM_TOKEN=STRIPE_SECRET_KEY']], [$names($site), $names($source)]);
        $this->assertSame('pa55word', $this->send($this->lastJob($site, AgentAction::CreateWebsite))['DATABASE_PASSWORD']);
        $this->finish($this->lastJob($site, AgentAction::CreateWebsite), result: ['dnsPointsHere' => true]);
        $this->assertSame('sk_live_s3cret', ((array) $this->sent($this->lastJob($site, AgentAction::Deploy))['secrets'])['NPM_TOKEN']);
        // A user cannot change the references of the preview: they come from its website.
        $this->patchJson("/api/v1/websites/{$site->id}/secret-references", ['references' => ['DATABASE_PASSWORD' => null]])
            ->assertJsonValidationErrors(['variables' => 'This website is the preview of pull request #7, and it gets the environment variables of shop.acme.example. Change them there, or turn off this setting of the previews.']);
        $this->patchJson("/api/v1/websites/{$site->id}/deploy/secret-references", ['references' => ['NPM_TOKEN' => null]])
            ->assertJsonValidationErrors(['repository' => 'This website is the preview of pull request #7. Change the deploy settings of shop.acme.example.']);

        // The setting goes off: the preview loses the references at once, and gets a new
        // container with no value of the website.
        $this->putJson("/api/v1/websites/{$this->shop->id}/previews", $settings + ['copyEnvironment' => false])->assertOk();
        $this->assertSame([[], []], [$names($site), $names($source)]);
        $this->assertSame([], $this->send($this->lastJob($site, AgentAction::SetRuntime)));

        // With the setting off, a user gives the preview its own reference. A new commit keeps it.
        $this->patchJson("/api/v1/websites/{$site->id}/secret-references", ['references' => [
            'DATABASE_PASSWORD' => ['accountId' => $vault->id, 'path' => 'shop/production', 'key' => 'redis'],
        ]])->assertAccepted();
        $this->finish($this->lastJob($site, AgentAction::Deploy), result: ['commit' => str_repeat('b', 40), 'message' => 'First', 'removed' => []]);
        $this->assertSame('started', $open());
        $this->assertSame([['DATABASE_PASSWORD=redis'], []], [$names($site), $names($source)]);
        $this->assertSame('r3dis', $this->send($this->lastJob($site, AgentAction::SetRuntime))['DATABASE_PASSWORD']);
        $this->assertSame([], (array) $this->sent($this->lastJob($site, AgentAction::Deploy))['secrets']);

        // The setting goes on again: the references of the website replace the references of the preview.
        $this->putJson("/api/v1/websites/{$this->shop->id}/previews", $settings + ['copyEnvironment' => true])->assertOk();
        $this->assertSame([['DATABASE_PASSWORD=password'], ['NPM_TOKEN=STRIPE_SECRET_KEY']], [$names($site), $names($source)]);

        // The website removes its reference. The copy on the preview stays until the next deploy
        // of the preview. It does not count for the account, and it goes with the account.
        $this->patchJson("/api/v1/websites/{$this->shop->id}/secret-references", ['references' => ['DATABASE_PASSWORD' => null]])->assertAccepted();
        $this->assertSame(['Acme Doppler' => 1, 'Acme Vault' => 0], collect($this->getJson('/api/v1/secret-accounts')->json('data'))->pluck('variables', 'name')->all());
        $this->deleteJson("/api/v1/secret-accounts/{$vault->id}")->assertNoContent();
        $this->assertSame([[], ['NPM_TOKEN=STRIPE_SECRET_KEY']], [$names($site), $names($source)]);
        // An account that a website uses stays. The message names the variables and where they are.
        $this->deleteJson("/api/v1/secret-accounts/{$doppler->id}")
            ->assertJsonValidationErrors(['account' => '1 variable uses this account: NPM_TOKEN (the build secrets of shop.acme.example). Remove the references first.']);
    }

    public function test_a_preview_keeps_its_references_when_nothing_changes(): void
    {
        $this->actingWith($this->user(Role::Owner, $this->acme));
        $vault = $this->vaultAccount();
        $project = Project::create(['customer_id' => $this->acme->id, 'name' => 'Shop']);
        $production = $project->environments()->create(['name' => 'production']);
        $staging = $project->environments()->create(['name' => 'staging']);
        $previews = $project->environments()->create(['name' => 'preview']);
        $this->shop->update(['project_environment_id' => $production->id]);
        $this->putJson("/api/v1/websites/{$this->shop->id}/deploy", ['repository' => 'git@github.com:acme/shop.git', 'branch' => 'main'])->assertOk();
        $this->patchJson("/api/v1/websites/{$this->shop->id}/secret-references", self::refs($vault, ['DATABASE_PASSWORD']))->assertAccepted();
        $this->putJson("/api/v1/websites/{$this->shop->id}/previews", ['enabled' => true, 'domain' => 'preview.shop.acme.example', 'copyEnvironment' => true])->assertOk();
        $this->postJson("/api/v1/websites/{$this->shop->id}/previews", ['number' => 7, 'branch' => 'feature/csv'])->assertAccepted();
        $site = Website::findOrFail(Preview::where('number', 7)->value('preview_website_id'));
        $this->assertSame($previews->id, $site->project_environment_id);
        $refs = fn () => SecretRef::where('website_id', $site->id)->get(['id', 'name', 'key'])->toArray();
        $copies = $refs();
        $jobs = fn () => AgentJob::where(['website_id' => $site->id, 'action' => AgentAction::SetRuntime])->count();
        $before = $jobs();

        // The website goes to a different environment. The preview stays in "preview" with the
        // same variables: its references keep their rows, and it gets no new container.
        $this->putJson("/api/v1/websites/{$this->shop->id}/project", ['environmentId' => $staging->id])->assertSuccessful();
        $this->assertSame($copies, $refs());
        $this->assertSame($before, $jobs());

        // A changed reference changes the row of the copy.
        $this->patchJson("/api/v1/websites/{$this->shop->id}/secret-references", ['references' => [
            'DATABASE_PASSWORD' => ['accountId' => $vault->id, 'path' => 'shop/production', 'key' => 'redis'],
        ]])->assertAccepted();
        $this->putJson("/api/v1/websites/{$this->shop->id}/project", ['environmentId' => $production->id])->assertSuccessful();
        $this->assertSame([['id' => $copies[0]['id'], 'name' => 'DATABASE_PASSWORD', 'key' => 'redis']], $refs());
        $this->assertSame($before + 1, $jobs());
        $this->assertSame('r3dis', $this->send($this->lastJob($site, AgentAction::SetRuntime))['DATABASE_PASSWORD']);
    }

    public function test_the_references_count_in_the_limit_of_50_variables(): void
    {
        $this->actingWith($this->user(Role::Owner, $this->acme));
        $vault = $this->vaultAccount();
        $project = Project::create(['customer_id' => $this->acme->id, 'name' => 'Shop', 'environment' => self::many('P', 20)]);
        $production = $project->environments()->create(['name' => 'production', 'environment' => self::many('E', 26)]);
        $this->shop->update(['project_environment_id' => $production->id]);
        $urls = [
            "/api/v1/projects/{$project->id}/secret-references",
            "/api/v1/project-environments/{$production->id}/secret-references",
            "/api/v1/websites/{$this->shop->id}/secret-references",
        ];
        $tooMany = fn (string $website, int $total) => ['references' => "The website {$website} would have {$total} environment variables with the variables of its project. A website can have 50. Remove some variables first."];

        // The website has 20 + 26 + 2 = 48 variables. Each reference with a new name adds one.
        $this->patchJson($urls[0], self::refs($vault, ['P_NEW']))->assertAccepted();
        $this->patchJson($urls[1], self::refs($vault, ['E_NEW']))->assertAccepted();
        foreach ($urls as $url) {
            $this->patchJson($url, self::refs($vault, ['NEW']))->assertJsonValidationErrors($tooMany('shop.acme.example', 51));
        }
        // A reference with the name of a variable replaces it, and does not add to the total.
        $this->patchJson($urls[0], self::refs($vault, ['P_0']))->assertAccepted();
        $this->patchJson($urls[1], self::refs($vault, ['E_0', 'P_1']))->assertAccepted();
        $this->patchJson($urls[2], self::refs($vault, ['LOG_LEVEL', 'E_1']))->assertAccepted();
        $this->assertSame(0, SecretRef::where('name', 'NEW')->count());
        $environment = $this->send($this->lastJob($this->shop, AgentAction::SetRuntime));
        $this->assertCount(50, $environment);
        $this->assertSame(['pa55word', 'pa55word', 'pa55word', 'x'], [$environment['P_0'], $environment['E_1'], $environment['LOG_LEVEL'], $environment['P_2']]);

        // A preview in the environment "preview" gets the references of the project and of that
        // environment: 21 + 28 = 49 variables.
        $previews = $project->environments()->create(['name' => 'preview', 'environment' => self::many('V', 28)]);
        $this->putJson("/api/v1/websites/{$this->shop->id}/deploy", ['repository' => 'git@github.com:acme/shop.git', 'branch' => 'main'])->assertOk();
        $this->putJson("/api/v1/websites/{$this->shop->id}/previews", ['enabled' => true, 'domain' => 'preview.shop.acme.example'])->assertOk();
        $this->postJson("/api/v1/websites/{$this->shop->id}/previews", ['number' => 7, 'branch' => 'feature/csv'])->assertAccepted();
        $site = Website::findOrFail(Preview::where('number', 7)->value('preview_website_id'));
        $this->assertSame($previews->id, $site->project_environment_id);
        $this->assertCount(49, Variables::forWebsite($site));
        $url = "/api/v1/project-environments/{$previews->id}/secret-references";
        $this->patchJson($url, self::refs($vault, ['V_NEW']))->assertAccepted()->assertJsonPath('jobs.0.websiteId', $site->id);
        $this->patchJson($url, self::refs($vault, ['V_NEW_2']))->assertJsonValidationErrors($tooMany($site->name, 51));
        $this->patchJson("/api/v1/websites/{$site->id}/secret-references", self::refs($vault, ['OWN']))->assertJsonValidationErrors($tooMany($site->name, 51));
        $this->assertCount(50, $this->send($this->lastJob($site, AgentAction::SetRuntime)));
    }

    public function test_a_staging_copy_gets_the_references_of_its_website(): void
    {
        $this->actingWith($this->user());
        $vault = $this->vaultAccount();
        $project = Project::create(['customer_id' => $this->acme->id, 'name' => 'Shop']);
        $production = $project->environments()->create(['name' => 'production']);
        $staging = $project->environments()->create(['name' => 'staging', 'environment' => self::many('S', 47)]);
        $this->shop->update(['project_environment_id' => $production->id]);
        $this->patchJson("/api/v1/websites/{$this->shop->id}/secret-references", self::refs($vault, ['DATABASE_PASSWORD']))->assertAccepted();

        // The copy has 47 + 2 + 1 = 50 variables in the environment "staging". It reads the
        // values when the panel sends the job that makes it.
        $copy = $this->postJson("/api/v1/websites/{$this->shop->id}/staging")->assertAccepted()->json('website.id');
        $this->assertSame($staging->id, Website::findOrFail($copy)->project_environment_id);
        $this->assertSame(['DATABASE_PASSWORD=password'], array_map(fn (array $ref) => "{$ref['name']}={$ref['key']}", Secrets::listOf(Website::findOrFail($copy))));
        $environment = $this->send($this->lastJob($copy, AgentAction::CreateWebsite));
        $this->assertCount(50, $environment);
        $this->assertSame('pa55word', $environment['DATABASE_PASSWORD']);
        $this->assertStringNotContainsString('pa55word', json_encode(AgentJob::where('website_id', $copy)->pluck('payload')));

        // The references count: with one more reference, a copy does not fit in "staging". It
        // stays in the environment of its website.
        $this->patchJson("/api/v1/websites/{$this->shop->id}/secret-references", self::refs($vault, ['REDIS_PASSWORD']))->assertAccepted();
        $this->assertSame($production->id, Projects::environmentForStaging($this->shop->fresh()));
    }
}
