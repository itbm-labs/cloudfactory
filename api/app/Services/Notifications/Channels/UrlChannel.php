<?php

namespace App\Services\Notifications\Channels;

use Illuminate\Validation\ValidationException;

/**
 * A type of channel that posts to one HTTPS address that the owner gives. Each type checks the
 * host and the path of the address.
 */
abstract class UrlChannel implements Channel
{
    public const MAX_URL = 2048;

    /**
     * The reason that the address is not an address of the type, or null.
     *
     * @param  array{host: string, port: ?int, path: string, query: string}  $url
     */
    abstract protected function refusal(array $url): ?string;

    public function config(array $input, ?array $current): array
    {
        if (! array_key_exists('url', $input) && $current !== null) {
            return $current;
        }
        $url = trim((string) ($input['url'] ?? ''));
        $parts = self::parse($url);
        $reason = is_string($parts) ? $parts : $this->refusal($parts);
        if ($reason !== null) {
            throw ValidationException::withMessages(['url' => $reason]);
        }

        return ['url' => $url] + ($current ?? []);
    }

    public function target(array $config): string
    {
        $parts = self::parse((string) ($config['url'] ?? ''));
        if (is_string($parts)) {
            return '';
        }
        $hint = $this->hint($parts);

        return $parts['host'].($parts['port'] !== null && $parts['port'] !== 443 ? ":{$parts['port']}" : '').($hint !== '' ? "/…/{$hint}" : '');
    }

    public function reason(int $status, string $body): ?string
    {
        return null;
    }

    /**
     * The last characters of the address, so that people can tell two channels apart.
     *
     * @param  array{host: string, port: ?int, path: string, query: string}  $url
     */
    protected function hint(array $url): string
    {
        $path = trim($url['path'], '/');

        return strlen($path) > 8 ? substr($path, -4) : '';
    }

    /**
     * The parts of an HTTPS address, or the reason that it is not one.
     *
     * @return array{host: string, port: ?int, path: string, query: string}|string
     */
    public static function parse(string $url): array|string
    {
        if ($url === '' || strlen($url) > self::MAX_URL || preg_match('/[\s\x00-\x1f\x7f]/', $url)) {
            return Texts::NOT_HTTPS;
        }
        $parts = parse_url($url);
        if ($parts === false || strtolower($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === '') {
            return Texts::NOT_HTTPS;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return Texts::NO_USER_INFO;
        }

        return [
            'host' => strtolower(trim($parts['host'], '[]')),
            'port' => isset($parts['port']) ? (int) $parts['port'] : null,
            'path' => $parts['path'] ?? '',
            'query' => $parts['query'] ?? '',
        ];
    }

    /** True when the host is one of the names, or a sub-domain of a name that starts with ".". */
    protected static function hostIn(string $host, array $names): bool
    {
        foreach ($names as $name) {
            if ($host === $name || (str_starts_with($name, '.') && str_ends_with($host, $name) && strlen($host) > strlen($name))) {
                return true;
            }
        }

        return false;
    }

    /** A JSON answer as an array, or an empty array. */
    protected static function json(string $body): array
    {
        $data = json_decode($body, true);

        return is_array($data) ? $data : [];
    }
}
