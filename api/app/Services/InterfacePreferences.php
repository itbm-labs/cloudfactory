<?php

namespace App\Services;

use App\Models\User;

/**
 * The theme and the language of the web panel (docs/interface.md).
 *
 * - Each user can choose a theme and a language. A null value means the default of the brand.
 * - The brand of the user gives the defaults (Branding). The administrator sets them in the
 *   default brand, and a reseller sets them in its own brand.
 * - A brand with no language uses the language of the browser, when the panel has it.
 */
class InterfacePreferences
{
    /** The themes. "system" uses the setting of the device: light or dark. */
    public const THEMES = ['system', 'light', 'dark'];

    /** The theme of a brand that does not set a theme. */
    public const DEFAULT_THEME = 'system';

    /** The languages of the web panel, as language tags (BCP 47). */
    public const LOCALES = [
        'de',
        'en',
    ];

    /**
     * The choices of the user. A null value means the default of the brand.
     *
     * @return array{theme: ?string, locale: ?string}
     */
    public static function of(User $user): array
    {
        return ['theme' => $user->theme, 'locale' => $user->locale];
    }

    /**
     * The validation rules of the theme and the language. $prefix is the name of the field that
     * holds them, for example "branding.". A null value removes the choice.
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(string $prefix = ''): array
    {
        return [
            $prefix.'theme' => ['sometimes', 'nullable', 'string', self::oneOf(self::THEMES, 'Select system, light or dark.')],
            $prefix.'locale' => ['sometimes', 'nullable', 'string', self::oneOf(self::LOCALES, 'Select a language of the panel: '.implode(', ', self::LOCALES).'.')],
        ];
    }

    /** A rule that accepts only a value of the list, with a message that tells the user what to do. */
    private static function oneOf(array $values, string $message): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($values, $message) {
            if (! in_array($value, $values, true)) {
                $fail($message);
            }
        };
    }
}
