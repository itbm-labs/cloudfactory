<?php

namespace Tests\Unit;

use App\Validation\InputRules;
use App\Validation\PhpIni;
use PHPUnit\Framework\TestCase;

/**
 * The panel and the agent accept the same php.ini values. The two have the table phpIni from
 * schema/input-rules.json, and the two run the examples in the section phpIni of
 * schema/input-vectors.json (the agent: agent/internal/validate/phpini_test.go).
 */
class PhpIniTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function vectors(): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/../../../schema/input-vectors.json'), true, flags: JSON_THROW_ON_ERROR)['phpIni'];
    }

    public function test_the_panel_and_the_agent_use_the_same_examples(): void
    {
        $vectors = self::vectors();
        $memory = $vectors['memoryBytes'];
        $this->assertSame([], array_diff(array_keys($vectors['settings']), array_keys(InputRules::PHP_INI)), 'The examples have a setting that is not in the table.');
        foreach (InputRules::PHP_INI as $key => $setting) {
            $examples = $vectors['settings'][$key] ?? [];
            $this->assertNotEmpty($examples['valid'] ?? [], "The setting {$key} must have valid examples.");
            $this->assertNotEmpty($examples['invalid'] ?? [], "The setting {$key} must have invalid examples.");
            $this->assertSame($setting['memoryBound'] ?? false, ($examples['overMemory'] ?? []) !== [], "{$key}: a setting with memoryBound, and only such a setting, has examples in overMemory.");
            foreach ([$setting['example'], ...$examples['valid']] as $value) {
                $this->assertNull(PhpIni::check($key, $value, $memory), "{$key}: the panel refuses the valid example ".json_encode($value));
            }
            foreach ([...$examples['invalid'], ...($examples['overMemory'] ?? [])] as $value) {
                $this->assertNotNull(PhpIni::check($key, $value, $memory), "{$key}: the panel accepts the invalid example ".json_encode($value));
            }
        }
        foreach ($vectors['unknown'] as $key) {
            $this->assertSame("You cannot set {$key}.", PhpIni::check($key, '1', $memory));
        }
    }

    public function test_the_settings_and_the_examples_are_in_alphabetical_order(): void
    {
        $rules = json_decode((string) file_get_contents(__DIR__.'/../../../schema/input-rules.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach (['input-rules.json phpIni' => $rules['phpIni'], 'input-vectors.json phpIni' => self::vectors()['settings']] as $name => $section) {
            $keys = array_keys($section);
            $sorted = $keys;
            sort($sorted, SORT_STRING);
            $this->assertSame($sorted, $keys, "Put the keys of {$name} in alphabetical order.");
        }
    }

    public function test_each_message_tells_the_user_what_to_type(): void
    {
        $gib = 1024 ** 3;
        $this->assertSame('The value is more than the memory limit of the website (1G).', PhpIni::check('memory_limit', '2G', $gib));
        $this->assertSame('The value must be 16M or more.', PhpIni::check('memory_limit', '8M', $gib));
        $this->assertSame('Enter a size, for example 256M.', PhpIni::check('memory_limit', '-1', $gib));
        $this->assertSame('The value must be 16G or less.', PhpIni::check('upload_max_filesize', '17G', $gib));
        $this->assertSame('Enter a number of seconds from 1 to 3600.', PhpIni::check('max_execution_time', '0', $gib));
        $this->assertSame('Enter a number of megabytes from 8 to 1024.', PhpIni::check('opcache.memory_consumption', '2048', $gib));
        $this->assertSame('Enter a number from 100 to 100000.', PhpIni::check('max_input_vars', '1', $gib));
        $this->assertSame('Enter On or Off.', PhpIni::check('display_errors', 'yes', $gib));
        $this->assertSame('Enter a time zone, for example Europe/London.', PhpIni::check('date.timezone', 'Mars/Olympus', $gib));
        $this->assertStringStartsWith('Enter one of these values: E_ALL, ', (string) PhpIni::check('error_reporting', 'E_STRICT', $gib));
        $this->assertSame('Enter a value.', PhpIni::check('memory_limit', ['256M'], $gib));
        // A number from JSON is a valid value.
        $this->assertNull(PhpIni::check('max_execution_time', 60, $gib));
    }

    public function test_the_settings_for_the_web_panel(): void
    {
        $settings = collect(PhpIni::settings())->keyBy('key');
        $this->assertSame(array_keys(InputRules::PHP_INI), $settings->keys()->all());
        $this->assertSame(['key' => 'memory_limit', 'type' => 'size', 'description' => 'The largest quantity of memory that one script can use.', 'example' => '256M', 'min' => 16777216, 'max' => 1099511627776, 'unit' => null, 'values' => null, 'memoryBound' => true], $settings['memory_limit']);
        $this->assertSame(['On', 'Off'], $settings['display_errors']['values']);
    }
}
