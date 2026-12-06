<?php

namespace Tests\Unit;

use App\Http\Controllers\Api\DeployController;
use App\Models\GitSource;
use App\Models\Network;
use App\Models\Website;
use App\Services\Networks;
use App\Services\Stacks\References;
use App\Services\Stacks\StackFile;
use App\Services\Stacks\Stacks;
use App\Validation\InputRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The JSON Schema of the stack files (schema/stack.schema.json) helps editors. The panel checks
 * the files itself (App\Services\Stacks\StackFile). These tests keep the schema and the panel
 * the same.
 */
class StackSchemaTest extends TestCase
{
    private static function schema(): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/../../../schema/stack.schema.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    private static function rules(): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/../../../schema/input-rules.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /** A pattern of the PHP code with no delimiters. */
    private static function bare(string $pattern): string
    {
        return substr($pattern, 1, strrpos($pattern, '/') - 1);
    }

    /** Each node of the schema that has the key, with its path. */
    private static function nodes(array $node, string $key, string $path = ''): array
    {
        $found = array_key_exists($key, $node) ? [$path => $node] : [];
        foreach ($node as $name => $child) {
            if (is_array($child)) {
                $found += self::nodes($child, $key, "{$path}/{$name}");
            }
        }

        return $found;
    }

    public function test_the_schema_is_draft_2020_12(): void
    {
        $schema = self::schema();

        $this->assertSame('https://json-schema.org/draft/2020-12/schema', $schema['$schema']);
        $this->assertFalse($schema['additionalProperties']);
    }

    public function test_each_input_rule_of_the_schema_is_the_rule_of_the_panel_and_the_agent(): void
    {
        $input = self::rules();
        $nodes = self::nodes(self::schema(), 'x-input-rule');
        $this->assertNotEmpty($nodes);
        foreach ($nodes as $path => $node) {
            $name = $node['x-input-rule'];
            $this->assertArrayHasKey($name, $input['rules'], "{$path}: the input rule {$name} does not exist.");
            $rule = $input['rules'][$name];
            // A fragment can have a fragment in it.
            $pattern = $rule['pattern'];
            do {
                $before = $pattern;
                $pattern = preg_replace_callback('/\{([A-Za-z]+)\}/', fn (array $m) => $input['fragments'][$m[1]] ?? $m[0], $pattern);
            } while ($pattern !== $before);
            $this->assertSame($pattern, $node['pattern'], "{$path}: the pattern is not the pattern of the rule {$name}.");
            $this->assertSame($rule['maxLength'] ?? null, $node['maxLength'] ?? null, "{$path}: the maximum length is not the one of the rule {$name}.");
            $not = $node['not'] ?? null;
            $notPatterns = $not === null ? [] : (isset($not['anyOf']) ? array_column($not['anyOf'], 'pattern') : [$not['pattern']]);
            $this->assertSame($rule['not'] ?? [], $notPatterns, "{$path}: the forbidden patterns are not the ones of the rule {$name}.");
        }
    }

    public function test_the_lists_and_the_limits_are_the_ones_of_the_panel(): void
    {
        $schema = self::schema();
        $website = $schema['$defs']['website']['properties'];
        $git = $website['git']['properties'];

        $this->assertSame(Website::KINDS, $website['kind']['enum']);
        $this->assertSame(GitSource::TRIGGERS, $git['trigger']['enum']);
        $this->assertSame(Stacks::MAX_WEBSITES, $schema['properties']['websites']['maxProperties']);
        $this->assertSame(Stacks::MAX_DATABASE_SERVERS, $schema['properties']['databaseServers']['maxProperties']);
        $this->assertSame(InputRules::MAX_ENVIRONMENT_VARIABLES, $website['environment']['maxProperties']);
        $this->assertSame(InputRules::MAX_BUILD_COMMANDS, $git['buildCommands']['maxItems']);
        $this->assertSame(DeployController::MAX_CHECK_MINUTES, $git['checkMinutes']['maximum']);
        $this->assertSame(Stacks::MAX_CHECK_MINUTES, $git['checkMinutes']['maximum']);
        $this->assertSame(self::bare(Stacks::MEMBER_NAME), $schema['$defs']['memberName']['pattern']);
        $this->assertSame(Networks::RESERVED, $schema['$defs']['databaseServerName']['allOf'][1]['not']['enum']);
        $this->assertSame(self::bare(Network::NAME), $schema['$defs']['networkName']['pattern']);
        $this->assertSame(self::bare(Stacks::NETWORK_NAME), $schema['$defs']['networkName']['pattern']);
        $this->assertSame(self::bare(StackFile::FAMILY), $website['runtime']['properties']['family']['pattern']);
    }

    /**
     * The file comes from the raw body, so no middleware trims a name. In PCRE, "$" also
     * matches before a final line feed: the patterns of the names need /D.
     */
    public function test_the_patterns_of_the_names_refuse_a_final_line_feed(): void
    {
        foreach ([Stacks::MEMBER_NAME => 'shop-db', Stacks::NETWORK_NAME => 'shop', StackFile::FAMILY => 'node'] as $pattern => $name) {
            $this->assertSame(1, preg_match($pattern, $name), $pattern);
            $this->assertSame(0, preg_match($pattern, "{$name}\n"), $pattern);
        }
    }

    public static function references(): array
    {
        return [
            'host' => ['${db.host}', [['name' => 'db', 'field' => 'host']], null],
            'port of a name with a digit' => ['${db-1.port}', [['name' => 'db-1', 'field' => 'port']], null],
            'two references' => ['mysql://u@${db.host}:${db.port}/x', [['name' => 'db', 'field' => 'host'], ['name' => 'db', 'field' => 'port']], null],
            'text ${' => ['$${db.host}', [], null],
            'a dollar and a digit' => ['costs $5', [], null],
            'no end' => ['${', [], References::SYNTAX],
            'a shell variable' => ['${HOME}', [], References::SYNTAX],
            'a different field' => ['${db.password}', [], References::FIELD],
            'upper case' => ['${DB.host}', [], References::SYNTAX],
            'no closing brace' => ['${db.host', [], References::SYNTAX],
        ];
    }

    #[DataProvider('references')]
    public function test_the_references_of_a_value(string $value, array $refs, ?string $error): void
    {
        $this->assertSame(['refs' => $refs, 'error' => $error], References::scan($value));
    }

    public function test_a_reference_becomes_the_host_or_the_port_and_double_dollar_becomes_text(): void
    {
        $targets = ['db' => ['host' => 'db.internal', 'port' => '3306']];

        $this->assertSame('mysql://u@db.internal:3306/x and ${db.host} for $5', References::resolve('mysql://u@${db.host}:${db.port}/x and $${db.host} for $5', $targets));
    }
}
