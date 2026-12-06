<?php

namespace App\Services\Notifications\Channels;

use App\Services\Notifications\SmtpHost;
use App\Services\Plugins\Events;
use Illuminate\Support\Str;

/**
 * A generic webhook: a POST with a JSON body to an HTTPS address of the customer. The header
 * "Cloudfactory-Signature" has the HMAC of the body with the secret of the channel, in the form
 * of the plugin webhooks (Events::signature): "t=<Unix time>,v1=<HMAC-SHA256 of "<t>.<body>">".
 *
 *     {"event": "job.failed", "subject": "...", "body": "...", "values": {...},
 *      "sentAt": "2026-11-29T10:00:00+00:00", "channel": {"id": "...", "name": "..."}}
 */
class Webhook extends UrlChannel
{
    public const USER_AGENT = 'Cloudfactory-Notifications/1';

    /** The signing secret has as many random characters as the secret of a plugin. */
    public static function newSecret(): string
    {
        return Str::random(40);
    }

    public function config(array $input, ?array $current): array
    {
        $config = parent::config($input, $current);

        return $config + ['secret' => self::newSecret()];
    }

    protected function refusal(array $url): ?string
    {
        $host = $url['host'];
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return SmtpHost::isPublic($host) ? null : Texts::NOT_PUBLIC_HOST;
        }
        if (! preg_match(SmtpHost::HOST, $host) || ! str_contains($host, '.') || preg_match('/(^|\.)(localhost|local|localdomain|internal|lan|intranet|corp|home|home\.arpa)$/', $host)) {
            return Texts::NOT_PUBLIC_HOST;
        }

        return null;
    }

    public function request(array $config, Message $message): ChannelRequest
    {
        $payload = [
            'event' => $message->event,
            'subject' => $message->title,
            'body' => $message->body,
            'values' => (object) $message->values,
            'sentAt' => $message->sentAt->toIso8601String(),
            'channel' => ['id' => $message->channelId, 'name' => $message->channelName],
        ];
        $body = (new ChannelRequest($config['url'], $payload))->body();

        return new ChannelRequest($config['url'], $payload, [
            'User-Agent' => self::USER_AGENT,
            'Cloudfactory-Event' => $message->event,
            'Cloudfactory-Delivery' => $message->deliveryId,
            'Cloudfactory-Signature' => Events::signature((string) ($config['secret'] ?? ''), $message->sentAt->getTimestamp(), $body),
        ]);
    }
}
