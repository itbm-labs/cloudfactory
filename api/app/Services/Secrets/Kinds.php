<?php

namespace App\Services\Secrets;

use App\Models\SecretAccount;
use Illuminate\Validation\ValidationException;

/**
 * The fields of each kind of secret manager (docs/secret-managers.md): the credentials, which
 * are secret, and the settings, which are not. The web panel makes its form from this list,
 * and the API checks the values with it.
 */
class Kinds
{
    /** A credential: printable ASCII characters with no space, as in an HTTP header. */
    private const CREDENTIAL = '/^[\x21-\x7e]{1,4096}$/';

    /** The name of a mount of Vault: one segment of a path. */
    private const MOUNT = '/^[A-Za-z0-9_-][A-Za-z0-9_.-]{0,99}$/';

    /**
     * The kinds, with their fields.
     *
     * @return list<array<string, mixed>>
     */
    public static function all(): array
    {
        return [
            [
                'id' => SecretAccount::DOPPLER,
                'name' => SecretAccount::KIND_NAMES[SecretAccount::DOPPLER],
                // The panel connects only to the Doppler API.
                'address' => Doppler::API,
                'fixedAddress' => true,
                'credentials' => [
                    ['id' => 'token', 'label' => 'Service token or service account token', 'secret' => true, 'optional' => false],
                ],
                'settings' => [],
                'path' => 'PROJECT/CONFIG, for example shop/prd. Nothing: the project and the config of a service token.',
                'key' => 'The name of the secret, for example DATABASE_PASSWORD.',
            ],
            [
                'id' => SecretAccount::INFISICAL,
                'name' => SecretAccount::KIND_NAMES[SecretAccount::INFISICAL],
                'address' => Infisical::CLOUD,
                'fixedAddress' => false,
                'credentials' => [
                    ['id' => 'clientId', 'label' => 'Client ID of the machine identity', 'secret' => false, 'optional' => false],
                    ['id' => 'clientSecret', 'label' => 'Client secret of the machine identity', 'secret' => true, 'optional' => false],
                ],
                'settings' => [
                    ['id' => 'projectId', 'label' => 'Project ID', 'optional' => false, 'pattern' => '^[A-Za-z0-9-]{1,64}$'],
                    ['id' => 'environment', 'label' => 'Environment slug, for example prod', 'optional' => false, 'pattern' => '^[A-Za-z0-9_-]{1,64}$'],
                ],
                'path' => 'The folder of the secret, for example / or /shop.',
                'key' => 'The name of the secret, for example DATABASE_PASSWORD.',
            ],
            [
                'id' => SecretAccount::VAULT,
                'name' => SecretAccount::KIND_NAMES[SecretAccount::VAULT],
                'address' => '',
                'fixedAddress' => false,
                'credentials' => [
                    ['id' => 'token', 'label' => 'Token (for the sign-in "token")', 'secret' => true, 'optional' => true],
                    ['id' => 'roleId', 'label' => 'Role ID (for the sign-in "approle")', 'secret' => false, 'optional' => true],
                    ['id' => 'secretId', 'label' => 'Secret ID (for the sign-in "approle")', 'secret' => true, 'optional' => true],
                ],
                'settings' => [
                    ['id' => 'auth', 'label' => 'Sign-in', 'optional' => false, 'options' => ['token', 'approle'], 'default' => 'token'],
                    ['id' => 'mount', 'label' => 'Mount of the KV secrets engine (version 2)', 'optional' => false, 'pattern' => trim(self::MOUNT, '/'), 'default' => 'secret'],
                    ['id' => 'authMount', 'label' => 'Mount of the AppRole sign-in', 'optional' => false, 'pattern' => trim(self::MOUNT, '/'), 'default' => 'approle'],
                    ['id' => 'namespace', 'label' => 'Namespace (Vault Enterprise and HCP Vault)', 'optional' => true, 'pattern' => '^[A-Za-z0-9_-][A-Za-z0-9_.\/-]{0,199}$'],
                ],
                'path' => 'The path of the secret under the mount, for example shop/production.',
                'key' => 'The key in the secret, for example password.',
            ],
        ];
    }

    /**
     * The kind with an ID, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function get(string $kind): ?array
    {
        foreach (self::all() as $definition) {
            if ($definition['id'] === $kind) {
                return $definition;
            }
        }

        return null;
    }

    /**
     * The settings of an account: each field gets its value, its current value or its default.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, string>  $current
     * @return array<string, string>
     *
     * @throws ValidationException
     */
    public static function settings(array $definition, array $input, array $current = []): array
    {
        $fields = collect($definition['settings'])->keyBy('id');
        foreach (array_keys($input) as $key) {
            if (! $fields->has($key)) {
                throw ValidationException::withMessages(["settings.{$key}" => "{$definition['name']} has no setting \"{$key}\"."]);
            }
        }
        $out = [];
        foreach ($fields as $id => $field) {
            $value = array_key_exists($id, $input) ? trim((string) $input[$id]) : (string) ($current[$id] ?? '');
            if ($value === '') {
                $value = (string) ($field['default'] ?? '');
            }
            if ($value === '') {
                if (! $field['optional']) {
                    throw ValidationException::withMessages(["settings.{$id}" => "Enter the {$field['label']}."]);
                }

                continue;
            }
            $valid = isset($field['options']) ? in_array($value, $field['options'], true) : preg_match('/'.$field['pattern'].'/', $value) === 1;
            if (! $valid) {
                throw ValidationException::withMessages(["settings.{$id}" => "The {$field['label']} is not valid."]);
            }
            $out[$id] = $value;
        }

        return $out;
    }

    /**
     * The credentials of an account. An empty field keeps its current value.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, string>  $current
     * @param  array<string, string>  $settings
     * @return array<string, string>
     *
     * @throws ValidationException
     */
    public static function credentials(array $definition, array $input, array $current, array $settings): array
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
            if ($value === '') {
                $value = (string) ($current[$id] ?? '');
            }
            if ($value === '') {
                continue;
            }
            if (preg_match(self::CREDENTIAL, $value) !== 1) {
                throw ValidationException::withMessages(["credentials.{$id}" => "The {$field['label']} is not valid. It has printable characters and no spaces."]);
            }
            $out[$id] = $value;
        }
        $required = match (true) {
            $definition['id'] !== SecretAccount::VAULT => $fields->where('optional', false)->keys()->all(),
            ($settings['auth'] ?? 'token') === 'approle' => ['roleId', 'secretId'],
            default => ['token'],
        };
        foreach ($required as $id) {
            if (! isset($out[$id])) {
                throw ValidationException::withMessages(["credentials.{$id}" => "Enter the {$fields[$id]['label']}."]);
            }
        }

        // Vault keeps only the credentials of its sign-in.
        return $definition['id'] === SecretAccount::VAULT ? array_intersect_key($out, array_flip($required)) : $out;
    }
}
