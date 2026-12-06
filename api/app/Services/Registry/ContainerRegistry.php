<?php

namespace App\Services\Registry;

use App\Services\Notifications\SmtpHost;
use App\Services\Plugins\Outbound;
use Illuminate\Http\Client\ConnectionException;
use RuntimeException;

/**
 * The registry of a container image of a customer (docs/container-images.md). The panel asks
 * the registry for the digest of the image, and the agent then pulls that digest only.
 *
 * The customer selects the registry, so the panel connects only to a public address of the
 * registry. It finds the addresses one time, checks each one, and connects to an address that
 * it checked. It follows no redirect. Thus a customer cannot make the panel connect to an
 * address in the private network of the operator.
 */
class ContainerRegistry
{
    public function __construct(private Outbound $outbound) {}

    /**
     * Gives the digest of an image: the digest of a tag, or a digest that the registry has.
     *
     * @param  string  $version  a tag, for example "1.4", or a digest ("sha256:…")
     * @param  array{username: string, password: string}|null  $login  the sign-in to a private registry
     *
     * @throws RuntimeException with a message for people
     */
    public function digest(string $reference, string $version, ?array $login = null): string
    {
        $client = new RegistryClient($login, fn (string $host, int $port) => $this->publicAddresses($host));
        try {
            $digest = $client->digest($reference, $version);
        } catch (RuntimeException $e) {
            if (str_contains($e->getMessage(), 'status 401') || str_contains($e->getMessage(), 'status 403')) {
                throw new RuntimeException($login === null
                    ? 'The registry needs a sign-in for this image. Enter the user name and the password or the token.'
                    : 'The registry refused the sign-in. Check the user name and the password or the token.');
            }
            throw $e;
        } catch (ConnectionException) {
            throw new RuntimeException('The panel cannot connect to the registry. Check the image reference.');
        }
        if ($digest === null) {
            throw new RuntimeException("The registry does not have {$version} of this image.");
        }

        return $digest;
    }

    /**
     * The public addresses of the host of a registry.
     *
     * @return list<string>
     */
    private function publicAddresses(string $host): array
    {
        $addresses = $this->outbound->addresses($host);
        if ($addresses === []) {
            throw new RuntimeException("The panel cannot find the address of the registry {$host}. Check the image reference.");
        }
        foreach ($addresses as $ip) {
            if (! SmtpHost::isPublic($ip)) {
                throw new RuntimeException("The registry {$host} does not have a public address. Use a registry on the internet.");
            }
        }

        return $addresses;
    }
}
