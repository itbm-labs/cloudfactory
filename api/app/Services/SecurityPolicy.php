<?php

namespace App\Services;

use App\Enums\Role;
use App\Models\AccessToken;
use App\Models\Setting;
use App\Models\User;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Session controls of the panel (docs/security.md#session-controls):
 *
 * - The networks that administrators sign in from. An empty list allows all networks. The rule
 *   applies to each request of an administrator, with a session or an API token. It does not
 *   apply to the users of plugins and to the tokens of plugin pages and actions.
 * - The domain names that nobody can add (DomainPolicy::isBlocked).
 */
class SecurityPolicy
{
    public const NETWORKS = 'administrator_networks';

    public const BLOCKED_DOMAINS = 'blocked_domains';

    /** @return list<string> IP addresses and networks in CIDR form, for example 203.0.113.0/24. */
    public static function networks(): array
    {
        return array_values((array) Setting::get(self::NETWORKS, []));
    }

    /** @return list<string> Domain names. A name also blocks all of its sub-domains. */
    public static function blockedDomains(): array
    {
        return array_values((array) Setting::get(self::BLOCKED_DOMAINS, []));
    }

    /**
     * True when the user can use the panel from this address. The rule is not for the users of
     * plugins, and not for the tokens of plugin pages and actions: the administrator made them
     * in a sign-in session from an allowed network, and the plugin server uses them from its
     * own address for 15 minutes.
     */
    public static function allowsAddress(User $user, ?string $ip): bool
    {
        $token = $user->currentAccessToken();
        if ($user->role !== Role::Administrator || $user->plugin_id !== null || ($token instanceof AccessToken && $token->getAttribute('kind') === AccessToken::PLUGIN)) {
            return true;
        }
        $networks = self::networks();

        return $networks === [] || ($ip !== null && self::inNetworks($ip, $networks));
    }

    /** @param list<string> $networks */
    public static function inNetworks(string $ip, array $networks): bool
    {
        return IpUtils::checkIp($ip, $networks);
    }

    /** True when the value is an IP address, or a network in CIDR form. */
    public static function validNetwork(string $value): bool
    {
        if (filter_var($value, FILTER_VALIDATE_IP) !== false) {
            return true;
        }
        $parts = explode('/', $value);
        if (count($parts) !== 2 || ! ctype_digit($parts[1])) {
            return false;
        }
        $max = filter_var($parts[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? 32 : (filter_var($parts[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? 128 : -1);

        return $max > 0 && (int) $parts[1] <= $max;
    }
}
