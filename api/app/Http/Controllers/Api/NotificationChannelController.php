<?php

namespace App\Http\Controllers\Api;

use App\Enums\NotificationEvent;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\NotificationChannel;
use App\Models\User;
use App\Providers\DemoServiceProvider;
use App\Services\Audit;
use App\Services\Notifications\Channels\ChannelFailed;
use App\Services\Notifications\Channels\ChannelTransport;
use App\Services\Notifications\Channels\Fanout;
use App\Services\Notifications\Channels\StrictOutbound;
use App\Services\Notifications\Channels\Texts;
use App\Services\Notifications\Channels\Types;
use App\Services\Notifications\Channels\UrlChannel;
use App\Services\Notifications\Channels\Webhook;
use App\Services\SupportSession;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The chat and webhook channels of notifications (docs/notification-channels.md).
 *
 * - A personal channel belongs to the user. The scope notifications or the scope tokens of the
 *   own account gives access, as for the own email preferences.
 * - An account channel belongs to the customer of the user. It needs the scope notifications:
 *   read to see it, and write to change it.
 * - A panel channel belongs to the administrators, with the same scopes.
 * - A member with a list of websites has only personal channels.
 *
 * The API never shows the address or the token of a channel again. It shows the signing
 * secret of a webhook one time only. The user of a plugin cannot use these routes.
 */
class NotificationChannelController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = self::user($request);
        $channels = self::visible($request)->orderBy('created_at')->orderBy('id')->get();

        return response()->json([
            'data' => $channels->map(fn (NotificationChannel $c) => self::present($c, $request))->all(),
            // The scopes in which the user can add a channel, with the events of each scope.
            'scopes' => array_map(fn (string $scope) => ['scope' => $scope, 'events' => self::eventList($scope, $user)], self::manageable($request)),
            'limit' => NotificationChannel::MAX_PER_OWNER,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = self::user($request);
        $data = $request->validate([
            'scope' => ['required', Rule::in(NotificationChannel::SCOPES)],
            'type' => ['required', Rule::in(Types::names())],
            'name' => ['required', 'string', 'max:100'],
            'enabled' => ['sometimes', 'boolean'],
            ...self::RULES,
        ]);
        $scope = $data['scope'];
        self::authorizeScope($request, $scope);
        $events = self::checkedEvents($data['events'] ?? null, $scope, $user) ?? throw ValidationException::withMessages(['events' => 'Select one or more events.']);
        $owner = match ($scope) {
            NotificationChannel::PERSONAL => ['user_id' => $user->id, 'customer_id' => null],
            NotificationChannel::ACCOUNT => ['user_id' => null, 'customer_id' => $user->customer_id],
            default => ['user_id' => null, 'customer_id' => null],
        };
        $count = NotificationChannel::query()
            ->when($owner['user_id'] !== null, fn (Builder $q) => $q->where('user_id', $owner['user_id']), fn (Builder $q) => $q->whereNull('user_id')->where('customer_id', $owner['customer_id']))
            ->count();
        if ($count >= NotificationChannel::MAX_PER_OWNER) {
            throw ValidationException::withMessages(['scope' => Texts::LIMIT]);
        }
        $config = Types::of($data['type'])->config(self::targetInput($request), null);
        self::checkHost($data['type'], $config);
        $channel = NotificationChannel::create($owner + [
            'type' => $data['type'],
            'name' => self::oneLine($data['name']),
            'config' => $config,
            'events' => $events,
            'enabled' => $data['enabled'] ?? true,
        ]);
        Audit::record($request, 'Added notification channel', self::auditTarget($channel), $channel->customer_id);

        return response()->json(self::present($channel, $request, $config['secret'] ?? null), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $user = self::user($request);
        $channel = self::find($request, $id);
        self::authorizeScope($request, $channel->scope());
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'enabled' => ['sometimes', 'boolean'],
            'newSecret' => ['sometimes', 'boolean'],
            ...self::RULES,
        ]);
        $changes = [];
        if (isset($data['name'])) {
            $changes['name'] = self::oneLine($data['name']);
        }
        if (array_key_exists('events', $data)) {
            $changes['events'] = self::checkedEvents($data['events'], $channel->scope(), $user) ?? throw ValidationException::withMessages(['events' => 'Select one or more events.']);
        }
        if (array_key_exists('enabled', $data)) {
            $changes['enabled'] = $data['enabled'];
        }
        $input = self::targetInput($request);
        if ($input !== []) {
            $config = $channel->formatter()->config($input, $channel->config);
            if (($config['url'] ?? null) !== ($channel->config['url'] ?? null)) {
                self::checkHost($channel->type, $config);
            }
            // A new target has no error yet, and the panel sends to it again.
            $changes += ['config' => $config, 'last_error' => null, 'failures' => 0];
        }
        $secret = null;
        if (! empty($data['newSecret'])) {
            if ($channel->type !== 'webhook') {
                throw ValidationException::withMessages(['newSecret' => 'Only a webhook has a signing secret.']);
            }
            $secret = Webhook::newSecret();
            $changes['config'] = ['secret' => $secret] + ($changes['config'] ?? $channel->config);
        }
        $channel->forceFill($changes)->save();
        if ($secret !== null) {
            Audit::record($request, 'Made a new secret for notification channel', self::auditTarget($channel), $channel->customer_id);
        }
        if (array_diff(array_keys($changes), ['config']) !== [] || $input !== []) {
            Audit::record($request, 'Changed notification channel', self::auditTarget($channel), $channel->customer_id);
        }

        return response()->json(self::present($channel->fresh(), $request, $secret));
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        self::user($request);
        $channel = self::find($request, $id);
        self::authorizeScope($request, $channel->scope());
        $channel->delete();
        Audit::record($request, 'Removed notification channel', self::auditTarget($channel), $channel->customer_id);

        return response()->json(null, 204);
    }

    /**
     * Sends a test message now, through the same transport and the same outbound rules as an
     * event. The channel keeps the result.
     */
    public function test(Request $request, string $id): JsonResponse
    {
        self::user($request);
        $channel = self::find($request, $id);
        self::authorizeScope($request, $channel->scope());
        try {
            app(ChannelTransport::class)->send($channel, Fanout::test($channel));
        } catch (Throwable $e) {
            if (! $e instanceof ChannelFailed) {
                report($e);
            }
            $error = $e instanceof ChannelFailed ? $e->getMessage() : Texts::failed($channel->type);
            $channel->forceFill(['last_error' => $channel->paused() ? "{$error} ".Texts::PAUSED : $error])->save();
            Audit::record($request, 'Sent test message to notification channel', self::auditTarget($channel).': failed', $channel->customer_id);

            return response()->json(['ok' => false, 'message' => $error], 422);
        }
        // A test message that succeeds starts the messages again after too many failures.
        $channel->recordSuccess();
        Audit::record($request, 'Sent test message to notification channel', self::auditTarget($channel), $channel->customer_id);

        return response()->json(['ok' => true]);
    }

    /** The fields of the events and the target. The type of the channel checks the target. */
    private const RULES = [
        'events' => ['sometimes', 'array', 'max:50'],
        'events.*' => ['string', 'distinct'],
        'url' => ['sometimes', 'string', 'max:'.UrlChannel::MAX_URL],
        'botToken' => ['sometimes', 'string', 'max:100'],
        'chatId' => ['sometimes', 'string', 'max:40'],
    ];

    private static function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();
        abort_if($user->isPlugin(), 403, 'A plugin cannot use the notification channels.');

        return $user;
    }

    /** @return array<string, string> */
    private static function targetInput(Request $request): array
    {
        return array_map(fn ($v) => (string) $v, $request->only(['url', 'botToken', 'chatId']));
    }

    /**
     * True when the user can see the channels of the scope. A member with a list of websites
     * has only personal channels (EnsureWebsiteList), because an account channel gets the events
     * of all websites.
     */
    private static function reads(Request $request, string $scope): bool
    {
        $user = $request->user();
        $token = $user->currentAccessToken();

        return match ($scope) {
            NotificationChannel::PERSONAL => true,
            NotificationChannel::ACCOUNT => $user->customer_id !== null && ! $user->limited_websites && AuthController::tokenHas($token, 'notifications:read'),
            default => $user->isAdministrator() && ! $user->limited_websites && AuthController::tokenHas($token, 'notifications:read'),
        };
    }

    /** True when the user can add, change, test and remove the channels of the scope. */
    private static function manages(Request $request, string $scope): bool
    {
        $user = $request->user();
        $token = $user->currentAccessToken();

        return match ($scope) {
            // A support session cannot change the personal channels of the user, as it cannot
            // change the sign-in settings.
            NotificationChannel::PERSONAL => SupportSession::staff($request) === null
                && (AuthController::tokenHas($token, 'notifications:write') || AuthController::tokenHas($token, 'tokens:write')),
            NotificationChannel::ACCOUNT => $user->customer_id !== null && ! $user->limited_websites && AuthController::tokenHas($token, 'notifications:write'),
            default => $user->isAdministrator() && ! $user->limited_websites && AuthController::tokenHas($token, 'notifications:write'),
        };
    }

    /** @return list<string> */
    private static function manageable(Request $request): array
    {
        return array_values(array_filter(NotificationChannel::SCOPES, fn (string $scope) => self::manages($request, $scope)));
    }

    private static function authorizeScope(Request $request, string $scope): void
    {
        abort_unless(self::manages($request, $scope), 403, match ($scope) {
            NotificationChannel::PERSONAL => 'You cannot change your personal channels with this token.',
            NotificationChannel::ACCOUNT => 'Only a user with the scope notifications:write of an account can change its channels.',
            default => 'Only an administrator with the scope notifications:write can change the channels of the panel.',
        });
    }

    /** @return Builder<NotificationChannel> The channels that the user can see. */
    private static function visible(Request $request): Builder
    {
        $user = $request->user();

        return NotificationChannel::query()
            ->with(['user', 'customer'])
            ->where(fn (Builder $q) => $q->where('user_id', $user->id)
                ->when(self::reads($request, NotificationChannel::ACCOUNT), fn (Builder $q) => $q->orWhere(fn (Builder $q) => $q->whereNull('user_id')->where('customer_id', $user->customer_id)))
                ->when(self::reads($request, NotificationChannel::PANEL), fn (Builder $q) => $q->orWhere(fn (Builder $q) => $q->whereNull('user_id')->whereNull('customer_id'))));
    }

    private static function find(Request $request, string $id): NotificationChannel
    {
        return self::visible($request)->findOrFail(strtolower($id));
    }

    /** The role whose events a channel of the scope gets. */
    private static function roleOf(string $scope, User $user): Role
    {
        return match ($scope) {
            NotificationChannel::PERSONAL => $user->role,
            NotificationChannel::ACCOUNT => $user->customer?->role === 'reseller' ? Role::Reseller : Role::Owner,
            default => Role::Administrator,
        };
    }

    /** @return list<array{event: string, label: string, description: string}> */
    private static function eventList(string $scope, User $user): array
    {
        return array_map(fn (NotificationEvent $e) => ['event' => $e->value, 'label' => $e->label(), 'description' => $e->description()], NotificationChannel::eventsFor($scope, self::roleOf($scope, $user)));
    }

    /**
     * The events of a request, in the order of the events. Null when the request gives none.
     *
     * @param  list<string>|null  $events
     * @return list<string>|null
     */
    private static function checkedEvents(?array $events, string $scope, User $user): ?array
    {
        if (! $events) {
            return null;
        }
        $allowed = array_map(fn (NotificationEvent $e) => $e->value, NotificationChannel::eventsFor($scope, self::roleOf($scope, $user)));
        foreach (array_values($events) as $i => $event) {
            if (! in_array($event, $allowed, true)) {
                throw ValidationException::withMessages(["events.{$i}" => Texts::EVENT]);
            }
        }

        return array_values(array_intersect($allowed, $events));
    }

    /**
     * A generic webhook needs a host with public addresses. The panel checks them again for
     * each message (StrictOutbound). The demonstration mode does not ask the DNS.
     *
     * @param  array<string, string>  $config
     */
    private static function checkHost(string $type, array $config): void
    {
        if ($type !== 'webhook' || DemoServiceProvider::enabled()) {
            return;
        }
        $parts = UrlChannel::parse($config['url']);
        if (is_string($parts) || filter_var($parts['host'], FILTER_VALIDATE_IP)) {
            return;
        }
        try {
            app(StrictOutbound::class)->addresses($parts['host']);
        } catch (ChannelFailed $e) {
            throw ValidationException::withMessages(['url' => $e->getMessage()]);
        }
    }

    private static function oneLine(string $text): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $text)), 0, 100);
    }

    /** The channel in the audit log: the name and the type, never the address or the token. */
    private static function auditTarget(NotificationChannel $channel): string
    {
        return "{$channel->name} (".Texts::label($channel->type).')';
    }

    /** @return array<string, mixed> */
    private static function present(NotificationChannel $c, Request $request, ?string $secret = null): array
    {
        return [
            'id' => $c->id,
            'scope' => $c->scope(),
            'type' => $c->type,
            'name' => $c->name,
            'events' => array_values($c->events ?? []),
            'enabled' => $c->enabled,
            'target' => $c->formatter()->target($c->config ?? []),
            'lastError' => $c->last_error,
            'lastSentAt' => $c->last_sent_at?->toIso8601String(),
            'createdAt' => $c->created_at?->toIso8601String(),
            'canEdit' => self::manages($request, $c->scope()),
        ] + ($secret !== null ? ['secret' => $secret] : []);
    }
}
