<?php

namespace App\Http\Controllers\Api;

use App\Enums\AgentAction;
use App\Enums\Role;
use App\Enums\WebsiteStatus;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Domain;
use App\Models\Plan;
use App\Models\User;
use App\Models\Website;
use App\Plans\MailTotals;
use App\Plans\PlanAccess;
use App\Plans\ResellerPlanFit;
use App\Plans\TreeTotals;
use App\Services\Audit;
use App\Services\Branding;
use App\Services\DatabaseServers;
use App\Services\Dns\Zones;
use App\Services\DomainPolicy;
use App\Services\EdgePages;
use App\Services\JobDispatcher;
use App\Services\MailLimits;
use App\Services\Networks;
use App\Services\Notifications\Notifier;
use App\Services\PanelCertificate;
use App\Services\Plugins\Hooks;
use App\Services\SessionAccess;
use App\Services\Storage\StorageLimits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** FR-102 and FR-106: resellers make website owners, set their limits and set their brand. */
class CustomerController extends Controller
{
    public function __construct(private JobDispatcher $jobs) {}

    public function index(Request $request): JsonResponse
    {
        $ids = $request->user()->visibleCustomerIds();

        // The reseller is only for resellerName.
        return response()->json(['data' => Customer::with('reseller:id,name')->withCount(['websites', 'databaseServers'])
            ->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))
            ->orderBy('name')->get()->map(fn (Customer $c) => self::present($c))]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->role === Role::Owner) {
            return response()->json(['message' => 'Website owners cannot add customers.'], 403);
        }
        UserController::normalEmail($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'email' => ['required', 'string', 'email', 'max:255'],
            // An administrator adds customers of the panel. A reseller adds a customer directly
            // below itself, also a reseller (docs/resellers.md).
            'role' => ['required', Rule::in(['reseller', 'owner'])],
            'planId' => ['required', 'string', 'exists:plans,id'],
            // Audit finding B5: also make the first user of the customer, with the email of
            // the customer. The answer then has the temporary password of that user.
            'createUser' => ['sometimes', 'boolean'],
        ]);
        $createUser = (bool) ($data['createUser'] ?? false);
        if ($createUser) {
            $token = $user->currentAccessToken();
            if (! $token || ! $token->can('users:write')) {
                return response()->json(['message' => 'The token does not have the users:write scope.'], 403);
            }
            $request->validate(['email' => ['max:255', Rule::unique('users', 'email')]], ['email.unique' => 'A user with this email exists already.']);
        }
        self::checkPlan($user, $data['planId'], $user->role === Role::Reseller ? $user->customer_id : null);
        app(Hooks::class)->check('customer.creating', [
            'name' => $data['name'], 'email' => $data['email'], 'role' => $data['role'], 'planId' => $data['planId'],
            'resellerId' => $user->role === Role::Reseller ? $user->customer_id : null,
        ], $user);
        [$customer, $account, $password] = DB::transaction(function () use ($data, $user, $createUser) {
            $customer = Customer::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'role' => $data['role'],
                'plan_id' => $data['planId'],
                'reseller_id' => $user->role === Role::Reseller ? $user->customer_id : null,
            ]);

            return [$customer, ...($createUser ? UserController::make($data['name'], $data['email'], $customer) : [null, null])];
        });
        Audit::record($request, 'Created customer', $customer->name, $customer->id);
        if ($account) {
            Audit::record($request, 'Created user', $account->email, $customer->id);
        }

        return response()->json(self::present($customer) + ($account ? ['user' => UserController::present($account) + ['temporaryPassword' => $password]] : []), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $customer = $this->find($request, $id);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:200'],
            'planId' => ['sometimes', 'string', 'exists:plans,id'],
            'suspended' => ['sometimes', 'boolean'],
            'branding' => ['sometimes', 'array'],
            ...Branding::rules('branding.'),
            'branding.panelDomain' => ['sometimes', 'nullable', 'regex:'.WebsiteController::DOMAIN],
            'branding.nameServers' => ['sometimes', 'nullable', 'array', 'max:10'],
            'branding.nameServers.*' => ['distinct', 'regex:'.WebsiteController::DOMAIN],
            'branding.mailHost' => ['sometimes', 'nullable', 'regex:'.WebsiteController::DOMAIN],
            'allowedPlanIds' => ['sometimes', 'array'],
            'allowedPlanIds.*' => ['string', 'distinct', 'exists:plans,id'],
        ], [
            'branding.panelDomain.regex' => 'Enter a domain in lower-case letters, for example panel.agency.example.',
            'branding.nameServers.*.regex' => 'Enter a host name in lower-case letters, for example ns1.agency.example.',
            'branding.nameServers.*.distinct' => 'Give a different host name to each name server.',
            'branding.mailHost.regex' => 'Enter a host name in lower-case letters, for example mail.agency.example.',
        ]);
        $user = $request->user();
        // Adversarial review, finding A1-01: the rule "boolean" also accepts 0, "0", 1 and
        // "1". The code below uses one real boolean value.
        if (array_key_exists('suspended', $data)) {
            $data['suspended'] = filter_var($data['suspended'], FILTER_VALIDATE_BOOLEAN);
        }
        // Adversarial review, finding A1-08: a website owner cannot change a customer, and a
        // customer cannot change its own record. A reseller can change only its own brand.
        if ($user->role === Role::Owner) {
            return response()->json(['message' => 'Website owners cannot change customers.'], 403);
        }
        if ($customer->id === $user->customer_id && array_diff(array_keys($data), ['branding'])) {
            return response()->json(['message' => 'You cannot change your own name, plan, allowed plans or status.'], 403);
        }
        // Only the direct reseller is the provider of the customer: it gives the plan and sets the
        // suspension. A reseller further up suspends the reseller between them. Thus each plan
        // comes from the plans of the provider, and a reseller below cannot lift a suspension
        // that a reseller above set.
        $changesPlan = isset($data['planId']) && $data['planId'] !== $customer->plan_id;
        $changesSuspension = isset($data['suspended']) && $data['suspended'] !== (bool) $customer->suspended;
        if ($user->role === Role::Reseller && $customer->reseller_id !== $user->customer_id && ($changesPlan || $changesSuspension)) {
            return response()->json(['message' => 'Only the direct reseller of this customer can change its plan or its suspension.'], 403);
        }
        // R-07: an administrator, or the direct reseller, sets the plans that a reseller can give.
        // A reseller can allow only the plans that it can give itself. An administrator can allow
        // a plan for a sub-reseller only when the reseller above can give it: allowedPlanIds()
        // ignores each other plan (docs/resellers.md#plans).
        if (isset($data['allowedPlanIds'])) {
            if ($customer->role !== 'reseller') {
                return response()->json(['message' => 'Only a reseller has allowed plans.'], 403);
            }
            if (! $user->isAdministrator() && $customer->reseller_id !== $user->customer_id) {
                return response()->json(['message' => 'Only an administrator or the direct reseller of this customer can set the plans that it can give.'], 403);
            }
            $givable = $user->isAdministrator() ? null : $user->customer->givablePlanIds();
            $above = $user->isAdministrator() && $customer->reseller !== null ? $customer->reseller : null;
            $aboveGivable = $above?->givablePlanIds();
            foreach ($data['allowedPlanIds'] as $i => $planId) {
                if ($givable !== null && ! in_array($planId, $givable, true)) {
                    throw ValidationException::withMessages(["allowedPlanIds.{$i}" => 'Select a plan that you can give to your customers.']);
                }
                PlanAccess::refuseOutside($planId, $customer->id, "allowedPlanIds.{$i}");
                if ($above !== null && ! in_array($planId, $aboveGivable, true)) {
                    $name = Plan::whereKey($planId)->value('name');
                    throw ValidationException::withMessages(["allowedPlanIds.{$i}" => "{$above->name} cannot give the {$name} plan. Add the plan to the allowed plans of {$above->name} first."]);
                }
            }
        }
        if ($changesPlan) {
            self::checkPlan($user, $data['planId'], $customer->reseller_id);
        }
        // R-06: a reseller cannot lift a suspension that an administrator set.
        if (($data['suspended'] ?? null) === false && $customer->suspended && $customer->suspended_by === 'administrator' && ! $user->isAdministrator()) {
            return response()->json(['message' => 'An administrator suspended this customer. Only an administrator can lift the suspension.'], 403);
        }
        // CF-20: the brand is for resellers. An administrator or the reseller itself sets it.
        if (isset($data['branding'])) {
            if ($customer->role !== 'reseller') {
                return response()->json(['message' => 'Only a reseller has a brand.'], 403);
            }
            if (! $user->isAdministrator() && $customer->id !== $user->customer_id) {
                return response()->json(['message' => 'Only the reseller itself or an administrator can change its brand.'], 403);
            }
            $data['branding'] = $this->checkBrand($data['branding'], $customer, $user);
        }
        $suspension = [];
        $takeOver = [];
        if (isset($data['suspended']) && $data['suspended'] !== (bool) $customer->suspended) {
            $suspension = ['suspended' => $data['suspended'], 'suspended_by' => $data['suspended'] ? ($user->isAdministrator() ? 'administrator' : 'reseller') : null];
        } elseif (($data['suspended'] ?? false) && $user->isAdministrator() && $customer->suspended_by !== 'administrator') {
            // An administrator suspends a customer that its reseller suspended before: the
            // reseller can then no longer lift the suspension.
            $takeOver = ['suspended_by' => 'administrator'];
        }
        $brandBefore = $customer->branding ?? [];
        // A new plan must have space for what the customer has. The check and the change are in
        // one transaction with the locks of the limit checks (Customer::lockForLimits), so that a
        // website, a database server or a mailbox that a different request makes at the same
        // time cannot pass against the old plan. The lock of the new plan stops a change of its
        // values or its deletion until the customer has it (PlanController).
        DB::transaction(function () use ($customer, $data, $changesPlan, $suspension, $takeOver) {
            if ($changesPlan) {
                Customer::lockForLimits($customer->id);
                self::checkPlanHasSpace($customer, self::lockPlan($data['planId']));
            }
            $customer->update(array_filter([
                'name' => $data['name'] ?? null,
                'plan_id' => $data['planId'] ?? null,
                'branding' => isset($data['branding']) ? self::mergeBrand($customer->branding ?? [], $data['branding']) : null,
                'plan_ids' => isset($data['allowedPlanIds']) ? array_values($data['allowedPlanIds']) : null,
            ], fn ($v) => $v !== null) + $suspension + $takeOver);
        });
        // CF-08: a suspension takes effect at once.
        if ($data['suspended'] ?? false) {
            $customer->revokeTokens();
        }
        if ($suspension) {
            $this->applySuspension($customer->fresh());
            app(Notifier::class)->suspension($customer->fresh(), $suspension['suspended']);
        }
        if (isset($data['branding'])) {
            $this->brandChanged($brandBefore, $customer->fresh());
        }
        // The plan gives the sending limits of the mail. The plan of a reseller also limits the
        // customers below it.
        if ($changesPlan) {
            app(MailLimits::class)->syncCustomers($customer->treeIds());
        }
        Audit::record($request, 'Changed customer', $customer->name, $customer->id);

        return response()->json(self::present($customer->fresh()));
    }

    /**
     * A suspension stops the websites of the customer, and of the customers below a reseller. When
     * it ends, only the websites that the suspension stopped start again.
     *
     * Audit finding F05: a suspension also turns off the SFTP access of each website, and the
     * agent stops the open SFTP sessions. Before, a suspended customer could still change its
     * files with SFTP. When the suspension ends, the websites that had SFTP get it again, with
     * the same keys.
     */
    private function applySuspension(Customer $customer): void
    {
        $ids = Customer::whereIn('id', $customer->treeIds())->get()
            // A customer below the reseller stays stopped while it, or a reseller between them,
            // is still suspended.
            ->filter(fn (Customer $c) => $customer->suspended || ! $c->isSuspended())
            ->pluck('id');
        $websites = Website::with('server')->whereIn('customer_id', $ids)->get();
        foreach ($websites as $website) {
            // A website that moves to a different server gets the suspension when the move is
            // complete (JobOutcome).
            if ($website->status !== WebsiteStatus::Moving) {
                self::applySuspensionTo($this->jobs, $website, $customer->suspended);
            }
        }
    }

    /** Stops or starts one website, and turns its SFTP access off or on, for a suspension. */
    public static function applySuspensionTo(JobDispatcher $jobs, Website $website, bool $suspended): void
    {
        if ($suspended && in_array($website->status, [WebsiteStatus::Running, WebsiteStatus::Starting], true)) {
            $website->update(['status' => WebsiteStatus::Stopping, 'stopped_by_suspension' => true]);
            $jobs->dispatch($website->server, AgentAction::SetWebsitePower, ['websiteId' => $website->id, 'unixUser' => $website->unix_user, 'power' => 'stop'], "Stop {$website->name} (suspended)", $website);
        } elseif (! $suspended && $website->stopped_by_suspension && $website->status === WebsiteStatus::Failed) {
            // The panel could not make this website, so it has no container to start.
            $website->update(['stopped_by_suspension' => false]);
        } elseif (! $suspended && $website->stopped_by_suspension) {
            $website->update(['status' => WebsiteStatus::Starting, 'stopped_by_suspension' => false]);
            $jobs->dispatch($website->server, AgentAction::SetWebsitePower, ['websiteId' => $website->id, 'unixUser' => $website->unix_user, 'power' => 'start'], "Start {$website->name} (suspension ended)", $website);
        }
        EdgePages::suspensionChanged($jobs, $website);
        // The result of the job records the new SFTP state of the website (JobOutcome). The
        // keys and the SSH shell stay in the panel, so that the owner does not set them again.
        // The agent ignores the shell while SFTP is off, so the job of the suspension keeps it.
        $sftp = JobDispatcher::sftpPayload($website);
        if ($suspended && $website->sftp_enabled) {
            $website->update(['sftp_closed_by_suspension' => true]);
            $jobs->dispatch($website->server, AgentAction::SetSftp, ['enabled' => false] + $sftp, "Turn off SFTP access of {$website->name} (suspended)", $website);
        } elseif (! $suspended && $website->sftp_closed_by_suspension) {
            $website->update(['sftp_closed_by_suspension' => false]);
            if (($website->sftp_keys ?? []) !== [] && $website->status !== WebsiteStatus::Failed) {
                // SFTP goes on again: a plan or an image that does not allow the shell now turns it off.
                $sftp['shell'] = $sftp['shell'] && SessionAccess::allowsShell($website);
                $jobs->dispatch($website->server, AgentAction::SetSftp, ['enabled' => true] + $sftp, "Turn on SFTP access of {$website->name} (suspension ended)", $website);
            }
        }
    }

    /**
     * Checks the new fields of the brand of a reseller, and gives them in the form that the
     * panel keeps. A null value removes the field.
     *
     * @param  array<string, mixed>  $brand
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function checkBrand(array $brand, Customer $reseller, User $user): array
    {
        $before = $reseller->branding ?? [];
        $brand = array_intersect_key($brand, array_flip(['name', 'colour', 'logo', 'supportEmail', 'theme', 'locale', 'panelDomain', 'nameServers', 'mailHost']));
        foreach (['panelDomain', 'mailHost'] as $field) {
            if (isset($brand[$field])) {
                $brand[$field] = strtolower($brand[$field]);
            }
        }
        if (isset($brand['logo'])) {
            $brand['logo'] = Branding::logo($brand['logo'], 'branding.logo');
        }
        if (isset($brand['panelDomain']) && $brand['panelDomain'] !== ($before['panelDomain'] ?? null)) {
            $this->checkPanelDomain($brand['panelDomain'], $reseller, $user);
        }
        if (isset($brand['mailHost']) && $brand['mailHost'] !== ($before['mailHost'] ?? null)) {
            $this->checkBrandHost($brand['mailHost'], 'branding.mailHost', $reseller, $user);
        }
        if (array_key_exists('nameServers', $brand)) {
            $names = array_values(array_map('strtolower', $brand['nameServers'] ?? []));
            $panel = Zones::nameServers();
            if ($names !== [] && $panel === []) {
                throw ValidationException::withMessages(['branding.nameServers' => 'The panel has no DNS server, so it has no name servers to give your names to.']);
            }
            if ($names !== [] && count($names) !== count($panel)) {
                throw ValidationException::withMessages(['branding.nameServers' => 'Give '.count($panel).' host names: one for each name server of the panel.']);
            }
            foreach ($names as $i => $name) {
                if (! in_array($name, $before['nameServers'] ?? [], true)) {
                    $this->checkBrandHost($name, "branding.nameServers.{$i}", $reseller, $user);
                }
            }
            $brand['nameServers'] = $names === [] ? null : $names;
        }

        return $brand;
    }

    /**
     * Merges the new fields of a brand into the brand. A null value removes the field.
     *
     * @return array<string, mixed>
     */
    private static function mergeBrand(array $before, array $changes): array
    {
        return array_filter([...$before, ...$changes], fn ($v) => $v !== null && $v !== '');
    }

    /**
     * After a change of a brand: the agent on the panel server gets the new panel domains, and
     * the zones of the reseller and its customers get the new name servers.
     */
    private function brandChanged(array $before, Customer $reseller): void
    {
        $after = $reseller->branding ?? [];
        if (($before['panelDomain'] ?? null) !== ($after['panelDomain'] ?? null)) {
            Branding::syncPanelDomains($this->jobs);
        }
        if (($before['nameServers'] ?? null) !== ($after['nameServers'] ?? null)) {
            app(Zones::class)->resellerNameServersChanged($reseller);
        }
        EdgePages::brandChanged($reseller, $before, $after, $this->jobs);
    }

    /**
     * A host name of a brand, for example a name server or the mail host. It must not be
     * reserved, and the reseller must prove that it controls the name, as for a panel domain.
     */
    private function checkBrandHost(string $name, string $field, Customer $reseller, User $user): void
    {
        $policy = app(DomainPolicy::class);
        if ($policy->isReserved($name, $reseller->id)) {
            throw ValidationException::withMessages([$field => 'This name is reserved or in use.']);
        }
        if (! $policy->preVerified($user, $reseller->id, $name) && ! $policy->proves($reseller->id, $name)) {
            throw ValidationException::withMessages([$field => "Prove that you control {$name}. Add a TXT record _cloudfactory-challenge.{$name} with the value {$policy->claimToken($reseller->id, $name)}, and then save again. DNS changes can take some minutes."]);
        }
    }

    /**
     * A reseller panel domain must not be reserved, and must not be a domain of a website of a
     * different customer (CF-03, CF-20). R-03: a reseller must also prove that it controls the
     * domain, with a verified domain of its own or a DNS TXT record.
     */
    private function checkPanelDomain(string $domain, Customer $reseller, User $user): void
    {
        $policy = app(DomainPolicy::class);
        $inUse = Domain::where('name', $domain)->whereHas('website', fn ($q) => $q->where('customer_id', '!=', $reseller->id))->exists();
        if ($policy->isReserved($domain, $reseller->id) || $inUse) {
            throw ValidationException::withMessages(['branding.panelDomain' => 'This domain is reserved or in use.']);
        }
        if (! $policy->preVerified($user, $reseller->id, $domain) && ! $policy->proves($reseller->id, $domain)) {
            throw ValidationException::withMessages(['branding.panelDomain' => "Prove that you control this domain. Add a TXT record _cloudfactory-challenge.{$domain} with the value {$policy->claimToken($reseller->id, $domain)}, and then save again. DNS changes can take some minutes."]);
        }
    }

    /**
     * R-07: a reseller gives its customers only the plans that it can give (Customer::
     * givablePlanIds): its own plan, its allowed plans and the plans that it made. A plan of a
     * reseller is only for the customers below that reseller, also when an administrator selects
     * it. $resellerId is the reseller of the customer.
     *
     * @throws ValidationException
     */
    private static function checkPlan(User $user, string $planId, ?string $resellerId): void
    {
        if ($user->role === Role::Reseller && ! in_array($planId, $user->customer->givablePlanIds(), true)) {
            throw ValidationException::withMessages(['planId' => 'Select a plan that you can give to your customers.']);
        }
        PlanAccess::refuseOutside($planId, $resellerId, 'planId');
    }

    /**
     * The plan with a lock until the end of the transaction. A plan that a different request
     * deleted is an error on planId.
     *
     * @throws ValidationException
     */
    private static function lockPlan(string $id): Plan
    {
        return Plan::whereKey($id)->lockForUpdate()->first()
            ?? throw ValidationException::withMessages(['planId' => 'The selected plan does not exist.']);
    }

    /**
     * Audit finding R6: a customer cannot move to a plan that allows fewer websites, database
     * servers, mailboxes, DNS zones or named networks, or less mail storage, than the customer
     * has. For a reseller, those of all customers below it count too, at all depths. The caller
     * holds the locks of Customer::lockForLimits().
     *
     * @throws ValidationException
     */
    private static function checkPlanHasSpace(Customer $customer, Plan $plan): void
    {
        $websites = TreeTotals::websites($customer);
        if ($websites > $plan->websites) {
            throw ValidationException::withMessages(['planId' => "The {$plan->name} plan allows {$plan->websites} websites. {$customer->name} has {$websites}."]);
        }
        $databaseServers = DatabaseServers::countFor($customer);
        if ($databaseServers > $plan->database_servers) {
            throw ValidationException::withMessages(['planId' => "The {$plan->name} plan allows {$plan->database_servers} database servers. {$customer->name} has {$databaseServers}."]);
        }
        // The mailboxes that count against the plan: for a reseller, also those of the customers below it.
        $mailboxes = MailTotals::countFor($customer);
        if ($mailboxes > $plan->mailboxes) {
            throw ValidationException::withMessages(['planId' => "The {$plan->name} plan allows {$plan->mailboxes} mailboxes. {$customer->name} has {$mailboxes}."]);
        }
        if (MailTotals::storageFor($customer) > $plan->mail_storage_bytes) {
            throw ValidationException::withMessages(['planId' => "The mailboxes of {$customer->name} are larger than the mail storage of the {$plan->name} plan."]);
        }
        StorageLimits::checkPlanHasSpace($customer, $plan);
        $zones = Zones::countFor($customer);
        if ($zones > $plan->dns_zones) {
            throw ValidationException::withMessages(['planId' => "The {$plan->name} plan allows {$plan->dns_zones} DNS ".($plan->dns_zones === 1 ? 'zone' : 'zones').". {$customer->name} has {$zones}."]);
        }
        $networks = Networks::countFor($customer);
        if ($networks > (int) $plan->networks) {
            throw ValidationException::withMessages(['planId' => "The {$plan->name} plan allows {$plan->networks} named ".($plan->networks === 1 ? 'network' : 'networks').". {$customer->name} has {$networks}."]);
        }
        // The plans that a reseller made must fit in its new plan.
        ResellerPlanFit::checkNewPlanOf($customer, $plan, 'planId');
    }

    private function find(Request $request, string $id): Customer
    {
        $customer = Customer::findOrFail($id);
        abort_unless($request->user()->canSeeCustomer($customer->id), 404);

        return $customer;
    }

    public static function present(Customer $c): array
    {
        return [
            'id' => $c->id,
            'name' => $c->name,
            'email' => $c->email,
            'role' => $c->role,
            'planId' => $c->plan_id,
            'resellerId' => $c->reseller_id,
            'resellerName' => $c->reseller?->name,
            'branding' => $c->branding,
            // White label: the state of the certificate of the panel domain of a reseller, and
            // the brand that the reseller and its customers see.
            'brandStatus' => $c->role === 'reseller' ? [
                'certificate' => Branding::certificateOf($c->branding['panelDomain'] ?? null),
                // The domain of the panel: a CNAME record of the reseller panel domain can point to it.
                'panelDomain' => PanelCertificate::domain(),
                // The name servers of the panel and their addresses. Each host name of the
                // reseller needs the same A and AAAA records.
                'panelNameServers' => Zones::nameServers(),
                'nameServerAddresses' => Zones::servers()->unique('dns_name')
                    ->mapWithKeys(fn ($s) => [$s->dns_name => array_values($s->addresses ?? [])])->all(),
            ] : null,
            'allowedPlanIds' => $c->role === 'reseller' ? $c->allowedPlanIds() : null,
            'suspended' => $c->suspended,
            'suspendedBy' => $c->suspended_by,
            'websites' => $c->websites_count ?? null,
            'databaseServers' => $c->database_servers_count ?? null,
            'createdAt' => $c->created_at?->toIso8601String(),
        ];
    }
}
