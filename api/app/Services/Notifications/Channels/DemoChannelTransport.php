<?php

namespace App\Services\Notifications\Channels;

use App\Models\NotificationChannel;
use Illuminate\Support\Facades\Log;

/**
 * The demo mode: the panel makes the request of each message, writes the title to the log, and
 * sends nothing. A channel with "fail" in its address or its chat ID refuses each message, so
 * that you can see a failure.
 */
class DemoChannelTransport implements ChannelTransport
{
    /** @var list<array{channel: string, type: string, payload: array<string, mixed>}> */
    public array $sent = [];

    public function send(NotificationChannel $channel, Message $message): void
    {
        $config = $channel->config;
        $request = $channel->formatter()->request($config, $message);
        if (str_contains((string) ($config['url'] ?? ''), 'fail') || str_contains((string) ($config['chatId'] ?? ''), 'fail')) {
            throw new ChannelFailed(Texts::answered($channel->type, 404));
        }
        $this->sent[] = ['channel' => $channel->id, 'type' => $channel->type, 'payload' => $request->payload];
        Log::info("Demo message to the channel {$channel->name}: {$message->title}");
    }
}
