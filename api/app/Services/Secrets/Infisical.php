<?php

namespace App\Services\Secrets;

use App\Models\SecretAccount;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * Infisical, in the cloud or on a server of the customer. The account signs in with the client
 * ID and the client secret of a machine identity (universal auth), and has the ID of the
 * project and the slug of the environment, for example "prod". A reference has the folder of the
 * secret ("/" or "/shop") and the name of the secret.
 */
class Infisical implements SecretManager
{
    /** The default address of the cloud service. */
    public const CLOUD = 'https://app.infisical.com';

    /** A folder: "/", or names of letters, digits, ".", "_" and "-", each after a "/". */
    private const PATH = '/^(\/|(\/[A-Za-z0-9_.-]+)+)$/';

    /** The access token of each account for this send. */
    private array $tokens = [];

    public function check(SecretAccount $account, PendingRequest $http): void
    {
        $this->token($account, $http);
    }

    /**
     * One request for the folder: the secrets of the folder and the secrets that it imports,
     * with the references to other secrets replaced by their values. A secret of the folder
     * replaces an imported secret with the same name.
     */
    public function read(SecretAccount $account, PendingRequest $http, string $path, array $keys): array
    {
        $folder = $path === '' ? '/' : $path;
        $response = $this->send(fn () => (clone $http)->withToken($this->token($account, $http))->get('/api/v3/secrets/raw', [
            'workspaceId' => $account->setting('projectId'),
            'environment' => $account->setting('environment'),
            'secretPath' => $folder,
            'expandSecretReferences' => 'true',
            'include_imports' => 'true',
        ]), $account);
        if ($response->status() === 404 || $response->status() === 400) {
            throw new SecretUnavailable("The folder {$folder} does not exist in {$account->name}.");
        }
        $secrets = $response->json('secrets');
        if (! $response->successful() || ! is_array($secrets)) {
            throw new SecretUnavailable("Infisical did not give the secrets of the folder {$folder} of {$account->name} (HTTP status {$response->status()}).");
        }
        $found = [];
        foreach ([$secrets, ...array_map(fn ($import) => is_array($import['secrets'] ?? null) ? $import['secrets'] : [], (array) $response->json('imports'))] as $list) {
            foreach ($list as $secret) {
                if (is_array($secret) && is_string($secret['secretKey'] ?? null) && is_string($secret['secretValue'] ?? null)) {
                    $found[$secret['secretKey']] ??= $secret['secretValue'];
                }
            }
        }
        $values = [];
        foreach ($keys as $key) {
            $values[$key] = $found[$key] ?? throw new SecretUnavailable("The secret {$key} does not exist in the folder {$folder} of {$account->name}.");
        }

        return $values;
    }

    public function refusePath(string $path): ?string
    {
        return $path === '' || (preg_match(self::PATH, $path) && array_intersect(['.', '..'], explode('/', $path)) === []) ? null : 'Enter the folder of the secret, for example / or /shop.';
    }

    private function token(SecretAccount $account, PendingRequest $http): string
    {
        if (isset($this->tokens[$account->id])) {
            return $this->tokens[$account->id];
        }
        $credentials = $account->credentials ?? [];
        $response = $this->send(fn () => (clone $http)->post('/api/v1/auth/universal-auth/login', [
            'clientId' => (string) ($credentials['clientId'] ?? ''),
            'clientSecret' => (string) ($credentials['clientSecret'] ?? ''),
        ]), $account);
        $token = $response->json('accessToken');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw new SecretUnavailable("Infisical refused the machine identity of the account {$account->name} (HTTP status {$response->status()}).");
        }

        return $this->tokens[$account->id] = $token;
    }

    /** @param  callable(): Response  $call */
    private function send(callable $call, SecretAccount $account): Response
    {
        return Secrets::send($call, $account, "The panel cannot connect to {$account->name} ({$account->address}).");
    }
}
