<?php

namespace App\Services\Notifications\Channels;

use App\Enums\NotificationEvent;
use App\Jobs\SendChannelNotification;
use App\Models\NotificationChannel;
use App\Models\NotificationDelivery;
use App\Models\User;
use App\Services\Notifications\Notifier;
use App\Services\Notifications\Senders;
use App\Services\Notifications\Templates;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends an event to the chat and webhook channels (docs/notification-channels.md). Notifier
 * calls it with the users of the event, before the email preferences: a user can turn off an
 * email and keep the message in a channel.
 *
 * - A personal channel gets the event when its user is one of the users.
 * - An account channel gets the event when a user of its customer is one of the users. A
 *   reseller is in the users of the events of its customers, so the channel of a reseller also
 *   gets them.
 * - A panel channel gets the event when an administrator is one of the users.
 *
 * Each channel gets only the events that it selected and that the role of its scope can get.
 * No channel gets an event with a secret value, and only a personal channel gets a sign-in
 * event. Each delivery is a record, with one message for each channel and key, and at most
 * Notifier::MAX_PER_HOUR messages of one event for each channel in one hour. A channel with too
 * many failed messages in a row gets a skipped record and no job (NotificationChannel::paused).
 */
class Fanout
{
    /** A greeting in a template: one line with {{name}}. A chat message does not need it. */
    private const GREETING = '/\{\{\s*name\s*\}\}/';

    /**
     * @param  iterable<User>  $users
     * @param  array<string, scalar|null>  $values
     * @return int the number of messages in the queue
     */
    public function send(NotificationEvent $event, iterable $users, array $values, ?string $dedupeKey = null): int
    {
        if ($event->secretVariables() !== []) {
            return 0;
        }
        $count = 0;
        try {
            foreach ($this->channels($event, $users) as $channel) {
                $count += $this->queue($event, $channel, $values, $dedupeKey) ? 1 : 0;
            }
        } catch (Throwable $e) {
            Log::warning("The panel could not queue the channel messages of {$event->value}: {$e->getMessage()}");
        }

        return $count;
    }

    /**
     * The channels that get the event, each one time.
     *
     * @param  iterable<User>  $users
     * @return Collection<int, NotificationChannel>
     */
    public function channels(NotificationEvent $event, iterable $users): Collection
    {
        $userIds = [];
        $customerIds = [];
        $administrators = false;
        foreach ($users as $user) {
            if ($user->isPlugin()) {
                continue;
            }
            $userIds[$user->id] = true;
            if ($user->customer_id !== null) {
                $customerIds[$user->customer_id] = true;
            } elseif ($user->isAdministrator()) {
                $administrators = true;
            }
        }
        if ($userIds === []) {
            return collect();
        }
        $shared = ! NotificationChannel::personalOnly($event);

        return NotificationChannel::query()
            ->where('enabled', true)
            ->where(fn ($q) => $q->whereIn('user_id', array_keys($userIds))
                ->when($shared && $customerIds !== [], fn ($q) => $q->orWhere(fn ($q) => $q->whereNull('user_id')->whereIn('customer_id', array_keys($customerIds))))
                ->when($shared && $administrators, fn ($q) => $q->orWhere(fn ($q) => $q->whereNull('user_id')->whereNull('customer_id'))))
            ->with(['user.customer.reseller', 'customer.reseller'])
            ->orderBy('id')
            ->get()
            ->filter(fn (NotificationChannel $c) => $c->wants($event) && $event->availableTo($c->role()))
            ->values();
    }

    /** @param array<string, scalar|null> $values */
    private function queue(NotificationEvent $event, NotificationChannel $channel, array $values, ?string $dedupeKey): bool
    {
        if ($dedupeKey !== null && NotificationDelivery::where('channel_id', $channel->id)->where('dedupe_key', $dedupeKey)->exists()) {
            return false;
        }
        // The same limit as the emails: a customer can make many jobs fail.
        if (NotificationDelivery::where('channel_id', $channel->id)->where('event', $event->value)->where('created_at', '>=', now()->subHour())->count() >= Notifier::MAX_PER_HOUR) {
            return false;
        }
        [$subject, $body, $filled] = self::text($event, $channel, $values);
        // A channel that failed too many times gets no job in the queue. The list of sent
        // notifications shows why.
        $paused = $channel->paused();
        // The customer of the delivery gives who sees it in the list of sent notifications. A
        // panel channel has none, so only the administrators see its deliveries.
        $delivery = (new NotificationDelivery)->forceFill([
            'channel_id' => $channel->id,
            'user_id' => null,
            'customer_id' => $channel->scope() === NotificationChannel::PERSONAL ? $channel->user?->customer_id : $channel->customer_id,
            'event' => $event->value,
            'recipient' => $channel->name,
            'subject' => $subject,
            'body' => $body,
            'state' => $paused ? 'skipped' : 'queued',
            'error' => $paused ? Texts::PAUSED : null,
            'dedupe_key' => $dedupeKey,
        ]);
        try {
            $delivery->save();
        } catch (UniqueConstraintViolationException) {
            // A different process sent the same message at the same time.
            return false;
        }
        if ($paused) {
            return false;
        }
        SendChannelNotification::dispatch($delivery->id, $filled)->afterCommit();

        return true;
    }

    /**
     * The title, the text and the values of the message of an event for a channel: the
     * template of the brand of the channel, with no greeting.
     *
     * @param  array<string, scalar|null>  $values
     * @return array{0: string, 1: string, 2: array<string, string>}
     */
    public static function text(NotificationEvent $event, NotificationChannel $channel, array $values): array
    {
        $reseller = $channel->brandOwner();
        $template = Templates::effective($event, $reseller);
        $brand = Senders::brand($reseller);
        $filled = array_map(fn ($v) => (string) $v, ['name' => $channel->recipientName(), 'brand' => $brand['name'], 'panelUrl' => $brand['url']] + $values);
        $subject = Templates::fill($template['subject'], $filled, oneLine: true);

        return [$subject !== '' ? $subject : $event->label(), trim(Templates::fill(self::withoutGreeting($template['body']), $filled)), $filled];
    }

    /** The text of a template with no first paragraph when that paragraph is one line with {{name}}. */
    public static function withoutGreeting(string $body): string
    {
        $parts = preg_split('/\n[ \t]*\n/', ltrim(str_replace("\r\n", "\n", $body)), 2) ?: [];
        if (count($parts) === 2 && ! str_contains(trim($parts[0]), "\n") && preg_match(self::GREETING, $parts[0])) {
            return $parts[1];
        }

        return $body;
    }

    /**
     * A message to a channel, with the colour of its brand.
     *
     * @param  array<string, string>  $values
     */
    public static function message(NotificationChannel $channel, string $event, string $title, string $body, array $values, string $deliveryId): Message
    {
        $brand = Senders::brand($channel->brandOwner());

        return new Message($event, $title, $body, $values, $brand['colour'], $deliveryId, now(), $channel->id, $channel->name);
    }

    /** The test message of a channel. */
    public static function test(NotificationChannel $channel): Message
    {
        $brand = Senders::brand($channel->brandOwner());
        [$title, $body] = Texts::test($brand['name'], $channel->name);

        return self::message($channel, 'test', $title, $body, ['brand' => $brand['name'], 'panelUrl' => $brand['url']], (string) Str::ulid());
    }
}
