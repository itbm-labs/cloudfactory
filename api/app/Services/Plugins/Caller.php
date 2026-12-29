<?php

namespace App\Services\Plugins;

use App\Models\Plugin;
use App\Models\Setting;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Sends one signed request from the panel to a plugin: an event, a before hook or an action.
 * The body is JSON. "Cloudfactory-Signature" has an HMAC of the body with the webhook secret of
 * the plugin. The panel resolves the host name one time, refuses the blocked addresses
 * (Outbound::refused), connects to the address that it checked, and does not follow a redirect.
 */
class Caller
{
    public function __construct(private Outbound $outbound) {}

    /** The largest answer of a plugin that the panel reads. */
    public const MAX_ANSWER_BYTES = 262144;

    /**
     * The error is null when the plugin answered 2xx. "sent" is false when the panel sent no
     * request, because the host name has no address or the panel refuses the address.
     *
     * @param  array<string, mixed>  $payload
     * @return array{status: ?int, response: ?Response, error: ?string, sent: bool}
     */
    public function post(Plugin $plugin, string $url, string $event, string $id, array $payload, int $timeout): array
    {
        $developerMode = (bool) Setting::get('plugins.developer_mode', false) || $this->outbound->permitsLoopback();
        $parts = parse_url($url);
        $host = trim($parts['host'] ?? '', '[]');
        $port = $parts['port'] ?? (($parts['scheme'] ?? '') === 'http' ? 80 : 443);
        $addresses = $this->outbound->addresses($host);
        if ($addresses === []) {
            return ['status' => null, 'response' => null, 'error' => "The host name {$host} has no address.", 'sent' => false];
        }
        foreach ($addresses as $ip) {
            if ($reason = Outbound::refused($ip, $developerMode)) {
                return ['status' => null, 'response' => null, 'error' => "The panel does not connect to {$ip}: the address {$reason}.", 'sent' => false];
            }
        }
        $ip = $addresses[0];
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES);
        $time = now()->getTimestamp();
        try {
            $response = Http::withOptions([
                'allow_redirects' => false,
                // Adversarial review, finding A7-04: a very large answer stops here.
                'progress' => function ($total, $now) {
                    if ($now > self::MAX_ANSWER_BYTES) {
                        throw new RuntimeException('the answer is larger than '.intdiv(self::MAX_ANSWER_BYTES, 1024).' KB');
                    }
                },
                ...(! filter_var($host, FILTER_VALIDATE_IP)
                    ? ['curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:".(str_contains($ip, ':') ? "[{$ip}]" : $ip)]]]
                    : []),
            ])->timeout($timeout)->connectTimeout(min(5, $timeout))
                ->withHeaders([
                    'User-Agent' => 'Cloudfactory-Plugins/1',
                    'Cloudfactory-Event' => $event,
                    'Cloudfactory-Delivery' => $id,
                    'Cloudfactory-Signature' => Events::signature($plugin->webhook_secret, $time, $body),
                ])
                ->withBody($body, 'application/json')
                ->post($url);
        } catch (Throwable $e) {
            return ['status' => null, 'response' => null, 'error' => 'No connection: '.$e->getMessage(), 'sent' => true];
        }
        if ($response->successful()) {
            return ['status' => $response->status(), 'response' => $response, 'error' => null, 'sent' => true];
        }

        return ['status' => $response->status(), 'response' => $response, 'error' => "The plugin answered with HTTP status {$response->status()}.", 'sent' => true];
    }
}
