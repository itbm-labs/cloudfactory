<?php

namespace App\Services\Dns;

use App\Jobs\AdvanceCertificateOrder;
use App\Models\Certificate;
use App\Models\Customer;
use App\Models\DnsRecord;
use App\Models\DnsZone;
use App\Models\Domain;
use App\Models\Server;
use App\Models\Website;
use App\Services\Audit;
use App\Services\Certificates\AcmeOrders;
use App\Services\Certificates\Certificates;
use App\Services\Certificates\DnsProviders;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The proxy of an external DNS provider, for example Cloudflare (docs/dns.md#the-proxy-of-cloudflare).
 * A provider offers it in the manifest of its plugin ("proxy": true). The panel keeps the setting
 * of each A, AAAA and CNAME record of a zone at such a provider ("proxied"), and sends it to the
 * plugin with the records. The panel is the source of the setting.
 *
 * The public DNS gives the addresses of the provider for a proxied name, not the address of the
 * server. Thus the agent does not find the server in the public DNS, and the edge proxy cannot
 * always get a certificate with the HTTP validation through the proxy of the provider. For each
 * domain of a website that goes through the proxy to the server of the website, the panel:
 *
 * - shows that the domain points to the server ("dns_points_here"), because the zone of the
 *   panel has the record, and the public DNS uses the zone;
 * - gets a certificate with DNS validation (DNS-01) for the domain, when the customer has no
 *   certificate for it. The panel can change the zone, so the validation does not need the
 *   address of the server.
 */
class Proxy
{
    /** The record types that can go through a proxy. */
    public const TYPES = ['A', 'AAAA', 'CNAME'];

    /** The most CNAME records that the panel follows from a proxied name to the server. */
    private const MAX_HOPS = 8;

    public function __construct(private AcmeOrders $orders, private Certificates $certificates, private DnsProviders $dns) {}

    /** True when the zone is at an external DNS provider with a proxy. */
    public static function available(DnsZone $zone): bool
    {
        return $zone->dns_account_id !== null && (bool) ($zone->account?->definition()['proxy'] ?? false);
    }

    /**
     * The setting of a record that the panel makes, for example for a website: the value of
     * "on" for an A, AAAA or CNAME record of a zone at a provider with a proxy, else null.
     */
    public static function initial(DnsZone $zone, string $type, bool $on = false): ?bool
    {
        return in_array($type, self::TYPES, true) && self::available($zone) ? $on : null;
    }

    /**
     * Checks the setting of a new record, or of a change of a record. A request with no setting
     * gives false for a new A, AAAA or CNAME record of a zone at a provider with a proxy, and
     * keeps the setting of a record that the request changes.
     *
     * @throws ValidationException
     */
    public static function check(DnsZone $zone, string $type, ?bool $proxied, ?DnsRecord $editing = null): ?bool
    {
        if (! self::available($zone)) {
            if ($proxied !== null) {
                throw ValidationException::withMessages(['proxied' => $zone->dns_account_id === null
                    ? 'This zone is on the DNS servers of the panel. Only a zone at a DNS provider with a proxy, for example Cloudflare, can use a proxy.'
                    : ($zone->account?->providerName() ?? 'The DNS provider of this zone').' has no proxy.']);
            }

            return null;
        }
        if (! in_array($type, self::TYPES, true)) {
            if ($proxied !== null) {
                throw ValidationException::withMessages(['proxied' => "{$zone->account->providerName()} has a proxy only for A, AAAA and CNAME records."]);
            }

            return null;
        }

        return $proxied ?? (bool) $editing?->proxied;
    }

    /**
     * A zone moved to a different DNS provider, or to the DNS servers of the panel. At a provider
     * with a proxy, each A, AAAA and CNAME record with no setting gets false. A record that has a
     * setting keeps it, for example in a move between two accounts at Cloudflare. At a different
     * provider, no record has a setting.
     */
    public static function moved(DnsZone $zone): void
    {
        if (! self::available($zone)) {
            $zone->records()->whereNotNull('proxied')->update(['proxied' => null]);

            return;
        }
        $zone->records()->whereIn('type', self::TYPES)->whereNull('proxied')->update(['proxied' => false]);
    }

    /**
     * A server reported the state of its domains. The agent looks for the address of the server
     * in the public DNS, and does not find it for a proxied name. For each reported domain that
     * goes through a proxy to the server, the panel records that the domain points to the
     * server, and gets a certificate with DNS validation when the customer has none for it.
     *
     * @param  list<array<string, mixed>>  $domains  The domains of the report.
     */
    public function reported(Server $server, array $domains): void
    {
        $names = array_values(array_filter(array_map(fn ($d) => is_array($d) && is_string($d['name'] ?? null) ? strtolower($d['name']) : null, $domains)));
        if ($names === []) {
            return;
        }
        $proxied = self::names($server, $names);
        if ($proxied === []) {
            return;
        }
        $websiteIds = array_values(array_unique(array_map(fn (Website $w) => $w->id, $proxied)));
        Domain::whereIn('website_id', $websiteIds)->whereIn('name', array_keys($proxied))->whereNotNull('verified_at')
            ->where('dns_points_here', false)->update(['dns_points_here' => true]);
        foreach ($proxied as $name => $website) {
            $this->certify($website, $name);
        }
    }

    /**
     * The verified domains of the websites of a server that go through a proxy to the server,
     * with their website. A domain goes through a proxy when the zone of the customer with the
     * name has a proxied A, AAAA or CNAME record for it, and the records lead to an address of
     * the server. The panel follows CNAME records to the zones of the same customer. The public
     * DNS must use each of these zones (DnsZone::delegatedHere): else it gives different records.
     *
     * @param  list<string>  $only  Only these names.
     * @return array<string, Website>
     */
    public static function names(Server $server, array $only): array
    {
        $websites = Website::with('domains')->where('server_id', $server->id)->get();
        $zones = DnsZone::whereIn('customer_id', $websites->pluck('customer_id')->unique())->where('status', DnsZone::ACTIVE)->get();
        $withProxy = DnsRecord::whereIn('dns_zone_id', $zones->pluck('id'))->where('proxied', true)->distinct()->pluck('dns_zone_id')->flip();
        if ($withProxy->isEmpty()) {
            return [];
        }
        $addresses = array_values(array_filter(array_map(fn ($a) => self::address((string) $a), $server->addresses ?? [])));
        $out = [];
        foreach ($websites as $website) {
            $own = $zones->where('customer_id', $website->customer_id);
            foreach ($website->domains as $domain) {
                $name = strtolower($domain->name);
                if (! $domain->verified() || ! in_array($name, $only, true)) {
                    continue;
                }
                $zone = self::zoneIn($own, $name);
                if ($zone !== null && $withProxy->has($zone->id) && self::leads($own, $name, $addresses, true, 0)) {
                    $out[$name] = $website;
                }
            }
        }

        return $out;
    }

    /**
     * True when the A, AAAA and CNAME records of a name lead to one of the addresses, in zones
     * that the public DNS uses. The first name must have a proxied record. A name with no records
     * uses the wildcard record of its parent, as in the DNS.
     *
     * @param  Collection<int, DnsZone>  $zones  The zones of the customer.
     * @param  list<string>  $addresses
     */
    private static function leads(Collection $zones, string $name, array $addresses, bool $first, int $hops): bool
    {
        $zone = self::zoneIn($zones, $name);
        if ($zone === null || ! $zone->delegatedHere()) {
            return false;
        }
        $relative = $zone->relative($name);
        $records = $zone->records()->where('name', $relative)->get();
        if ($records->isEmpty() && $relative !== '@') {
            $wildcard = '*'.(str_contains($relative, '.') ? substr($relative, strpos($relative, '.')) : '');
            $records = $zone->records()->where('name', $wildcard)->get();
        }
        $records = $records->whereIn('type', self::TYPES);
        if ($first && ! $records->contains('proxied', true)) {
            return false;
        }
        if ($records->contains(fn (DnsRecord $r) => $r->type !== 'CNAME' && in_array(self::address($r->value), $addresses, true))) {
            return true;
        }
        $cname = $records->firstWhere('type', 'CNAME');

        return $cname !== null && $hops < self::MAX_HOPS && self::leads($zones, $cname->value, $addresses, false, $hops + 1);
    }

    /** The zone of the list with the name in it. The longest zone name wins, as in Zones::zoneOf. */
    private static function zoneIn(Collection $zones, string $name): ?DnsZone
    {
        return $zones->filter(fn (DnsZone $z) => $z->contains($name))->sortByDesc(fn (DnsZone $z) => strlen($z->name))->first();
    }

    /** An IP address in one form, so that two forms of one IPv6 address agree. Null when it is not an address. */
    private static function address(string $value): ?string
    {
        $packed = @inet_pton(trim($value));

        return $packed === false ? null : inet_ntop($packed);
    }

    /**
     * Gets a certificate with DNS validation for a proxied domain, when the customer has no
     * certificate for the name. A certificate that failed stays: the user sees the error on the
     * page of the certificate and tries again there. The panel does not get a certificate for a
     * customer that is suspended, for a reserved name, above the limit of the certificates of
     * the customer, or when it cannot add the DNS records (DnsProviders::problem).
     */
    private function certify(Website $website, string $name): void
    {
        $customer = Customer::find($website->customer_id);
        if ($customer === null || $customer->isSuspended()) {
            return;
        }
        if (Certificate::where('customer_id', $customer->id)->get()->contains(fn (Certificate $c) => $c->covers($name))) {
            return;
        }
        foreach ($this->certificates->reserved() as $reserved) {
            if (Certificate::namesCover([$name], $reserved)) {
                return;
            }
        }
        if ($this->dns->problem($customer->id, [$name]) !== null) {
            return;
        }
        $certificate = DB::transaction(function () use ($customer, $name) {
            // The same lock and limit as for a certificate that a user asks for.
            Customer::whereKey($customer->id)->lockForUpdate()->first();
            $certificates = Certificate::where('customer_id', $customer->id)->get();
            if ($certificates->count() >= (int) config('cloudfactory.certificates_per_customer') || $certificates->contains(fn (Certificate $c) => $c->covers($name))) {
                return null;
            }

            return Certificate::create(['customer_id' => $customer->id, 'source' => Certificate::ACME, 'names' => [$name], 'user_id' => null]);
        });
        if ($certificate === null) {
            return;
        }
        $this->orders->start($certificate);
        AdvanceCertificateOrder::dispatch($certificate->id);
        Audit::system('Requested certificate for a domain behind a proxy', $name, $customer->id);
    }
}
