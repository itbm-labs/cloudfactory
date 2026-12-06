<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Models\Mailbox;
use App\Models\MailDomain;
use App\Models\MailSenderRule;
use App\Plans\PlanFeatures;
use App\Services\Audit;
use App\Services\Mail;
use App\Services\MailPolicy;
use App\Validation\Input;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The policy of a mail domain: the catch-all address and the sender rules (App\Services\MailPolicy).
 *
 * - The catch-all address gets the mail for each address of the domain that does not exist.
 * - A sender rule blocks or allows the mail of a sender, for all addresses of the domain or for
 *   one mailbox. A rule of a mailbox comes before a rule of the domain.
 */
class MailPolicyController extends Controller
{
    public function __construct(private MailPolicy $policy) {}

    /**
     * Sets the catch-all address: the local part of an active mailbox or an active alias of the
     * domain. Null turns it off. The same address again also starts a job. The job sends all of
     * the policy of the domain, so it repairs the mail server after a job that failed.
     */
    public function catchAll(Request $request, string $id): JsonResponse
    {
        $domain = $this->domain($request, $id);
        $data = $request->validate(['localPart' => ['present', 'nullable', 'string', Input::rule('mailLocalPart')]]);
        self::refuseChange($domain);
        $to = $data['localPart'];
        $job = Mail::locked($domain->customer, function () use ($domain, $to) {
            $from = $domain->refresh()->catch_all;
            Mail::refuseOpenChange($domain, 'mailDomainId', 'mail domain');
            if ($to !== null) {
                MailPolicy::checkCatchAll($domain, $to);
            }
            $domain->update(['catch_all' => $to]);

            return $this->policy->send($domain, ['catchAll' => ['from' => $from, 'to' => $to]], "Change catch-all address of {$domain->name}");
        });
        Audit::record($request, $to === null ? 'Turned off catch-all address' : 'Set catch-all address', $to === null ? $domain->name : "{$to}@{$domain->name}", $domain->customer_id);

        return response()->json(['mailDomain' => MailDomainController::present($domain), 'job' => new JobResource($job)], 202);
    }

    /** The rules of the domain first, then the rules of each mailbox by its address. */
    public function senderRules(Request $request, string $id): JsonResponse
    {
        $domain = $this->domain($request, $id);
        $rules = MailSenderRule::with('mailbox')->where('mail_domain_id', $domain->id)->get()->each(fn (MailSenderRule $r) => $r->setRelation('domain', $domain));

        return response()->json(['data' => MailPolicy::sorted($rules)->map(fn (MailSenderRule $r) => self::present($r))]);
    }

    /**
     * Adds rules with one action for some senders, for the domain or for one mailbox. Each
     * sender is a mail address, or "@" and a domain for all addresses of that domain.
     */
    public function storeSenderRules(Request $request, string $id): JsonResponse
    {
        $domain = $this->domain($request, $id);
        // The middleware trims each sender. The rule "mailSender" refuses upper-case letters.
        $data = $request->validate([
            'senders' => ['required', 'array', 'min:1', 'max:'.MailSenderRule::MAX_PER_REQUEST],
            'senders.*' => ['string', 'distinct', Input::rule('mailSender')],
            'action' => ['required', Rule::in([MailSenderRule::BLOCK, MailSenderRule::ALLOW])],
            'mailboxId' => ['sometimes', 'nullable', 'string'],
        ], [
            'senders.required' => 'Enter one or more senders.',
            'senders.max' => 'Add at most '.MailSenderRule::MAX_PER_REQUEST.' senders in one request.',
            'senders.*.distinct' => 'This sender is in the list two times.',
        ]);
        self::refuseChange($domain);
        $senders = array_values($data['senders']);
        [$rules, $job] = Mail::locked($domain->customer, function () use ($domain, $data, $senders) {
            // A transfer of a website can give the mail domain to a different customer. The lock
            // on the customer waits for it (WebsiteTransfer).
            if (MailDomain::whereKey($domain->id)->value('customer_id') !== $domain->customer_id) {
                throw ValidationException::withMessages(['mailDomainId' => 'The mail domain went to a different customer. Reload the page and try again.']);
            }
            Mail::refuseOpenChange($domain, 'mailDomainId', 'mail domain');
            $mailbox = null;
            if (($data['mailboxId'] ?? null) !== null) {
                $mailbox = Mailbox::where('mail_domain_id', $domain->id)->whereNotIn('status', [MailDomain::REMOVING, MailDomain::FAILED])->find($data['mailboxId']);
                if (! $mailbox) {
                    throw ValidationException::withMessages(['mailboxId' => 'Choose a mailbox of this domain.']);
                }
            }
            self::checkSenders($domain, $mailbox, $senders);
            $rules = array_map(fn (string $sender) => MailSenderRule::create([
                'customer_id' => $domain->customer_id, 'mail_domain_id' => $domain->id, 'mailbox_id' => $mailbox?->id,
                'sender' => $sender, 'action' => $data['action'],
            ])->setRelation('domain', $domain)->setRelation('mailbox', $mailbox), $senders);
            $job = $this->policy->send($domain, ['added' => array_map(fn (MailSenderRule $r) => $r->id, $rules)], "Add sender rules of {$domain->name}");

            return [$rules, $job];
        });
        Audit::record($request, 'Added sender rules', Str::limit($rules[0]->address().' '.$data['action'].' '.implode(', ', $senders), 250), $domain->customer_id);

        return response()->json(['senderRules' => array_map(fn (MailSenderRule $r) => self::present($r), $rules), 'job' => new JobResource($job)], 202);
    }

    public function destroySenderRule(Request $request, string $id): JsonResponse
    {
        $ids = $request->user()->visibleCustomerIds();
        $rule = MailSenderRule::with(['domain.server', 'domain.customer.plan', 'mailbox'])->when($ids !== null, fn (Builder $q) => $q->whereIn('customer_id', $ids))->findOrFail($id);
        $domain = $rule->domain;
        // Like the removal of an alias: a suspended customer or a plan with no email can
        // remove a rule.
        self::refuseInactive($domain);
        $target = $rule->address().' '.$rule->action.' '.$rule->sender;
        $job = Mail::locked($domain->customer, function () use ($domain, $rule) {
            Mail::refuseOpenChange($domain, 'mailDomainId', 'mail domain');
            $removed = Arr::only($rule->getAttributes(), ['id', 'customer_id', 'mail_domain_id', 'mailbox_id', 'sender', 'action', 'created_at']);
            $rule->delete();

            return $this->policy->send($domain, ['removed' => [$removed]], "Remove sender rule of {$domain->name}");
        });
        Audit::record($request, 'Removed sender rule', $target, $domain->customer_id);

        return response()->json(['job' => new JobResource($job)], 202);
    }

    /** A mail domain that the user can see. */
    private function domain(Request $request, string $id): MailDomain
    {
        $ids = $request->user()->visibleCustomerIds();

        return MailDomain::with(['server', 'customer.plan'])->when($ids !== null, fn (Builder $q) => $q->whereIn('customer_id', $ids))->findOrFail($id);
    }

    /**
     * Refuses a change of the policy for a suspended customer, a plan with no email, or a
     * domain that is not active on the mail server.
     *
     * @throws ValidationException
     */
    private static function refuseChange(MailDomain $domain): void
    {
        abort_if($domain->customer->isSuspended(), 409, 'This customer is suspended. Lift the suspension before you change the mail domain.');
        PlanFeatures::requireFor($domain->customer, 'email');
        self::refuseInactive($domain);
    }

    /**
     * Refuses a change of the policy of a domain that is not active on the mail server.
     *
     * @throws ValidationException
     */
    private static function refuseInactive(MailDomain $domain): void
    {
        if ($domain->status !== MailDomain::ACTIVE) {
            throw ValidationException::withMessages(['mailDomainId' => match ($domain->status) {
                MailDomain::PENDING => 'The panel adds this mail domain. Wait until it is complete.',
                MailDomain::REMOVING => 'The panel removes this mail domain.',
                default => 'This mail domain is not on the mail server.',
            }]);
        }
    }

    /**
     * Refuses a sender that has a rule for the same address already, a key that is too long
     * for the agent, and more rules than a domain can have.
     *
     * @param  list<string>  $senders
     *
     * @throws ValidationException
     */
    private static function checkSenders(MailDomain $domain, ?Mailbox $mailbox, array $senders): void
    {
        $address = ($mailbox?->local_part ?? '').'@'.$domain->name;
        $existing = MailSenderRule::where('mail_domain_id', $domain->id)->where('mailbox_id', $mailbox?->id)->pluck('sender')->all();
        $errors = [];
        foreach ($senders as $i => $sender) {
            if (in_array($sender, $existing, true)) {
                $errors["senders.{$i}"] = "There is a rule for {$sender} already. Remove it first.";
            } elseif (strlen($address) + 1 + strlen($sender) > MailSenderRule::MAX_KEY) {
                $errors["senders.{$i}"] = 'This sender is too long for this address.';
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        if (MailSenderRule::where('mail_domain_id', $domain->id)->count() + count($senders) > MailSenderRule::MAX_PER_DOMAIN) {
            throw ValidationException::withMessages(['senders' => 'A mail domain has at most '.MailSenderRule::MAX_PER_DOMAIN.' sender rules.']);
        }
    }

    public static function present(MailSenderRule $r): array
    {
        return [
            'id' => $r->id,
            'mailDomainId' => $r->mail_domain_id,
            // Null: the rule is for all addresses of the domain.
            'mailboxId' => $r->mailbox_id,
            // The address of the mailbox, or "@" and the domain.
            'address' => $r->address(),
            'sender' => $r->sender,
            'action' => $r->action,
            'createdAt' => $r->created_at?->toIso8601String(),
        ];
    }
}
