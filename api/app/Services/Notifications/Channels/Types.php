<?php

namespace App\Services\Notifications\Channels;

use InvalidArgumentException;

/** The types of channel, and the class of each type. One type on each line, in alphabetical order. */
class Types
{
    /** @var array<string, class-string<Channel>> */
    public const CLASSES = [
        'discord' => Discord::class,
        'slack' => Slack::class,
        'teams' => Teams::class,
        'telegram' => Telegram::class,
        'webhook' => Webhook::class,
    ];

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::CLASSES);
    }

    public static function of(string $type): Channel
    {
        $class = self::CLASSES[$type] ?? throw new InvalidArgumentException("There is no channel type {$type}.");

        return new $class;
    }
}
