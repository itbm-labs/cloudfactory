<?php

namespace App\Services\Secrets;

use App\Models\SecretAccount;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * Doppler. The account has a service token (one project and one config) or a token of a
 * service account. A reference has "PROJECT/CONFIG", or nothing for the project and the config
 * of a service token, and the name of the secret. The panel reads the computed value: Doppler
 * replaces the references to other secrets in it.
 */
class Doppler implements SecretManager
{
    /** The address of the Doppler API. */
    public const API = 'https://api.doppler.com';

    /** "PROJECT/CONFIG": the names of Doppler, of lower-case letters, digits, "_" and "-". */
    private const PATH = '/^[a-z0-9_-]{1,60}\/[a-z0-9_-]{1,60}$/';

    public function check(SecretAccount $account, PendingRequest $http): void
    {
        $response = $this->send(fn () => (clone $http)->withToken($this->token($account))->get('/v3/me'), $account);
        if (! $response->successful()) {
            throw new SecretUnavailable("Doppler refused the token of the account {$account->name} (HTTP status {$response->status()}).");
        }
    }

    public function read(SecretAccount $account, PendingRequest $http, string $path, array $keys): array
    {
        $query = [];
        if ($path !== '') {
            [$query['project'], $query['config']] = explode('/', $path, 2);
        }
        $response = $this->send(fn () => (clone $http)->withToken($this->token($account))->get('/v3/configs/config/secrets', $query), $account);
        if (! $response->successful()) {
            throw new SecretUnavailable('Doppler did not give the secrets of '.($path ?: 'the token')." of {$account->name} (HTTP status {$response->status()}).");
        }
        $secrets = $response->json('secrets');
        $values = [];
        foreach ($keys as $key) {
            $value = is_array($secrets) ? ($secrets[$key]['computed'] ?? null) : null;
            if (! is_string($value)) {
                throw new SecretUnavailable('The config '.($path ?: 'of the token')." of {$account->name} has no secret {$key}.");
            }
            $values[$key] = $value;
        }

        return $values;
    }

    public function refusePath(string $path): ?string
    {
        return $path === '' || preg_match(self::PATH, $path) ? null : 'Enter PROJECT/CONFIG, for example shop/prd, or nothing for the project and the config of a service token.';
    }

    private function token(SecretAccount $account): string
    {
        return (string) (($account->credentials ?? [])['token'] ?? '');
    }

    /** @param  callable(): Response  $call */
    private function send(callable $call, SecretAccount $account): Response
    {
        return Secrets::send($call, $account, "The panel cannot connect to Doppler for {$account->name}.");
    }
}
