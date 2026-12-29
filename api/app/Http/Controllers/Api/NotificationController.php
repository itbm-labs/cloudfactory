<?php

namespace App\Http\Controllers\Api;

use App\Enums\NotificationEvent;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Jobs\SendEmailNotification;
use App\Models\NotificationChannel;
use App\Models\NotificationDelivery;
use App\Models\User;
use App\Services\Audit;
use App\Services\Notifications\Preferences;
use App\Services\Notifications\Senders;
use App\Services\SupportSession;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The email notifications of the signed-in user: which events give an email, and the emails
 * that the panel sent. An administrator sees all the emails. A reseller sees the emails to its
 * users and to its customers, and a customer sees the emails to the users of its account.
 */
class NotificationController extends Controller
{
    public function preferences(Request $request): JsonResponse
    {
        return response()->json(['data' => Preferences::list($request->user())]);
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        abort_if(SupportSession::staff($request) !== null, 403, 'A support session cannot change email notification preferences.');
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate([
            'events' => ['required', 'array'],
            'events.*' => ['boolean'],
        ]);
        $choices = $user->notification_preferences ?? [];
        foreach ($data['events'] as $key => $on) {
            $event = NotificationEvent::tryFrom((string) $key);
            if (! $event || ! $event->availableTo($user->role)) {
                throw ValidationException::withMessages(["events.{$key}" => 'Your role does not receive this event.']);
            }
            if ($event->required() && ! $on) {
                throw ValidationException::withMessages(["events.{$key}" => "You cannot turn off \"{$event->label()}\". It is a security email."]);
            }
            $choices[$event->value] = (bool) $on;
        }
        $user->forceFill(['notification_preferences' => $choices])->save();
        Audit::record($request, 'Changed email notifications', $user->email);

        return response()->json(['data' => Preferences::list($user)]);
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'state' => ['nullable', Rule::in(['queued', 'sent', 'failed', 'skipped'])],
            'event' => ['nullable', Rule::enum(NotificationEvent::class)],
            // An email, or a message to a chat or webhook channel.
            'via' => ['nullable', Rule::in(['email', 'channel'])],
        ]);
        $page = self::visible($request)
            ->with('channel')
            ->when($data['state'] ?? null, fn ($q, $s) => $q->where('state', $s))
            ->when($data['event'] ?? null, fn ($q, $e) => $q->where('event', $e))
            ->when($data['via'] ?? null, fn ($q, $via) => $via === 'email' ? $q->whereNull('channel_id') : $q->whereNotNull('channel_id'))
            ->latest()
            ->orderByDesc('id')
            ->paginate(self::perPage($request, 50, 200));

        return response()->json([
            'data' => collect($page->items())->map(fn (NotificationDelivery $d) => self::present($d, $request->user())),
            'meta' => ['currentPage' => $page->currentPage(), 'lastPage' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $delivery = self::visible($request)->findOrFail($id);

        return response()->json(self::present($delivery, $request->user()) + ['body' => $delivery->body]);
    }

    /**
     * Sends a failed or skipped email again, for example after a change of the SMTP server.
     * Only the administrator, or the reseller whose server sends the email, can.
     */
    public function retry(Request $request, string $id): JsonResponse
    {
        $scope = MailServerController::scope($request);
        $delivery = self::visible($request)->findOrFail($id);
        // A channel shows its own error and has a test message (NotificationChannelController).
        if ($delivery->channel_id !== null) {
            return response()->json(['message' => 'The panel does not send a message to a channel again. Correct the channel, then send a test message.'], 409);
        }
        $reseller = $delivery->user ? Senders::brandOwner($delivery->user) : null;
        if ($scope && $reseller?->id !== $scope->id) {
            return response()->json(['message' => 'The panel sends this email. Only an administrator can send it again.'], 403);
        }
        if (! in_array($delivery->state, ['failed', 'skipped'], true)) {
            return response()->json(['message' => 'Only a failed or skipped email can be sent again.'], 409);
        }
        // The copy of the email has no secret values, for example the link to set a new password.
        $event = NotificationEvent::tryFrom($delivery->event);
        if ($event && $event->secretVariables()) {
            return response()->json(['message' => 'The panel does not keep the link of this email. The user asks for a new email.'], 409);
        }
        $server = Senders::server($reseller);
        if (! $server) {
            return response()->json(['message' => 'Set up the SMTP server first.'], 409);
        }
        $delivery->update(['state' => 'queued', 'attempts' => 0, 'error' => null, 'sender_id' => $server->customer_id]);
        SendEmailNotification::dispatch($delivery->id);
        Audit::record($request, 'Sent email again', $delivery->subject, $scope?->id);

        return response()->json(self::present($delivery->fresh(), $request->user()));
    }

    /**
     * The emails that the user can see. A sign-in email has the address of the person who
     * signed in, so only that user and the administrators see it. The same rule applies to a
     * message to a personal channel of the user.
     *
     * @return Builder<NotificationDelivery>
     */
    private static function visible(Request $request): Builder
    {
        /** @var User $user */
        $user = $request->user();
        $ids = $user->visibleCustomerIds();

        return NotificationDelivery::query()
            ->when($ids !== null, fn ($q) => $q
                ->whereIn('customer_id', $ids)
                ->where(fn ($q) => $q->whereNotIn('event', [NotificationEvent::NewDeviceSignIn->value, NotificationEvent::SupportSignIn->value])
                    ->orWhere('user_id', $user->id)
                    ->orWhereIn('channel_id', NotificationChannel::where('user_id', $user->id)->select('id'))));
    }

    /** @return array<string, mixed> */
    private static function present(NotificationDelivery $d, User $viewer): array
    {
        $event = NotificationEvent::tryFrom($d->event);

        return [
            'id' => $d->id,
            'event' => $d->event,
            'label' => $event?->label() ?? $d->event,
            'recipient' => $d->recipient,
            'subject' => $d->subject,
            'state' => $d->state,
            // Adversarial review, finding A8-05: the error can have the host and the user name
            // of the SMTP server. Only the owner of that server gets it.
            'error' => $d->error === null ? null : (self::seesError($d, $viewer) ? $d->error : 'The email was not sent. Speak to your provider if this continues.'),
            'attempts' => $d->attempts,
            // Null: the server of the panel. Else the reseller whose server sent it.
            'sentBy' => $d->sender_id ? 'reseller' : 'panel',
            'createdAt' => $d->created_at?->toIso8601String(),
            'sentAt' => $d->sent_at?->toIso8601String(),
            // A message to a chat or webhook channel. Null for an email.
            'channel' => $d->channel ? ['id' => $d->channel->id, 'type' => $d->channel->type, 'name' => $d->channel->name] : null,
        ];
    }

    private static function seesError(NotificationDelivery $d, User $viewer): bool
    {
        // The error of a channel has no address and no token (StrictOutbound).
        return $viewer->isAdministrator() || $d->state === 'skipped' || $d->channel_id !== null
            || ($d->sender_id !== null && $viewer->role === Role::Reseller && $viewer->customer_id === $d->sender_id);
    }
}
