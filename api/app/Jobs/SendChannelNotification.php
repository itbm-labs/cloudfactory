<?php

namespace App\Jobs;

use App\Models\NotificationDelivery;
use App\Services\Notifications\Channels\ChannelFailed;
use App\Services\Notifications\Channels\ChannelTransport;
use App\Services\Notifications\Channels\Fanout;
use App\Services\Notifications\Channels\Texts;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Sends one message to a chat or webhook channel. When the channel does not accept the message,
 * the queue tries again after 1 minute and after 5 minutes. Then the delivery is "failed", and
 * the channel shows the error.
 *
 * The owner of a channel chooses its address, and an address can answer slowly. Thus the
 * messages use their own queue, and the queue worker takes a job of this queue only when the
 * queue "default" is empty (the jobs to the agents, the emails). After
 * NotificationChannel::MAX_FAILURES failed messages in a row, the panel stops the messages to
 * the channel until a message or a test message to it succeeds.
 */
class SendChannelNotification implements ShouldQueue
{
    use Queueable;

    public const ATTEMPTS = 3;

    /** The queue of the messages. The queue worker gets "--queue=default,notifications". */
    public const QUEUE = 'notifications';

    public int $tries = self::ATTEMPTS;

    /**
     * The delivery has the title and the text of the message. A generic webhook also gets the
     * values of the template. They have no secret value: no channel gets a secret event.
     *
     * @param  array<string, string>  $values
     */
    public function __construct(public string $deliveryId, public array $values = [])
    {
        $this->onQueue(self::QUEUE);
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(ChannelTransport $transport): void
    {
        $delivery = NotificationDelivery::find($this->deliveryId);
        if (! $delivery || $delivery->state !== 'queued') {
            return;
        }
        $channel = $delivery->channel;
        if (! $channel || ! $channel->enabled) {
            $delivery->update(['state' => 'skipped', 'error' => Texts::CHANNEL_OFF]);

            return;
        }
        if ($channel->paused()) {
            $delivery->update(['state' => 'skipped', 'error' => Texts::PAUSED]);

            return;
        }
        $attempt = $delivery->attempts + 1;
        try {
            $transport->send($channel, Fanout::message($channel, $delivery->event, $delivery->subject, $delivery->body, $this->values, $delivery->id));
        } catch (Throwable $e) {
            $last = $attempt >= self::ATTEMPTS;
            $error = $e instanceof ChannelFailed ? $e->getMessage() : Texts::failed($channel->type);
            $delivery->update(['attempts' => $attempt, 'error' => $error, 'state' => $last ? 'failed' : 'queued']);
            if ($last) {
                $channel->recordFailure($error);
            }
            if (! $e instanceof ChannelFailed) {
                report($e);
            }
            if (! $last) {
                $this->release($this->backoff()[$attempt - 1] ?? 300);
            }

            return;
        }
        $delivery->update(['attempts' => $attempt, 'state' => 'sent', 'error' => null, 'sent_at' => now()]);
        $channel->recordSuccess();
    }

    /** A delivery does not stay in the queue with no result. */
    public function failed(?Throwable $e): void
    {
        NotificationDelivery::where('id', $this->deliveryId)->where('state', 'queued')
            ->update(['state' => 'failed', 'error' => Texts::NOT_SENT]);
    }
}
