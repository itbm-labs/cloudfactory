<?php

namespace App\Http\Controllers\Api;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Http\Resources\WebsiteResource;
use App\Models\Customer;
use App\Services\Audit;
use App\Services\Plugins\Events;
use App\Services\Plugins\Hooks;
use App\Services\WebsiteTransfer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * G33: gives a website to a different customer (a transfer, docs/installation.md). Only an
 * administrator, or a reseller with the two customers below it, can transfer a website. A move
 * to a different server is WebsiteController::move.
 */
class WebsiteTransferController extends Controller
{
    use Concerns;

    public function __construct(private WebsiteTransfer $transfer) {}

    public function store(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->isAdministrator() || $user->role === Role::Reseller, 403, 'Only an administrator or a reseller can transfer a website to a different customer.');
        $data = $request->validate([
            'customerId' => ['required', 'string', 'exists:customers,id'],
            'planId' => ['sometimes', 'nullable', 'string', 'exists:plans,id'],
        ]);
        // A reseller sees only the websites of the customers below it.
        $website = $this->findWebsite($request, $id);
        $to = Customer::with('plan')->findOrFail($data['customerId']);
        abort_unless($user->canSeeCustomer($to->id), 403, 'You can transfer a website only to a customer that you control.');
        // The account of the reseller is not below it. Its plans come from its provider.
        abort_if(! $user->isAdministrator() && in_array($user->customer_id, [$website->customer_id, $to->id], true), 403,
            'A reseller can transfer a website only between the customers below it.');
        $from = $website->customer;
        [$plan, $moving] = $this->transfer->prepare($user, $website, $to, $data['planId'] ?? null);
        // A transfer moves the data of more areas than the websites.
        foreach (['databases' => ['database servers', $moving['databaseServers']], 'mail' => ['mail domains', $moving['mailDomains']], 'dns' => ['DNS zones', $moving['zones']]] as $area => [$noun, $items]) {
            abort_if($items->isNotEmpty() && ! $user->tokenCan("{$area}:write"), 403, "This transfer moves {$noun}. It needs a token with the scope {$area}:write.");
        }
        $data = ['id' => $website->id, 'name' => $website->name, 'fromCustomerId' => $from->id, 'toCustomerId' => $to->id, 'planId' => $moving['plan']->id];
        // The plugins with the before hook can refuse the transfer.
        app(Hooks::class)->check('website.transferring', $data, $user);

        // The transfer checks the old customer again with the locks.
        [$website, $jobs, $moved, $from] = $this->transfer->run($user, $website, $to, $plan);
        // Each customer sees the transfer in its audit log. An entry names the other customer
        // only when the readers of that log know it (auditTarget).
        Audit::record($request, 'Transferred website', self::auditTarget($website->name, $from, $to, $from), $from->id);
        Audit::record($request, 'Transferred website', self::auditTarget($website->name, $from, $to, $to), $to->id);
        Events::emit(Events::WEBSITE_TRANSFERRED, [...$data, 'fromCustomerId' => $from->id, 'planId' => $website->plan_id, 'pluginId' => $user->plugin_id]);

        return response()->json([
            'website' => new WebsiteResource($website),
            'moved' => $moved,
            'jobs' => array_map(fn ($job) => new JobResource($job), $jobs),
        ], 202);
    }

    /**
     * The target of the audit entry in the log of $reader, the old or the new customer. The
     * users of that customer and the resellers above it read the log. They all know the other
     * customer only when it is below $reader or is its direct reseller (ProviderNames::knows).
     * Else the entry says "a different account": a transfer between two branches does not tell
     * the name of a customer in the other branch.
     */
    private static function auditTarget(string $website, Customer $from, Customer $to, Customer $reader): string
    {
        $other = $reader->is($from) ? $to : $from;
        if ($other->id === $reader->reseller_id || in_array($other->id, $reader->treeIds(), true)) {
            return "{$website} from {$from->name} to {$to->name}";
        }

        return $reader->is($from) ? "{$website} from {$from->name} to a different account" : "{$website} from a different account to {$to->name}";
    }
}
