<?php

namespace App\Services\Notifications\Channels;

use App\Models\NotificationChannel;

/**
 * Sends one message to one channel. The demo mode and the tests can use a different
 * implementation (DemoChannelTransport), so that no message leaves the computer.
 */
interface ChannelTransport
{
    /** @throws ChannelFailed when the channel does not accept the message. */
    public function send(NotificationChannel $channel, Message $message): void;
}
