<?php

namespace App\Http\Controllers\Api;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Models\DeletedMailbox;
use App\Models\MailboxSnapshot;
use App\Plans\PlanFeatures;
use App\Services\Audit;
use App\Services\MailboxRestore;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * G15: the deleted mailboxes that a user can restore while their backups stay
 * (docs/installation.md#restore-a-deleted-mailbox). A restored mailbox gets a new password. The
 * owner can restore a mailbox when the plan has the switch "self_restore".
 */
class DeletedMailboxController extends Controller
{
    public function __construct(private MailboxRestore $restore) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate(['customerId' => ['nullable', 'string'], 'domainId' => ['nullable', 'string']]);
        $deleted = $this->visible($request)
            ->when($request->query('customerId'), fn (Builder $q, $id) => $q->where('customer_id', $id))
            ->when($request->query('domainId'), fn (Builder $q, $id) => $q->where('mail_domain_id', $id))
            ->where('remove_after', '>', now())->with('customer')->latest('deleted_at')->limit(200)->get();
        $newest = MailboxSnapshot::whereIn('mailbox_id', $deleted->pluck('id'))->orderByDesc('created_at')->get()->unique('mailbox_id')->keyBy('mailbox_id');

        return response()->json(['data' => $deleted->map(fn (DeletedMailbox $d) => [
            'id' => $d->id,
            'address' => $d->address,
            'domainId' => $d->mail_domain_id,
            'customerId' => $d->customer_id,
            'customerName' => $d->customer?->name,
            'quotaBytes' => (int) ($d->record['quotaBytes'] ?? 0),
            // The private key keeps the password from before the removal.
            'encrypted' => ($d->record['publicKey'] ?? null) !== null,
            // The newest backup: a restore has its messages.
            'backupAt' => $newest->get($d->id)?->created_at?->toIso8601String(),
            'messages' => $newest->get($d->id)?->messages,
            'deletedAt' => $d->deleted_at->toIso8601String(),
            'removeAfter' => $d->remove_after->toIso8601String(),
            'canRestore' => $request->user()->role !== Role::Owner || ($d->customer && PlanFeatures::allows($d->customer, 'self_restore')),
        ])->values()]);
    }

    public function restore(Request $request, string $id): JsonResponse
    {
        $deleted = $this->visible($request)->with('customer')->findOrFail($id);
        PlanFeatures::requireForOwner($request->user(), $deleted->customer, 'self_restore');
        abort_unless($request->user()->tokenCan('mail:write'), 403, 'This restore needs a token with the scope mail:write.');
        ['mailbox' => $mailbox, 'password' => $password, 'job' => $job] = $this->restore->start($deleted);
        Audit::record($request, 'Restored deleted mailbox', $mailbox->address(), $mailbox->customer_id);

        // The new password is in this reply only.
        return response()->json(['mailbox' => MailboxController::present($mailbox), 'password' => $password, 'job' => new JobResource($job)], 202);
    }

    private function visible(Request $request): Builder
    {
        $ids = $request->user()->visibleCustomerIds();

        return DeletedMailbox::query()->when($ids !== null, fn (Builder $q) => $q->whereIn('customer_id', $ids));
    }
}
