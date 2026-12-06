<?php

namespace App\Services\Notifications\Channels;

/**
 * Discord: a webhook of a channel (https://discord.com/api/webhooks/{id}/{token}). The message
 * is one embed with the title, the text and the colour of the brand. "allowed_mentions" is
 * empty, so that no value of a message can ping a person or a role.
 *
 * The description of an embed shows Markdown, also a link with a different text
 * ("[text](address)"). A customer sets some values, for example the keyword of an uptime check,
 * and an administrator can get the message. Thus the text escapes the Markdown characters with
 * a backslash, except in an address. The title of an embed shows no link.
 */
class Discord extends UrlChannel
{
    private const HOSTS = ['discord.com', 'discordapp.com', 'canary.discord.com', 'ptb.discord.com'];

    /** The longest description of an embed. */
    public const MAX_DESCRIPTION = 4096;

    protected function refusal(array $url): ?string
    {
        return self::hostIn($url['host'], self::HOSTS) && in_array($url['port'], [null, 443], true) && preg_match('#^/api(/v\d+)?/webhooks/\d+/[A-Za-z0-9_-]+$#', $url['path'])
            ? null
            : Texts::wrongHost('discord', 'https://discord.com/api/webhooks/');
    }

    public function request(array $config, Message $message): ChannelRequest
    {
        $colour = preg_match('/^#?([0-9a-f]{6})$/i', $message->colour, $m) ? hexdec($m[1]) : 0x1D5FD6;

        return new ChannelRequest($config['url'], [
            'embeds' => [[
                'title' => Message::cut($message->title, 256),
                'description' => Message::fit(implode("\n\n", $message->paragraphs()), self::MAX_DESCRIPTION, self::escape(...)),
                'color' => $colour,
                'timestamp' => $message->sentAt->toIso8601String(),
            ]],
            'allowed_mentions' => ['parse' => []],
        ]);
    }

    /** Escapes the Markdown of a text, so that a value cannot make a link, a heading or a mention. */
    public static function escape(string $text): string
    {
        $parts = preg_split('#(https?://[^\s<>\[\]()]+)#', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $escaped = '';
        foreach ($parts as $i => $part) {
            // An address stays as it is: Discord shows it as a link with the address as the text.
            $escaped .= $i % 2 === 1 ? $part : (string) preg_replace('/[\\\\*_~`|<>\[\]()]/', '\\\\$0', $part);
        }

        // A heading, a list or a quote starts a line.
        return (string) preg_replace('/^([ \t]*)([#-])/m', '$1\\\\$2', $escaped);
    }

    /** Discord answers an error with JSON, for example {"message": "Unknown Webhook"}. */
    public function reason(int $status, string $body): ?string
    {
        $text = self::json($body)['message'] ?? null;

        return is_string($text) && preg_match('/^[A-Za-z0-9 .,\'()-]{2,100}$/', $text) ? Texts::said($text) : null;
    }
}
