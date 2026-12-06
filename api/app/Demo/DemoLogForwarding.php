<?php

namespace App\Demo;

use App\Models\LogForwarder;
use App\Services\AgentCallException;

/**
 * The log forwarding of the demonstration agent (docs/log-forwarding.md). Each forwarder that
 * is on has a fixed state: some entries sent and a few dropped, and the last batch some seconds
 * ago. A test entry fails for an address that has "fail".
 */
final class DemoLogForwarding
{
    /** The methods of the agent that this class answers. */
    public const METHODS = ['GetLogForwarding', 'TestLogForwarder'];

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function call(string $method, array $payload): array
    {
        if ($method === 'TestLogForwarder') {
            $url = (string) ($payload['forwarder']['url'] ?? '');
            $host = (string) parse_url(str_replace('syslog+tls://', 'https://', $url), PHP_URL_HOST);

            return str_contains($url, 'fail') ? ['error' => "dial tcp: lookup {$host}: no such host"] : [];
        }
        $forwarders = LogForwarder::where('website_id', (string) ($payload['websiteId'] ?? ''))->where('enabled', true)->orderBy('created_at')->orderBy('id')->get();
        if ($forwarders->isEmpty() && ($payload['websiteId'] ?? '') === '') {
            throw new AgentCallException('invalid_argument', 'the ID "" is not valid');
        }

        // The agent gives each 64-bit number as text.
        return ['forwarders' => $forwarders->values()->map(fn (LogForwarder $f, int $i) => array_filter([
            'id' => $f->id,
            'sent' => (string) (18240 - 6100 * $i),
            'dropped' => (string) (12 * ($i + 1)),
            'lastSentAt' => now()->subSeconds(2 + 40 * $i)->toIso8601ZuluString(),
        ]))->all()];
    }
}
