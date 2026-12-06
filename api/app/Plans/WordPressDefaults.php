<?php

namespace App\Plans;

use App\Models\Plan;
use App\Validation\Input;
use App\Validation\InputRules;

/**
 * The plugins and the theme from WordPress.org that each new WordPress site of a plan gets
 * (docs/wordpress.md#defaults-of-a-plan). The agent installs and activates the plugins after
 * WordPress, before the plugins of the install request. It installs and activates the theme
 * after all plugins. A plugin or a theme that does not install does not stop the install.
 *
 * The column "wordpress_defaults" of the plan has {"plugins": [...], "theme": "..."}, or null
 * for none. A request replaces the whole object.
 */
final class WordPressDefaults
{
    /** @return array<string, list<mixed>> The rules of the field "wordpressDefaults" of a plan. */
    public static function rules(): array
    {
        return [
            'wordpressDefaults' => ['sometimes', 'array:plugins,theme'],
            'wordpressDefaults.plugins' => ['sometimes', 'array', 'list', 'max:'.InputRules::MAX_WORDPRESS_DEFAULTS],
            'wordpressDefaults.plugins.*' => ['string', 'distinct', Input::rule('wordpressSlug')],
            'wordpressDefaults.theme' => ['sometimes', 'nullable', 'string', Input::rule('wordpressSlug')],
        ];
    }

    /**
     * The value of the column from the validated request, or nothing when the request has no
     * "wordpressDefaults".
     *
     * @param  array<string, mixed>  $data
     * @return array{wordpress_defaults?: array{plugins: list<string>, theme: string|null}|null}
     */
    public static function fromRequest(array $data): array
    {
        if (! array_key_exists('wordpressDefaults', $data)) {
            return [];
        }
        $plugins = array_values((array) ($data['wordpressDefaults']['plugins'] ?? []));
        $theme = $data['wordpressDefaults']['theme'] ?? null;

        return ['wordpress_defaults' => $plugins === [] && $theme === null ? null : ['plugins' => $plugins, 'theme' => $theme]];
    }

    /**
     * The defaults of a plan. A website with no plan has none.
     *
     * @return array{plugins: list<string>, theme: string|null}
     */
    public static function of(?Plan $plan): array
    {
        $value = (array) ($plan?->wordpress_defaults ?? []);

        return [
            'plugins' => array_values(array_filter((array) ($value['plugins'] ?? []), 'is_string')),
            'theme' => is_string($value['theme'] ?? null) ? $value['theme'] : null,
        ];
    }
}
