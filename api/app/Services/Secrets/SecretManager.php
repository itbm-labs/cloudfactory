<?php

namespace App\Services\Secrets;

use App\Models\SecretAccount;
use Illuminate\Http\Client\PendingRequest;

/**
 * A driver of one kind of secret manager (docs/secret-managers.md). The panel makes a new driver
 * for each send of a job, so a driver can keep a sign-in token for the reads of that send.
 */
interface SecretManager
{
    /**
     * Signs in with the credentials of the account. Throws when the secret manager refuses them
     * or does not answer.
     *
     * @throws SecretUnavailable
     */
    public function check(SecretAccount $account, PendingRequest $http): void;

    /**
     * Reads the values of the keys at one path.
     *
     * @param  list<string>  $keys
     * @return array<string, string> the value of each key
     *
     * @throws SecretUnavailable
     */
    public function read(SecretAccount $account, PendingRequest $http, string $path, array $keys): array;

    /** The reason that the path is not valid for this kind, or null. */
    public function refusePath(string $path): ?string;
}
