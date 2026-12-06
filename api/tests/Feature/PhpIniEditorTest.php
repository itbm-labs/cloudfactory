<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AgentJob;
use App\Validation\InputRules;
use App\Validation\PhpIni;
use Tests\TestCase;

/** The php.ini editor of a website: the settings of the table phpIni of schema/input-rules.json. */
class PhpIniEditorTest extends TestCase
{
    public function test_each_user_can_list_the_settings(): void
    {
        $this->actingWith($this->user(Role::Owner, $this->customer()));

        $this->getJson('/api/v1/php-ini-settings')->assertOk()
            ->assertJsonCount(count(InputRules::PHP_INI), 'data')
            ->assertJsonPath('data.0.key', 'allow_url_fopen')
            ->assertJsonFragment(['key' => 'memory_limit', 'type' => 'size', 'min' => 16 * 1024 ** 2, 'memoryBound' => true]);
    }

    public function test_a_token_needs_the_scope_websites(): void
    {
        $this->actingWith($this->user(Role::Owner, $this->customer()), ['dns']);

        $this->getJson('/api/v1/php-ini-settings')->assertForbidden();
    }

    /** The answer has an error for each line that is not valid, so the web panel can show each. */
    public function test_the_answer_has_an_error_for_each_value(): void
    {
        $customer = $this->customer();
        $website = $this->website($customer, $this->server(), $this->image());
        $this->actingWith($this->user(Role::Owner, $customer));

        $this->putJson("/api/v1/websites/{$website->id}/runtime", ['phpIni' => [
            'memory_limit' => '8G', 'max_execution_time' => '60', 'display_errors' => 'yes', 'auto_prepend_file' => '/tmp/x.php',
        ]])->assertJsonValidationErrors([
            'phpIni.memory_limit' => 'The value is more than the memory limit of the website (2G).',
            'phpIni.display_errors' => 'Enter On or Off.',
            'phpIni.auto_prepend_file' => 'You cannot set auto_prepend_file.',
        ])->assertJsonMissingValidationErrors('phpIni.max_execution_time');
        $this->assertSame([], $website->fresh()->php_ini);
    }

    public function test_the_job_sends_the_new_values_to_the_agent(): void
    {
        $customer = $this->customer();
        $website = $this->website($customer, $this->server(), $this->image());
        $this->actingWith($this->user(Role::Owner, $customer));

        $response = $this->putJson("/api/v1/websites/{$website->id}/runtime", ['phpIni' => [
            'error_reporting' => 'E_ALL & ~E_DEPRECATED', 'opcache.validate_timestamps' => 'Off', 'session.gc_maxlifetime' => 7200, 'post_max_size' => '128M',
        ]])->assertAccepted()->assertJsonPath('job.action', 'SetRuntime');
        $this->assertSame('7200', $response->json('website.runtime.phpIni')['session.gc_maxlifetime']);
        $this->assertSame(['error_reporting' => 'E_ALL & ~E_DEPRECATED', 'opcache.validate_timestamps' => 'Off', 'session.gc_maxlifetime' => '7200', 'post_max_size' => '128M'], $website->fresh()->php_ini);
    }

    /** The values that the agent writes (IniSetting.Limit): a value over the memory limit gets the limit. */
    public function test_the_memory_limit_replaces_a_larger_value(): void
    {
        $gib = 1024 ** 3;
        $values = ['memory_limit' => '2G', 'opcache.memory_consumption' => '2048', 'upload_max_filesize' => '8G', 'realpath_cache_size' => '4M'];
        $this->assertSame(['memory_limit' => (string) $gib, 'opcache.memory_consumption' => '1024', 'upload_max_filesize' => '8G', 'realpath_cache_size' => '4M'], PhpIni::limited($values, $gib));
        $this->assertSame(['memory_limit' => '2G', 'opcache.memory_consumption' => '2048', 'upload_max_filesize' => '8G', 'realpath_cache_size' => '4M'], PhpIni::limited($values, 4 * $gib));
        $this->assertTrue(PhpIni::memoryChangesFile($values, 2 * $gib, $gib));
        $this->assertFalse(PhpIni::memoryChangesFile(['memory_limit' => '256M'], 2 * $gib, $gib));
    }

    /** A smaller plan gives a new php.ini file, with the memory limit in place of the larger value. */
    public function test_a_smaller_memory_limit_rewrites_the_php_ini_file(): void
    {
        $plan = $this->plan();
        $website = $this->website($this->customer($plan), $this->server(), $this->image(), attributes: ['php_ini' => ['memory_limit' => '2G']]);
        $small = $this->website($this->customer($plan), $this->server(), $this->image(), 'small.example', ['php_ini' => ['memory_limit' => '256M']]);
        $this->actingWith($this->user());

        $this->patchJson("/api/v1/plans/{$plan->id}", [
            'name' => 'Business', 'websites' => 10, 'mailboxes' => 10, 'databases' => 10, 'phpExtensions' => $plan->php_extensions,
            'limits' => ['memoryBytes' => 1024 ** 3] + $plan->limits,
        ])->assertOk();
        $this->assertSame(['SetLimits', 'SetRuntime'], AgentJob::where('website_id', $website->id)->orderBy('id')->pluck('action')->map->value->all());
        $this->assertSame('Apply the memory limit to php.ini', AgentJob::where('website_id', $website->id)->orderByDesc('id')->value('title'));
        $this->assertSame(['SetLimits'], AgentJob::where('website_id', $small->id)->pluck('action')->map->value->all());

        // The limits of one website.
        $this->patchJson("/api/v1/websites/{$website->id}", ['limits' => ['memoryBytes' => 2 * 1024 ** 3] + $plan->fresh()->limits])->assertOk();
        $this->assertSame(['SetLimits', 'SetRuntime', 'SetLimits', 'SetRuntime'], AgentJob::where('website_id', $website->id)->orderBy('id')->pluck('action')->map->value->all());
    }
}
