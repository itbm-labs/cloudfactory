<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\Audit;
use App\Services\SecurityPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Session controls of the panel: the networks that administrators use the panel from, and the
 * domain names that no customer can use (docs/security.md#session-controls).
 */
class SecurityPolicyController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return response()->json(self::present($request));
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'administratorNetworks' => ['sometimes', 'array', 'max:100'],
            'administratorNetworks.*' => ['string', 'max:50', 'distinct'],
            'blockedDomains' => ['sometimes', 'array', 'max:1000'],
            'blockedDomains.*' => ['string', 'max:253', 'distinct'],
        ]);
        // All values are checked before the panel saves one of them.
        $networks = null;
        if (array_key_exists('administratorNetworks', $data)) {
            $networks = array_values(array_unique(array_map('trim', $data['administratorNetworks'])));
            foreach ($networks as $i => $network) {
                if (! SecurityPolicy::validNetwork($network)) {
                    throw ValidationException::withMessages(["administratorNetworks.{$i}" => "\"{$network}\" is not an IP address or a network such as 203.0.113.0/24."]);
                }
            }
            // The administrator must not lock out the panel: the list must allow the address
            // of the request.
            if ($networks !== [] && ! SecurityPolicy::inNetworks((string) $request->ip(), $networks)) {
                throw ValidationException::withMessages(['administratorNetworks' => "Your address {$request->ip()} is not in the list. Add it, so that you can still use the panel."]);
            }
        }
        $domains = null;
        if (array_key_exists('blockedDomains', $data)) {
            $domains = [];
            foreach ($data['blockedDomains'] as $i => $domain) {
                $name = rtrim(strtolower(trim($domain)), '.');
                if (! preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/', $name)) {
                    throw ValidationException::withMessages(["blockedDomains.{$i}" => "\"{$domain}\" is not a domain name."]);
                }
                $domains[] = $name;
            }
            $domains = array_values(array_unique($domains));
            sort($domains);
        }
        if ($networks !== null && $networks !== SecurityPolicy::networks()) {
            // Audit finding F09: a change to who can sign in as an administrator needs a
            // sign-in session and the identity of the administrator.
            abort_unless(AuthController::isSession($request), 403, 'Sign in to the panel to change the administrator networks. An API token cannot change them.');
            AuthController::confirmIdentity($request);
            Setting::put(SecurityPolicy::NETWORKS, $networks);
            Audit::record($request, 'Changed administrator networks', $networks === [] ? 'All networks' : implode(', ', $networks));
        }
        if ($domains !== null && $domains !== SecurityPolicy::blockedDomains()) {
            Setting::put(SecurityPolicy::BLOCKED_DOMAINS, $domains);
            Audit::record($request, 'Changed blocked domain names', (string) count($domains));
        }

        return response()->json(self::present($request));
    }

    /** @return array<string, mixed> */
    private static function present(Request $request): array
    {
        return [
            'administratorNetworks' => SecurityPolicy::networks(),
            'blockedDomains' => SecurityPolicy::blockedDomains(),
            // The address of the request, as the panel sees it, so that the administrator can
            // add it to the list.
            'yourAddress' => $request->ip(),
        ];
    }
}
