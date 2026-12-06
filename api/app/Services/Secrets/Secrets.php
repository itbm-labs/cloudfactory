<?php

namespace App\Services\Secrets;

use App\Models\GitSource;
use App\Models\Project;
use App\Models\ProjectEnvironment;
use App\Models\SecretAccount;
use App\Models\SecretRef;
use App\Models\User;
use App\Models\Website;
use App\Providers\DemoServiceProvider;
use App\Services\Notifications\SmtpHost;
use App\Services\Plugins\Outbound;
use App\Validation\Input;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;

/**
 * The secret managers (docs/secret-managers.md): the drivers, the connection to the address of
 * an account, and the values of the secret references. The panel reads the values each time
 * that it sends a job with a website, and keeps no copy.
 *
 * The rule for customer URLs: the panel resolves the host name one time, checks each address,
 * and connects to the address that it checked. An account of a customer connects only to public
 * addresses. Only an administrator can set an address in a private network, for example a Vault
 * server of the provider. No account connects to the loopback interface or to a link-local
 * address, which has the private service address of the agent.
 */
class Secrets
{
    /** The message for a member with a list of websites. */
    public const LIMITED = 'Your access is limited to some websites of the account. Ask a manager of the account to change the secret references.';

    /** The seconds that the panel waits for a secret manager. */
    public const TIMEOUT = 10;

    /**
     * The seconds for all reads of one send of a job: the variables and the build secrets
     * together. A slow secret manager does not hold the queue worker longer.
     */
    public const SEND_LIMIT = 20;

    /** The message when the time of the reads is over. */
    public const LATE = 'The secret managers did not give the values in '.self::SEND_LIMIT.' seconds.';

    /**
     * The end of the time for the reads, as a Unix time in seconds, or null before the first
     * read. The time starts at the first read of this instance: AgentClient uses one instance
     * for each send of a job.
     */
    private ?float $deadline = null;

    public function __construct(private Outbound $outbound) {}

    /** The driver of a kind. A new driver for each send keeps the sign-in tokens of that send only. */
    public static function driver(string $kind): SecretManager
    {
        return match ($kind) {
            SecretAccount::DOPPLER => new Doppler,
            SecretAccount::INFISICAL => new Infisical,
            SecretAccount::VAULT => new Vault,
            default => throw new SecretUnavailable("The panel does not know the secret manager {$kind}."),
        };
    }

    /**
     * The reason that the panel does not connect to the address, or null. $private is true when
     * an administrator sets the address.
     */
    public function refuseAddress(string $address, bool $private): ?string
    {
        return $this->pinned($address, $private)[1];
    }

    /**
     * The checked addresses of the host of an address, or the reason of a refusal.
     *
     * @return array{0: list<string>, 1: ?string}
     */
    private function pinned(string $address, bool $private): array
    {
        $url = parse_url($address);
        $scheme = strtolower((string) ($url['scheme'] ?? ''));
        if (! is_array($url) || ! isset($url['host']) || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])
            || ! in_array($url['path'] ?? '/', ['', '/'], true)) {
            return [[], 'Enter the address of the secret manager, for example https://vault.example.com:8200.'];
        }
        // Only a private network of the provider can use HTTP.
        if ($scheme !== 'https' && ! ($private && $scheme === 'http')) {
            return [[], 'The address must start with https://.'];
        }
        if (DemoServiceProvider::enabled()) {
            return [[], null];
        }
        $host = strtolower(trim($url['host'], '[]'));
        $addresses = $this->outbound->addresses($host);
        if ($addresses === []) {
            return [[], 'The panel cannot find the address of this host. Check the name.'];
        }
        foreach ($addresses as $ip) {
            if (Outbound::refused($ip, false) !== null || (! $private && ! SmtpHost::isPublic($ip))) {
                return [[], $private ? "The address {$ip} of this host is not permitted." : 'The host must have a public address. Ask your provider to add a secret manager in a private network.'];
            }
        }

        return [$addresses, null];
    }

    /**
     * A request to the secret manager of the account: no redirect, a short time limit, and the
     * addresses that the panel checked.
     *
     * @throws SecretUnavailable
     */
    public function http(SecretAccount $account): PendingRequest
    {
        [$addresses, $refusal] = $this->pinned($account->address, (bool) $account->private_address);
        if ($refusal !== null) {
            throw new SecretUnavailable("The panel does not connect to the address of {$account->name}: {$refusal}");
        }
        $options = ['allow_redirects' => false];
        if ($addresses !== []) {
            $host = strtolower(trim((string) parse_url($account->address, PHP_URL_HOST), '[]'));
            // The scheme can have upper-case letters. With a wrong port, curl does not use the
            // pin and finds the address of the host again.
            $scheme = strtolower((string) parse_url($account->address, PHP_URL_SCHEME));
            $port = parse_url($account->address, PHP_URL_PORT) ?: ($scheme === 'http' ? 80 : 443);
            $pin = implode(',', array_map(fn (string $ip) => str_contains($ip, ':') ? "[{$ip}]" : $ip, $addresses));
            $options['curl'] = [CURLOPT_RESOLVE => ["{$host}:{$port}:{$pin}"]];
        }
        $http = Http::baseUrl(rtrim($account->address, '/'))
            ->acceptJson()
            ->timeout(self::TIMEOUT)
            ->connectTimeout(5)
            ->withUserAgent('Cloudfactory')
            ->withOptions($options);
        if ($this->deadline === null) {
            return $http;
        }
        // During a send, each request gets the time that is left, and no request starts after
        // the end of the time.
        $deadline = $this->deadline;

        return $http->withMiddleware(fn (callable $handler) => function (RequestInterface $request, array $options) use ($handler, $deadline) {
            $left = $deadline - self::clock();
            if ($left <= 0) {
                throw new SecretUnavailable(self::LATE);
            }
            $options['timeout'] = min($options['timeout'] ?? self::TIMEOUT, $left);
            $options['connect_timeout'] = min($options['connect_timeout'] ?? 5, $left);

            return $handler($request, $options);
        });
    }

    /**
     * Sends one request of a driver. Each failure is a SecretUnavailable, also an answer that
     * stops after its status line. The message has the HTTP status, and never the text of the
     * answer. Thus the panel never takes the failure for an answer of the agent.
     *
     * @param  callable(): Response  $call
     * @param  string  $unreachable  the message when the panel cannot connect
     *
     * @throws SecretUnavailable
     */
    public static function send(callable $call, SecretAccount $account, string $unreachable): Response
    {
        try {
            return $call();
        } catch (RequestException $e) {
            throw new SecretUnavailable("The answer of {$account->name} stopped before its end (HTTP status {$e->response->status()}).");
        } catch (HttpClientException|TransferException) {
            throw new SecretUnavailable($unreachable);
        }
    }

    /** The time now, as a Unix time in seconds. The tests can change it. */
    private static function clock(): float
    {
        return now()->getPreciseTimestamp(3) / 1000;
    }

    /** Signs in with the account. Gives the reason of a failure, or null. The account can be new. */
    public function signIn(SecretAccount $account): ?string
    {
        if (DemoServiceProvider::enabled()) {
            return null;
        }
        try {
            self::driver($account->kind)->check($account, $this->http($account));
        } catch (SecretUnavailable $e) {
            return mb_substr($e->getMessage(), 0, 500);
        }

        return null;
    }

    /** Signs in with the account, and records the result on the account. Gives the reason of a failure, or null. */
    public function check(SecretAccount $account): ?string
    {
        $error = $this->signIn($account);
        $account->update(['checked_at' => now(), 'check_error' => $error]);

        return $error;
    }

    /**
     * The values of the references, by the name of each variable. One read for each path of
     * each account. Each value must be a valid value of an environment variable, or with $rule
     * "secretValue" of a secret of the build commands.
     *
     * @param  array<string, SecretRef>  $refs  the references, by the name of the variable
     * @return array<string, string>
     *
     * @throws SecretUnavailable
     */
    public function resolve(array $refs, string $rule = 'envValue'): array
    {
        if ($refs === []) {
            return [];
        }
        $this->deadline ??= self::clock() + self::SEND_LIMIT;
        $groups = [];
        foreach ($refs as $name => $ref) {
            $groups[$ref->secret_account_id."\0".$ref->path][$name] = $ref;
        }
        $drivers = [];
        $values = [];
        foreach ($groups as $group) {
            $first = reset($group);
            $account = $first->account ?? throw new SecretUnavailable("The secret manager of the variable {$first->name} does not exist.");
            if (DemoServiceProvider::enabled()) {
                // The demonstration mode connects to no secret manager.
                foreach ($group as $name => $ref) {
                    $values[$name] = "demo-{$ref->key}";
                }

                continue;
            }
            // The look-up of the host name of each account is in the time too.
            if (self::clock() >= $this->deadline) {
                throw new SecretUnavailable(self::LATE);
            }
            $driver = $drivers[$account->kind] ??= self::driver($account->kind);
            $read = $driver->read($account, $this->http($account), $first->path, array_values(array_unique(array_map(fn (SecretRef $r) => $r->key, $group))));
            foreach ($group as $name => $ref) {
                $value = $read[$ref->key];
                // The message has the name of the variable, and never the value.
                if (! Input::valid($rule, $value)) {
                    throw new SecretUnavailable($rule === 'envValue'
                        ? "The value of the variable {$name} (the key {$ref->key} in {$account->name}) is not a valid value of an environment variable: it must be on one line, with up to 4096 characters."
                        : "The value of the build secret {$name} (the key {$ref->key} in {$account->name}) is not a valid secret of a deploy: it must be on one line, with 1 to 4096 characters.");
                }
                $values[$name] = $value;
            }
        }
        ksort($values);

        return $values;
    }

    /**
     * The secrets of the build commands of a Git source: its values and the values of its
     * references.
     *
     * @return array<string, string>
     *
     * @throws SecretUnavailable
     */
    public function forBuild(GitSource $source): array
    {
        $refs = self::refsOf($source);
        $customerId = (string) $source->website?->customer_id;
        foreach ($refs as $name => $ref) {
            // An account of a different customer never gives a value to this website.
            if (! $ref->account || ! $ref->account->usableBy($customerId)) {
                throw new SecretUnavailable("The secret manager of the build secret {$name} does not belong to the customer of the website.");
            }
        }
        $values = array_merge($source->secrets ?? [], $this->resolve($refs, 'secretValue'));
        ksort($values);

        return $values;
    }

    /**
     * The references of a website, a project, an environment or a Git source, by the name of
     * the variable.
     *
     * @return array<string, SecretRef>
     */
    public static function refsOf(Website|Project|ProjectEnvironment|GitSource $owner): array
    {
        return SecretRef::with('account')->where(self::ownerColumn($owner), $owner->getKey())->orderBy('name')->get()->keyBy('name')->all();
    }

    /**
     * Removes the references with the names that get a value in a change of variables. A value
     * of null in the change removes only a value.
     *
     * @param  array<string, string|null>  $changes
     */
    public static function dropRefs(Website|Project|ProjectEnvironment|GitSource $owner, array $changes): void
    {
        $names = array_keys(array_filter($changes, fn (?string $value) => $value !== null));
        if ($names !== []) {
            SecretRef::where(self::ownerColumn($owner), $owner->getKey())->whereIn('name', $names)->delete();
        }
    }

    /**
     * Gives a copy the references of its source: a staging copy, or a preview that gets the
     * variables and the build secrets of its website. The copy then has no different references.
     *
     * Each name keeps its row and its ID. The ID is in the marker of the variable
     * (Variables::of()), so a copy with no change gives the same variables, and the preview gets
     * no new container.
     */
    public static function copyRefs(Website|GitSource $from, Website|GitSource $to): void
    {
        $column = self::ownerColumn($to);
        $refs = SecretRef::where($column, $from->getKey())->get()->keyBy('name');
        SecretRef::where($column, $to->getKey())->whereNotIn('name', $refs->keys()->all())->delete();
        $copies = SecretRef::where($column, $to->getKey())->get()->keyBy('name');
        foreach ($refs as $name => $ref) {
            ($copies[$name] ?? new SecretRef([$column => $to->getKey(), 'name' => $name]))
                ->fill(['secret_account_id' => $ref->secret_account_id, 'path' => $ref->path, 'key' => $ref->key])
                ->save();
        }
    }

    /**
     * A member with a list of websites cannot change the references (SecretRefController). A
     * value with the name of a reference removes the reference, so the member cannot set it
     * either: only a manager of the account can set the reference again.
     *
     * @param  array<string, string|null>  $changes
     */
    public static function refuseLimitedDrop(?User $user, Website|GitSource $owner, array $changes): void
    {
        if (! $user?->limited_websites) {
            return;
        }
        $names = array_keys(array_filter($changes, fn (?string $value) => $value !== null));
        abort_if(array_intersect($names, array_keys(self::refsOf($owner))) !== [], 403, self::LIMITED);
    }

    /**
     * The references of an owner for the API: where each value is, never the value.
     *
     * @return list<array<string, mixed>>
     */
    public static function listOf(Website|Project|ProjectEnvironment|GitSource $owner): array
    {
        return array_values(array_map(fn (SecretRef $ref) => $ref->present(), self::refsOf($owner)));
    }

    /** The column of the owner of a reference. */
    public static function ownerColumn(Website|Project|ProjectEnvironment|GitSource $owner): string
    {
        return match (true) {
            $owner instanceof Website => 'website_id',
            $owner instanceof Project => 'project_id',
            $owner instanceof GitSource => 'git_source_id',
            default => 'project_environment_id',
        };
    }
}
