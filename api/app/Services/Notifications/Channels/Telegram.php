<?php

namespace App\Services\Notifications\Channels;

use Illuminate\Validation\ValidationException;

/**
 * Telegram: the method sendMessage of the Bot API, with the token of a bot and a chat ID. The
 * text is plain text (no parse mode), so a value needs no escape. The address has the token,
 * so the panel never shows the address, and an error never has it.
 */
class Telegram implements Channel
{
    public const API = 'https://api.telegram.org';

    /** The longest text of a message is 4096 characters (UTF-16). A margin keeps emoji safe. */
    public const MAX_TEXT = 4000;

    private const TOKEN = '/^\d{3,20}:[A-Za-z0-9_-]{30,64}$/';

    private const CHAT = '/^(-?\d{1,20}|@[A-Za-z][A-Za-z0-9_]{3,31})$/';

    public function config(array $input, ?array $current): array
    {
        $token = array_key_exists('botToken', $input) ? trim((string) $input['botToken']) : ($current['botToken'] ?? '');
        $chat = array_key_exists('chatId', $input) ? trim((string) $input['chatId']) : ($current['chatId'] ?? '');
        $errors = [];
        if (! preg_match(self::TOKEN, $token)) {
            $errors['botToken'] = Texts::BOT_TOKEN;
        }
        if (! preg_match(self::CHAT, $chat)) {
            $errors['chatId'] = Texts::CHAT_ID;
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return ['botToken' => $token, 'chatId' => $chat];
    }

    public function target(array $config): string
    {
        $chat = (string) ($config['chatId'] ?? '');

        return 'chat '.(strlen($chat) > 9 && $chat[0] !== '@' ? substr($chat, 0, 7).'…'.substr($chat, -2) : $chat);
    }

    public function request(array $config, Message $message): ChannelRequest
    {
        return new ChannelRequest(self::API."/bot{$config['botToken']}/sendMessage", [
            'chat_id' => $config['chatId'],
            'text' => Message::cut($message->title."\n\n".implode("\n\n", $message->paragraphs()), self::MAX_TEXT),
            'disable_web_page_preview' => true,
        ]);
    }

    /** Telegram answers an error with JSON, for example {"description": "Bad Request: chat not found"}. */
    public function reason(int $status, string $body): ?string
    {
        $text = json_decode($body, true)['description'] ?? null;
        if (! is_string($text)) {
            return null;
        }
        // The description never has the token, but a bot token has a fixed form.
        $text = (string) preg_replace('/\d{3,20}:[A-Za-z0-9_-]{30,64}/', '…', $text);

        return Texts::said(Message::cut(trim((string) preg_replace('/\s+/', ' ', $text)), 200));
    }
}
