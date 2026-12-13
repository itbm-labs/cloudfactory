<?php

namespace App\Http\Controllers\Api;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Database;
use App\Models\User;
use App\Models\Website;
use App\Plans\MailTotals;
use App\Plans\PlanAccess;
use App\Plans\TreeTotals;
use App\Services\DatabaseServers;
use App\Services\Dns\Zones;
use App\Services\Networks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The account of the signed-in user: the customer, its plan, how much of the plan it uses, who
 * gives the service, and who can sign in. An owner sees this instead of the list of customers
 * and plans, which is for resellers and administrators.
 */
class AccountController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $customer = $user->customer;
        if (! $customer) {
            // An administrator belongs to no customer.
            return response()->json(['customer' => null, 'provider' => null, 'plan' => null, 'usage' => null, 'backups' => self::backups(), 'users' => []]);
        }
        $token = $user->currentAccessToken();
        $seesUsers = $token && ($token->can('users:read') || $token->can('users:write'));
        $websites = Website::where('customer_id', $customer->id)->get(['id', 'usage', 'bandwidth_month', 'bandwidth_bytes']);
        $month = now()->utc()->format('Y-m');
        $reseller = $customer->reseller;

        return response()->json([
            'customer' => [
                'id' => $customer->id,
                'name' => $customer->name,
                'email' => $customer->email,
                'role' => $customer->role,
                'suspended' => $customer->isSuspended(),
                'createdAt' => $customer->created_at?->toIso8601String(),
            ],
            // Who gives the service to this customer. Null: the operator of the panel.
            'provider' => $reseller ? ['name' => $reseller->name, 'email' => $reseller->email] : null,
            'plan' => $customer->plan ? PlanAccess::hideServerGroup(PlanAccess::hideMaker(PlanController::present($customer->plan), PlanAccess::knownMakers($user)), $user) : null,
            'usage' => [
                // The websites that count against the plan: for a reseller, also those of all customers below it.
                'websites' => TreeTotals::websites($customer),
                // The database servers that count against the plan: for a reseller, also those of all customers below it.
                'databaseServers' => DatabaseServers::countFor($customer),
                // Of the websites of the customer itself.
                'databases' => Database::whereIn('website_id', $websites->pluck('id'))->count(),
                // The DNS zones that count against the plan: for a reseller, also those of all
                // customers below it, at all depths.
                'dnsZones' => Zones::countFor($customer),
                // The named networks that count against the plan: for a reseller, also those of all
                // customers below it, at all depths.
                'networks' => Networks::countFor($customer),
                // Of the websites of the customer itself.
                'diskBytes' => (int) $websites->sum(fn (Website $w) => $w->usage['diskBytes'] ?? 0),
                // The mailboxes that count against the plan, and the total of their sizes: for a
                // reseller, also those of all customers below it, at all depths.
                'mailboxes' => MailTotals::countFor($customer),
                'mailStorageBytes' => MailTotals::storageFor($customer),
                // The traffic of the websites in the current calendar month.
                'bandwidthBytes' => (int) $websites->sum(fn (Website $w) => $w->bandwidth_month === $month ? $w->bandwidth_bytes : 0),
                // Only for a reseller: the number of the customers below it, at all depths.
                'customers' => $user->role === Role::Reseller ? count($customer->treeIds()) - 1 : null,
            ],
            'backups' => self::backups(),
            // Adversarial review, finding A1-09: the list of the users is for a token with the
            // scope of the users.
            'users' => $seesUsers ? User::where('customer_id', $customer->id)->orderBy('name')->get()->map(fn (User $u) => UserController::present($u)) : [],
        ]);
    }

    /**
     * Whether the panel can make backups. A customer does not see the object storage, but must
     * know when a backup can only fail.
     *
     * @return array{available: bool}
     */
    private static function backups(): array
    {
        return ['available' => BackupController::hasTarget() && BackupController::hasCredentials()];
    }
}
