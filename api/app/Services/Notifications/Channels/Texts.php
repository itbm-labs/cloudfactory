<?php

namespace App\Services\Notifications\Channels;

use App\Models\NotificationChannel;

/**
 * The texts of the chat and webhook channels that people read: the names of the types, the
 * errors, the checks of the settings and the test message. They are in one place so that a
 * translation can replace them.
 */
class Texts
{
    /** @var array<string, string> */
    public const LABELS = [
        'discord' => 'Discord',
        'slack' => 'Slack',
        'teams' => 'Microsoft Teams',
        'telegram' => 'Telegram',
        'webhook' => 'Webhook',
    ];

    public static function label(string $type): string
    {
        return self::LABELS[$type] ?? $type;
    }

    public static function answered(string $type, int $status, ?string $reason = null): string
    {
        return self::label($type)." answered with HTTP status {$status}.".($reason !== null && $reason !== '' ? " {$reason}" : '');
    }

    /** A short text from the answer of the service, for example "The answer is "no_service"." */
    public static function said(string $text): string
    {
        return "The answer is \"{$text}\".";
    }

    public static function noConnection(string $type, string $reason): string
    {
        return 'The panel could not connect to '.self::label($type).". {$reason}";
    }

    public static function failed(string $type): string
    {
        return 'The panel could not send the message to '.self::label($type).'.';
    }

    public const CHANNEL_OFF = 'The channel is off, or it was removed.';

    public const PAUSED = 'The panel stopped the messages to this channel after '.NotificationChannel::MAX_FAILURES.' failed messages in a row. Correct the channel, then send a test message.';

    public const NOT_SENT = 'The panel could not send the message.';

    public const NOT_HTTPS = 'Use an https:// address.';

    public const NO_USER_INFO = 'The address must not have a user name or a password.';

    public const NOT_PUBLIC_HOST = 'Use a public host name. The panel does not send messages to a local or private host.';

    public static function wrongHost(string $type, string $example): string
    {
        return 'This is not an address of '.self::label($type).". It starts with {$example}.";
    }

    public const TEAMS_RETIRED = 'Microsoft retired the Office 365 connectors. Make a Workflows webhook in Teams, with the template "Send webhook alerts to a channel".';

    public const BOT_TOKEN = 'Give the token that BotFather gave you, for example 123456789:AAH….';

    public const CHAT_ID = 'Give the chat ID, for example -1001234567890, or the name of a public channel, for example @status.';

    public const NO_ADDRESS = 'The host name has no address.';

    /** The text does not have the address, so that it does not show the addresses of a private network. */
    public static function notPublic(string $host): string
    {
        return "{$host} does not have a public address. The panel connects only to public addresses.";
    }

    public const TIMEOUT = 'No answer in 10 seconds.';

    public const REFUSED = 'The server refused the connection.';

    public const TLS = 'The TLS connection failed.';

    public const CLOSED = 'The server closed the connection with no answer.';

    public const NO_ANSWER = 'The request did not complete.';

    public static function unknownHost(string $host): string
    {
        return "The panel cannot find the address of {$host}.";
    }

    /** @return array{0: string, 1: string} The title and the text of the test message. */
    public static function test(string $brand, string $channel): array
    {
        return [
            "Test message from {$brand}",
            "This is a test message from {$brand}. The channel \"{$channel}\" works. The panel sends the events that you selected to this channel.",
        ];
    }

    public const LIMIT = 'You can have '.NotificationChannel::MAX_PER_OWNER.' channels here. Remove a channel first.';

    public const EVENT = 'This channel cannot get this event.';
}
