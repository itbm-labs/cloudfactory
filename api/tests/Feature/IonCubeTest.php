<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\Role;
use App\Models\AgentJob;
use App\Models\Image;
use Tests\TestCase;

/** The ionCube loader: the plan extension "ioncube", only in the built-in Apache and PHP-FPM images. */
class IonCubeTest extends TestCase
{
    private function apache(array $attributes = []): Image
    {
        return $this->image($attributes + ['name' => 'Apache + PHP-FPM · PHP 8.4', 'family' => 'apache-php-fpm', 'reference' => 'ghcr.io/cloudfactory/apache-php8.4']);
    }

    public function test_only_the_built_in_apache_images_have_the_loader(): void
    {
        $this->assertTrue($this->apache()->hasIonCube());
        $this->assertFalse($this->image()->hasIonCube(), 'FrankenPHP');
        $this->assertFalse((new Image(['family' => 'apache-php-fpm', 'pack_id' => '01jbq3z5k8n6t4w2x9y7r5p3m1']))->hasIonCube(), 'An image of a pack');
        $this->assertFalse((new Image(['family' => 'apache-php-fpm', 'custom' => true]))->hasIonCube(), 'A custom image');
    }

    public function test_an_apache_website_turns_on_the_loader(): void
    {
        $customer = $this->customer($this->plan(['php_extensions' => ['opcache', 'intl', 'ioncube']]));
        $website = $this->website($customer, $this->server(), $this->apache());
        $this->actingWith($this->user(Role::Owner, $customer));

        $this->putJson("/api/v1/websites/{$website->id}/runtime", ['extensions' => ['opcache', 'ioncube']])->assertAccepted();
        $job = AgentJob::where('website_id', $website->id)->where('action', AgentAction::SetRuntime->value)->firstOrFail();
        $this->assertSame(['opcache', 'ioncube'], $job->payload['website']['extensions']);
    }

    public function test_a_frankenphp_website_cannot_turn_on_the_loader(): void
    {
        $customer = $this->customer($this->plan(['php_extensions' => ['opcache', 'ioncube']]));
        $website = $this->website($customer, $this->server(), $this->image());
        $this->actingWith($this->user(Role::Owner, $customer));

        $this->putJson("/api/v1/websites/{$website->id}/runtime", ['extensions' => ['opcache', 'ioncube']])
            ->assertJsonValidationErrors(['extensions' => 'The ionCube loader works only with the built-in Apache + PHP-FPM images, not with FrankenPHP or the images of packs. Change the runtime first.']);
        $this->assertSame(['opcache'], $website->fresh()->extensions);
    }

    public function test_a_website_with_the_loader_keeps_an_image_with_the_loader(): void
    {
        $customer = $this->customer($this->plan(['php_extensions' => ['opcache', 'ioncube']]));
        $website = $this->website($customer, $this->server(), $this->apache(), attributes: ['extensions' => ['opcache', 'ioncube']]);
        $franken = $this->image();
        $this->actingWith($this->user(Role::Owner, $customer));

        $this->putJson("/api/v1/websites/{$website->id}/runtime", ['imageId' => $franken->id])
            ->assertJsonValidationErrors(['imageId' => 'FrankenPHP · PHP 8.4 does not have the ionCube loader. Turn off the extension ioncube first.']);
        // With the extension off in the same request, the change is possible.
        $this->putJson("/api/v1/websites/{$website->id}/runtime", ['imageId' => $franken->id, 'extensions' => ['opcache']])->assertAccepted();
        $this->assertSame($franken->id, $website->fresh()->image_id);
    }
}
