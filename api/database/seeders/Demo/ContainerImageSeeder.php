<?php

namespace Database\Seeders\Demo;

use App\Enums\UpdatePolicy;
use App\Models\Image;
use App\Plans\PlanFeatures;
use App\Services\ContainerImages;

/**
 * The container images of the customers (docs/container-images.md). The Business plan and the
 * Agency plan permit them. Acme Ltd has a private image and a public image. Harbour Books, a
 * customer of the reseller, has one image.
 */
class ContainerImageSeeder extends AreaSeeder
{
    public function run(): void
    {
        foreach (['Business', 'Agency'] as $name) {
            $plan = $this->plan($name);
            $plan->update(['features' => PlanFeatures::merge([ContainerImages::FEATURE => true], $plan->features ?? [])]);
        }
        $add = fn (string $email, string $name, string $reference, string $tag, int $port, ?string $username = null, int $daysAgo = 10) => Image::create([
            'customer_id' => $this->customer($email)->id,
            'name' => $name,
            'family' => 'custom',
            'custom' => true,
            'reference' => $reference,
            'tag' => $tag,
            'digest' => 'sha256:'.hash('sha256', "{$reference}:{$tag}"),
            'policy' => UpdatePolicy::Manual,
            'container_port' => $port,
            'checked_at' => now()->subDays($daysAgo),
            'registry_username' => $username,
            'registry_password' => $username === null ? null : 'demo-registry-token',
        ]);
        $add('it@acme.example.com', 'Shop API', 'ghcr.io/acme/shop-api', '2.3.1', 3000, 'acme-robot', 3);
        $add('it@acme.example.com', 'Product docs', 'registry.gitlab.com/acme/docs', '2026-11', 8080, null, 12);
        $add('it@harbourbooks.example.net', 'Stock sync', 'ghcr.io/harbourbooks/stock-sync', '0.9.0', 8000, null, 20);
    }
}
