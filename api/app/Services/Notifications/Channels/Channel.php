<?php

namespace App\Services\Notifications\Channels;

use Illuminate\Validation\ValidationException;

/**
 * One type of channel (Types::CLASSES). The class checks the settings, makes the request of a
 * message, and gives a short reason for an answer with an error. Types::of() gives the class of
 * a type.
 */
interface Channel
{
    /**
     * The settings of a channel from the fields of a request: "url", or "botToken" and
     * "chatId". A change can give only some fields: the others come from the current settings.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, string>|null  $current
     * @return array<string, string>
     *
     * @throws ValidationException
     */
    public function config(array $input, ?array $current): array;

    /**
     * A hint of the target for people, for example "hooks.slack.com/…/a1B2". It has no token
     * and not the full address.
     *
     * @param  array<string, string>  $config
     */
    public function target(array $config): string;

    /** @param array<string, string> $config */
    public function request(array $config, Message $message): ChannelRequest;

    /**
     * A short reason from an answer with an error status, or null. The reason must not contain
     * the address or the token.
     */
    public function reason(int $status, string $body): ?string;
}
