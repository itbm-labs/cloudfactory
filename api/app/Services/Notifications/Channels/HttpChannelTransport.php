<?php

namespace App\Services\Notifications\Channels;

use App\Models\NotificationChannel;

/** Sends a message through the strict outbound mode. An answer with a 2xx status is a success. */
class HttpChannelTransport implements ChannelTransport
{
    public function __construct(private StrictOutbound $outbound) {}

    public function send(NotificationChannel $channel, Message $message): void
    {
        $formatter = $channel->formatter();
        $request = $formatter->request($channel->config, $message);
        try {
            $answer = $this->outbound->post($request->url, $request->body(), $request->headers);
        } catch (ChannelFailed $e) {
            throw new ChannelFailed(Texts::noConnection($channel->type, $e->getMessage()));
        }
        if ($answer['status'] < 200 || $answer['status'] >= 300) {
            throw new ChannelFailed(Texts::answered($channel->type, $answer['status'], $formatter->reason($answer['status'], $answer['body'])));
        }
    }
}
