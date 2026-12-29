<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Domain;
use App\Models\MailCluster;
use App\Models\Plugin;
use App\Models\Server;
use App\Models\User;
use App\Services\Dns\Zones;
use App\Services\Storage\StorageServers;

/**
 * CF-03 and CF-20: which domains a customer can use.
 *
 * - Nobody can use the panel domain, the host name of a server, a blocked domain name
 *   (SecurityPolicy), or a sub-domain of one of these.
 * - Nobody else can use the panel domain of a reseller (R-03: only that exact name, not its zone).
 * - The edge proxy serves a domain only after the customer proves that they control it, with a
 *   DNS TXT record. A domain is verified at once when the user is an administrator, when it
 *   is a verified domain of the same customer or a sub-domain of one, or when it is in a DNS
 *   zone of the same customer that the public DNS delegates to the panel. For a zone at an
 *   external DNS provider, the public DNS must also give the claim token of the zone, which the
 *   panel sends to the provider with the zone (Zones::checkDelegation).
 */
class DomainPolicy
{
    /** The label of the TXT record that holds a claim token or a verification token. */
    public const CHALLENGE = '_cloudfactory-challenge';

    /** The domains that nobody can attach to a website, with all of their sub-domains. */
    public function reserved(): array
    {
        $domains = [
            config('cloudfactory.panel_domain'),
            config('cloudfactory.adminer.domain'),
            config('cloudfactory.plugins.domain'),
        ];
        foreach (Server::pluck('agent_url') as $url) {
            $host = parse_url((string) $url, PHP_URL_HOST);
            if (is_string($host) && str_contains($host, '.') && ! filter_var($host, FILTER_VALIDATE_IP)) {
                $domains[] = $host;
            }
        }

        // Adversarial review, finding A7-11: the panel sends tokens of users to the pages of a
        // plugin that it runs. A website must not get the host name of such a plugin.
        foreach (Plugin::whereNotNull('host')->pluck('host') as $host) {
            $domains[] = $host;
        }
        foreach (Plugin::whereNotNull('base_url')->pluck('base_url') as $url) {
            $host = parse_url((string) $url, PHP_URL_HOST);
            if (is_string($host) && str_contains($host, '.') && ! filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)) {
                $domains[] = $host;
            }
        }
        foreach (MailCluster::whereNotNull('hostname')->pluck('hostname') as $host) {
            $domains[] = $host;
        }
        // The S3 endpoints of the storage servers (docs/storage.md).
        array_push($domains, ...StorageServers::hostnames());

        return self::normalise($domains);
    }

    /**
     * Session controls: true when the name is a blocked domain name or a sub-domain of one. The
     * certificates do not use this list (Certificates::reserved), so the domains and the
     * certificates that customers have now stay.
     */
    public function isBlocked(string $name): bool
    {
        $name = strtolower(trim($name, '.'));
        foreach (self::normalise(SecurityPolicy::blockedDomains()) as $domain) {
            if (self::within($name, $domain)) {
                return true;
            }
        }

        return false;
    }

    /**
     * R-03: the panel domains of resellers. Only the exact name is reserved, so that a brand
     * cannot block a whole zone such as "co.uk" for all other customers.
     */
    public function brandDomains(?string $exceptCustomerId = null): array
    {
        $domains = [];
        foreach (Customer::where('role', 'reseller')->when($exceptCustomerId, fn ($q, $id) => $q->where('id', '!=', $id))->get(['branding']) as $reseller) {
            $domains[] = $reseller->branding['panelDomain'] ?? null;
        }

        return self::normalise($domains);
    }

    /** True when the name is reserved for the panel, a server or a different reseller, or is blocked. */
    public function isReserved(string $name, ?string $exceptCustomerId = null): bool
    {
        $name = strtolower(trim($name, '.'));
        if ($this->isBlocked($name)) {
            return true;
        }
        foreach ($this->reserved() as $domain) {
            if (self::within($name, $domain)) {
                return true;
            }
        }

        return in_array($name, $this->brandDomains($exceptCustomerId), true);
    }

    /**
     * R-03 and R-04: the TXT value that proves that a customer controls a name. The panel does
     * not store it. It is a keyed hash of the customer and the name, so that it is the same each
     * time and nobody else can make it.
     */
    public function claimToken(string $customerId, string $name): string
    {
        return 'cf-'.substr(hash_hmac('sha256', "claim|{$customerId}|{$name}", (string) config('app.key')), 0, 40);
    }

    /** True when the TXT record of the name holds the claim token of the customer. */
    public function proves(string $customerId, string $name): bool
    {
        return $this->hasTxt(self::CHALLENGE.'.'.$name, $this->claimToken($customerId, $name));
    }

    /** True when the user does not need to prove control of the domain. */
    public function preVerified(User $user, string $customerId, string $name): bool
    {
        return $user->isAdministrator() || $this->controls($customerId, $name);
    }

    /**
     * True when the customer proved control of the name: the name is in a DNS zone of the
     * customer that the public DNS delegates to the panel, or it is a verified domain of the
     * customer or a sub-domain of one. The previews of pull requests use this rule with no user.
     */
    public function controls(string $customerId, string $name): bool
    {
        // The customer has a DNS zone with the name in it, and the registrar of the domain
        // sends the queries for the zone to the panel. Only the owner of the domain can do that.
        if (Zones::controls($customerId, $name)) {
            return true;
        }

        return Domain::whereNotNull('verified_at')
            ->whereHas('website', fn ($q) => $q->where('customer_id', $customerId))
            ->pluck('name')
            ->contains(fn (string $verified) => self::within($name, $verified));
    }

    /** True when the TXT record of the domain holds its verification token. */
    public function check(Domain $domain): bool
    {
        return $this->hasTxt($domain->verificationRecord(), (string) $domain->verification_token);
    }

    private function hasTxt(string $record, string $token): bool
    {
        foreach ($this->txtRecords($record) as $value) {
            if ($token !== '' && hash_equals($token, trim($value))) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    protected function txtRecords(string $name): array
    {
        $records = @dns_get_record($name, DNS_TXT) ?: [];

        return array_values(array_map(fn ($r) => (string) ($r['txt'] ?? ''), $records));
    }

    /** @param  list<mixed>  $domains */
    private static function normalise(array $domains): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($d) => is_string($d) ? strtolower(trim($d, '.')) : null, $domains))));
    }

    /** True when $name is $domain or a sub-domain of $domain. */
    public static function within(string $name, string $domain): bool
    {
        $name = strtolower(trim($name, '.'));
        $domain = strtolower(trim($domain, '.'));

        return $name !== '' && $domain !== '' && ($name === $domain || str_ends_with($name, '.'.$domain));
    }
}
