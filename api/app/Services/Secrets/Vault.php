<?php

namespace App\Services\Secrets;

use App\Models\SecretAccount;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * HashiCorp Vault and OpenBao, with the KV secrets engine version 2. The account signs in with a
 * token, or with the role ID and the secret ID of an AppRole. A reference has the path of the
 * secret under the mount ("shop/production") and the key of a field of the secret.
 */
class Vault implements SecretManager
{
    /** The KV path: names of letters, digits, ".", "_" and "-", with "/" between them. */
    private const PATH = '/^[A-Za-z0-9_.-]+(\/[A-Za-z0-9_.-]+)*$/';

    /** The token of each account for this send. */
    private array $tokens = [];

    public function check(SecretAccount $account, PendingRequest $http): void
    {
        $response = $this->send(fn () => $this->authed($account, $http)->get('/v1/auth/token/lookup-self'), $account);
        if (! $response->successful()) {
            throw new SecretUnavailable("Vault refused the token of the account {$account->name} (HTTP status {$response->status()}).");
        }
    }

    public function read(SecretAccount $account, PendingRequest $http, string $path, array $keys): array
    {
        $segments = implode('/', array_map('rawurlencode', explode('/', $path)));
        $mount = rawurlencode($account->setting('mount', 'secret'));
        $response = $this->send(fn () => $this->authed($account, $http)->get("/v1/{$mount}/data/{$segments}"), $account);
        if ($response->status() === 404) {
            throw new SecretUnavailable("The secret {$path} does not exist in the mount {$account->setting('mount', 'secret')} of {$account->name}.");
        }
        if (! $response->successful()) {
            throw new SecretUnavailable("Vault did not give the secret {$path} of {$account->name} (HTTP status {$response->status()}).");
        }
        $data = $response->json('data.data');
        if (! is_array($data)) {
            throw new SecretUnavailable("The secret {$path} of {$account->name} is not a KV version 2 secret.");
        }
        $values = [];
        foreach ($keys as $key) {
            if (! array_key_exists($key, $data) || ! is_scalar($data[$key])) {
                throw new SecretUnavailable("The secret {$path} of {$account->name} has no key {$key}.");
            }
            $values[$key] = (string) $data[$key];
        }

        return $values;
    }

    public function refusePath(string $path): ?string
    {
        return preg_match(self::PATH, $path) && array_intersect(['.', '..'], explode('/', $path)) === [] ? null : 'Enter the path of the secret under the mount, for example shop/production.';
    }

    /** The request with the token of the account, in its namespace. */
    private function authed(SecretAccount $account, PendingRequest $http): PendingRequest
    {
        return $this->inNamespace($account, $http)->withHeaders(['X-Vault-Token' => $this->token($account, $http)]);
    }

    /**
     * The request in the namespace of the account (Vault Enterprise and HCP Vault). The AppRole
     * sign-in needs it too: the AppRole is in the namespace.
     */
    private function inNamespace(SecretAccount $account, PendingRequest $http): PendingRequest
    {
        $namespace = $account->setting('namespace');

        return $namespace === '' ? clone $http : (clone $http)->withHeaders(['X-Vault-Namespace' => $namespace]);
    }

    private function token(SecretAccount $account, PendingRequest $http): string
    {
        if (isset($this->tokens[$account->id])) {
            return $this->tokens[$account->id];
        }
        $credentials = $account->credentials ?? [];
        if ($account->setting('auth', 'token') !== 'approle') {
            return $this->tokens[$account->id] = (string) ($credentials['token'] ?? '');
        }
        $mount = rawurlencode($account->setting('authMount', 'approle'));
        $response = $this->send(fn () => $this->inNamespace($account, $http)->post("/v1/auth/{$mount}/login", [
            'role_id' => (string) ($credentials['roleId'] ?? ''),
            'secret_id' => (string) ($credentials['secretId'] ?? ''),
        ]), $account);
        $token = $response->json('auth.client_token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw new SecretUnavailable("Vault refused the AppRole of the account {$account->name} (HTTP status {$response->status()}).");
        }

        return $this->tokens[$account->id] = $token;
    }

    /** @param  callable(): Response  $call */
    private function send(callable $call, SecretAccount $account): Response
    {
        return Secrets::send($call, $account, "The panel cannot connect to {$account->name} ({$account->address}).");
    }
}
