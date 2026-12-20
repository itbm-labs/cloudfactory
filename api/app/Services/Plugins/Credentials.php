<?php

namespace App\Services\Plugins;

use Illuminate\Validation\ValidationException;

/**
 * The credentials of an account at a provider that a plugin offers. The manifest gives the
 * fields of the provider (Manifest::CREDENTIAL). The panel keeps the values encrypted and never
 * gives a secret value back.
 */
class Credentials
{
    /**
     * Checks the credentials against the fields of the provider, and gives them with no empty
     * value. An empty secret field keeps the value of $current.
     *
     * @param  array<string, mixed>  $definition  The provider in the manifest.
     * @param  array<string, mixed>  $input
     * @param  array<string, string>  $current
     * @return array<string, string>
     *
     * @throws ValidationException
     */
    public static function fromInput(array $definition, #[\SensitiveParameter] array $input, #[\SensitiveParameter] array $current = []): array
    {
        $fields = collect($definition['credentials'])->keyBy('id');
        foreach (array_keys($input) as $key) {
            if (! $fields->has($key)) {
                throw ValidationException::withMessages(["credentials.{$key}" => "{$definition['name']} has no field \"{$key}\"."]);
            }
        }
        $out = [];
        foreach ($fields as $id => $field) {
            $value = trim((string) ($input[$id] ?? ''));
            if ($value === '' && $field['secret'] && isset($current[$id])) {
                $value = $current[$id];
            }
            if ($value === '' && ! $field['optional']) {
                throw ValidationException::withMessages(["credentials.{$id}" => "Enter the {$field['label']}."]);
            }
            if ($value !== '') {
                $out[$id] = $value;
            }
        }

        return $out;
    }
}
