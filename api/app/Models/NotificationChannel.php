<?php

namespace App\Models;

use App\Enums\NotificationEvent;
use App\Enums\Role;
use App\Services\Notifications\Channels\Channel;
use App\Services\Notifications\Channels\Texts;
use App\Services\Notifications\Channels\Types;
use App\Services\Notifications\Senders;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A chat or webhook channel that gets notifications (docs/notification-channels.md). The scope
 * comes from the owner: a user (personal), a customer (account) or neither (panel). The panel
 * keeps the settings encrypted, and never shows the address or the token again.
 */
#[Fillable([
    'user_id',
    'customer_id',
    'type',
    'name',
    'config',
    'events',
    'enabled',
    'last_error',
    'last_sent_at',
])]
#[Hidden(['config'])]
class NotificationChannel extends Model
{
    use HasUlids;

    public const PERSONAL = 'personal';

    public const ACCOUNT = 'account';

    public const PANEL = 'panel';

    public const SCOPES = [self::PERSONAL, self::ACCOUNT, self::PANEL];

    /** The channels of one user, one account or the panel. */
    public const MAX_PER_OWNER = 10;

    /** After this number of failed messages in a row, the panel stops the messages to the channel. */
    public const MAX_FAILURES = 5;

    protected function casts(): array
    {
        return [
            'config' => 'encrypted:array',
            'events' => 'array',
            'enabled' => 'boolean',
            'last_sent_at' => 'datetime',
            'failures' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** personal, account or panel. */
    public function scope(): string
    {
        return $this->user_id !== null ? self::PERSONAL : ($this->customer_id !== null ? self::ACCOUNT : self::PANEL);
    }

    /** True when the panel stopped the messages after too many failures. A test message that succeeds starts them again. */
    public function paused(): bool
    {
        return $this->failures >= self::MAX_FAILURES;
    }

    /** A message failed after its last try. */
    public function recordFailure(string $error): void
    {
        $failures = $this->failures + 1;
        $this->forceFill([
            'failures' => $failures,
            'last_error' => $failures >= self::MAX_FAILURES ? "{$error} ".Texts::PAUSED : $error,
        ])->save();
    }

    /** A message or a test message succeeded. */
    public function recordSuccess(): void
    {
        $this->forceFill(['last_sent_at' => now(), 'last_error' => null, 'failures' => 0])->save();
    }

    /** The class that makes the messages of the type of the channel. */
    public function formatter(): Channel
    {
        return Types::of($this->type);
    }

    public function wants(NotificationEvent $event): bool
    {
        return in_array($event->value, $this->events ?? [], true);
    }

    /** The reseller whose brand and templates the messages of the channel have, or null for the panel. */
    public function brandOwner(): ?Customer
    {
        return match ($this->scope()) {
            self::PERSONAL => $this->user ? Senders::brandOwner($this->user) : null,
            self::ACCOUNT => $this->customer?->reseller?->role === 'reseller' ? $this->customer->reseller : null,
            default => null,
        };
    }

    /** The name for {{name}} in a message: the user, the account, or the brand of the panel. */
    public function recipientName(): string
    {
        $name = match ($this->scope()) {
            self::PERSONAL => (string) $this->user?->name,
            self::ACCOUNT => (string) $this->customer?->name,
            default => Senders::brand(null)['name'],
        };

        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $name)), 0, 100);
    }

    /**
     * The events that a channel of the scope can get. A personal channel also gets the security
     * events of its user. No channel gets an event with a secret value (a password reset).
     *
     * @return list<NotificationEvent>
     */
    public static function eventsFor(string $scope, Role $role): array
    {
        return array_values(array_filter(NotificationEvent::cases(), fn (NotificationEvent $e) => $e->availableTo($role)
            && $e->secretVariables() === []
            && ($scope === self::PERSONAL || ! self::personalOnly($e))));
    }

    /** A sign-in event is about one user, and a new-device sign-in has its IP address. Only a personal channel gets it. */
    public static function personalOnly(NotificationEvent $event): bool
    {
        return in_array($event, [NotificationEvent::NewDeviceSignIn, NotificationEvent::SupportSignIn], true);
    }

    /** The role whose events the channel can get. */
    public function role(): Role
    {
        return match ($this->scope()) {
            self::PERSONAL => $this->user?->role ?? Role::Owner,
            self::ACCOUNT => $this->customer?->role === 'reseller' ? Role::Reseller : Role::Owner,
            default => Role::Administrator,
        };
    }

    /** @param Builder<self> $query */
    public function scopePersonal(Builder $query, int $userId): void
    {
        $query->where('user_id', $userId);
    }

    /** @param Builder<self> $query */
    public function scopeAccount(Builder $query, string $customerId): void
    {
        $query->whereNull('user_id')->where('customer_id', $customerId);
    }

    /** @param Builder<self> $query */
    public function scopePanel(Builder $query): void
    {
        $query->whereNull('user_id')->whereNull('customer_id');
    }
}
