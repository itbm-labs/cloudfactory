<?php

namespace App\Services\Notifications\Channels;

use App\Services\Notifications\SmtpHost;
use App\Services\Plugins\Outbound;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The strict outbound mode, for the addresses that owners and resellers give (the chat and
 * webhook channels). The panel must never connect to its own network for them:
 *
 * - The panel resolves the host one time (Outbound::addresses), and refuses the request when an
 *   address is not public: private, loopback, link-local (with the service address 169.254.77.1
 *   and the metadata service of a cloud), shared (CGNAT, 100.64.0.0/10), unique local
 *   (fc00::/7), multicast, reserved, and an IPv4 address in an IPv6 form (SmtpHost::isPublic).
 * - It connects only to the addresses that it checked (CURLOPT_RESOLVE), so a DNS answer that
 *   changes after the check has no effect.
 * - It uses HTTPS only, does not follow a redirect, stops after 10 seconds, and reads 16 KB of
 *   the answer at most.
 *
 * The errors are texts for people. They have the host name, but never the path of the address,
 * a token, or the address that a host name resolves to.
 */
class StrictOutbound
{
    public const TIMEOUT = 10;

    public const CONNECT_TIMEOUT = 5;

    public const MAX_ANSWER_BYTES = 16384;

    public function __construct(private Outbound $outbound) {}

    /** True when the panel can connect to the address in the strict mode. */
    public static function permits(string $ip): bool
    {
        return SmtpHost::isPublic($ip) && Outbound::refused($ip, false) === null;
    }

    /**
     * The checked addresses of a host, IPv4 first.
     *
     * @return list<string>
     *
     * @throws ChannelFailed when the host has no address, or an address that is not public
     */
    public function addresses(string $host): array
    {
        $host = strtolower(trim($host, '[]'));
        $addresses = $host === '' ? [] : $this->outbound->addresses($host);
        if ($addresses === []) {
            throw new ChannelFailed(Texts::unknownHost($host));
        }
        foreach ($addresses as $ip) {
            if (! self::permits($ip)) {
                throw new ChannelFailed(Texts::notPublic($host));
            }
        }
        usort($addresses, fn (string $a, string $b) => str_contains($a, ':') <=> str_contains($b, ':'));

        return array_slice($addresses, 0, 4);
    }

    /**
     * Sends a POST request with a JSON body.
     *
     * @param  array<string, string>  $headers
     * @return array{status: int, body: string}
     *
     * @throws ChannelFailed when the panel does not connect, or the request does not complete
     */
    public function post(string $url, string $body, array $headers): array
    {
        $parts = UrlChannel::parse($url);
        if (is_string($parts)) {
            throw new ChannelFailed($parts);
        }
        $host = $parts['host'];
        $port = $parts['port'] ?? 443;
        $addresses = $this->addresses($host);
        $pinned = implode(',', array_map(fn (string $ip) => str_contains($ip, ':') ? "[{$ip}]" : $ip, $addresses));
        $curl = [CURLOPT_PROTOCOLS => CURLPROTO_HTTPS];
        if (! filter_var($host, FILTER_VALIDATE_IP)) {
            $curl[CURLOPT_RESOLVE] = ["{$host}:{$port}:{$pinned}"];
        }
        try {
            $response = Http::withOptions([
                'allow_redirects' => false,
                'http_errors' => false,
                'curl' => $curl,
                'sink' => self::sink(),
            ])->timeout(self::TIMEOUT)->connectTimeout(self::CONNECT_TIMEOUT)
                ->withHeaders($headers + ['User-Agent' => Webhook::USER_AGENT])
                ->withBody($body, 'application/json')
                ->post($url);
        } catch (Throwable $e) {
            // The message of the exception has the full address, so it goes nowhere.
            throw new ChannelFailed(self::describe($e, $host));
        }

        return ['status' => $response->status(), 'body' => substr($response->body(), 0, self::MAX_ANSWER_BYTES)];
    }

    /** The reason of a request with no answer, for people. */
    public static function describe(Throwable $e, string $host): string
    {
        if (! preg_match('/cURL error (\d+)/', $e->getMessage(), $m)) {
            return Texts::NO_ANSWER;
        }

        return match ((int) $m[1]) {
            6 => Texts::unknownHost($host),
            7 => Texts::REFUSED,
            28 => Texts::TIMEOUT,
            52 => Texts::CLOSED,
            35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91 => Texts::TLS,
            default => Texts::NO_ANSWER,
        };
    }

    /** A stream that keeps the first MAX_ANSWER_BYTES of the answer, and discards the rest. */
    private static function sink(): FnStream
    {
        $buffer = Utils::streamFor(fopen('php://temp', 'w+b'));

        return FnStream::decorate($buffer, [
            'write' => function (string $data) use ($buffer): int {
                $room = self::MAX_ANSWER_BYTES - (int) $buffer->getSize();
                if ($room > 0) {
                    $buffer->write(substr($data, 0, $room));
                }

                return strlen($data);
            },
        ]);
    }
}
