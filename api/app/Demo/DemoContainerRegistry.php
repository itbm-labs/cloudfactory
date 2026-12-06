<?php

namespace App\Demo;

use App\Services\Plugins\Outbound;
use App\Services\Registry\ContainerRegistry;
use RuntimeException;

/**
 * The registry of the container images of the customers in the demonstration mode. It asks no
 * registry. Each tag has a stable digest.
 *
 * - A reference with "private" needs a sign-in. Each sign-in is correct.
 * - A reference with "missing" does not exist.
 */
class DemoContainerRegistry extends ContainerRegistry
{
    public function __construct()
    {
        parent::__construct(new Outbound);
    }

    public function digest(string $reference, string $version, ?array $login = null): string
    {
        if (str_contains($reference, 'missing')) {
            throw new RuntimeException("The registry does not have {$version} of this image.");
        }
        if (str_contains($reference, 'private') && $login === null) {
            throw new RuntimeException('The registry needs a sign-in for this image. Enter the user name and the password or the token.');
        }

        return str_starts_with($version, 'sha256:') ? $version : 'sha256:'.hash('sha256', "{$reference}:{$version}");
    }
}
