<?php

namespace App\Plans\Features;

use App\Plans\PlanSwitch;

/**
 * The customers of the plan can add their own container images from a registry, and run
 * websites from them (docs/container-images.md). Each image runs in the gVisor sandbox of its
 * website, as the Unix user of the website, with the limits of the plan.
 */
final class ContainerImages extends PlanSwitch
{
    public function key(): string
    {
        return 'container_images';
    }

    public function label(): string
    {
        return 'Own container images';
    }

    public function noun(): string
    {
        return 'own container images';
    }

    public function description(): string
    {
        return 'The customer can run websites from container images of their own, from a registry. Each image runs in the gVisor sandbox with the limits of the plan.';
    }

    public function default(): bool
    {
        return false;
    }
}
