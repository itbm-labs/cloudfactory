<?php

namespace App\Services\Notifications\Channels;

use Carbon\CarbonInterface;

/**
 * One message to a channel: the subject of the template is the title, and the text of the
 * template with no greeting is the body. A generic webhook also gets the event and its values.
 */
final class Message
{
    /**
     * @param  string  $event  the value of a NotificationEvent, or "test" for a test message
     * @param  array<string, string>  $values  the values of the template, with no secret value
     * @param  string  $colour  the colour of the brand, for example "#1d5fd6"
     * @param  string  $deliveryId  the ID of the delivery record, or a new ID for a test message
     */
    public function __construct(
        public readonly string $event,
        public readonly string $title,
        public readonly string $body,
        public readonly array $values,
        public readonly string $colour,
        public readonly string $deliveryId,
        public readonly CarbonInterface $sentAt,
        public readonly string $channelId,
        public readonly string $channelName,
    ) {}

    /**
     * The paragraphs of the body, with no empty paragraph.
     *
     * @return list<string>
     */
    public function paragraphs(): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\n\s*\n/', str_replace("\r\n", "\n", $this->body)) ?: []), fn (string $p) => $p !== ''));
    }

    /** Cuts a text to a number of characters, with "…" at the end when it is too long. */
    public static function cut(string $text, int $max): string
    {
        return mb_strlen($text) <= $max ? $text : rtrim(mb_substr($text, 0, $max - 1)).'…';
    }

    /**
     * Cuts a text, then escapes it, so that the escaped text has a number of characters at most.
     * An escape makes a text longer, so the text is cut shorter when necessary.
     *
     * @param  callable(string): string  $escape
     */
    public static function fit(string $text, int $max, callable $escape): string
    {
        $length = $max;
        while (true) {
            $escaped = $escape(self::cut($text, $length));
            if (mb_strlen($escaped) <= $max || $length <= 1) {
                return $escaped;
            }
            $length = max(1, min($length - 1, intdiv($length * $max, mb_strlen($escaped))));
        }
    }
}
