<?php

namespace App\Services;

use App\Enums\DomainKind;
use App\Models\User;
use App\Models\Website;
use Illuminate\Support\Facades\Crypt;

/**
 * The panel-only mode of a website in the edge proxy (docs/edge.md#panel-users-only). The edge
 * proxy lets a request through only with the access cookie of the website. A visitor with no
 * cookie goes to the page /websites/<id>/open of the panel. When the user can see the website,
 * the panel signs a one-time ticket (ticket()), and the browser goes back to the website. The
 * agent changes the ticket for the cookie, and checks the cookie of each request. The panel is
 * not part of each request.
 *
 * The panel keeps the value in the column "edge" of the website, with the maintenance mode
 * (WebsiteEdge). The key of the tickets and the cookies is encrypted. A new key signs out all
 * users. A panel-only website has no page cache.
 *
 * The static copy (WebsiteStatic) uses the same key: a visitor with no cookie gets the copy, and
 * a user of the panel opens WordPress with a ticket.
 */
final class WebsiteAccess
{
    /** The time of a ticket, in seconds. The browser uses the ticket at once. */
    public const TICKET_SECONDS = 60;

    /** The size of the key, in bytes. */
    private const KEY_BYTES = 32;

    /**
     * The stored value of a website, with all keys. The key is encrypted.
     *
     * @return array{panelOnly: bool, key: ?string}
     */
    public static function of(Website $website): array
    {
        $a = is_array($website->edge['access'] ?? null) ? $website->edge['access'] : [];

        return [
            'panelOnly' => (bool) ($a['panelOnly'] ?? false),
            'key' => is_string($a['key'] ?? null) ? $a['key'] : null,
        ];
    }

    /** True when only the users of the panel see the website. */
    public static function on(Website $website): bool
    {
        return self::of($website)['panelOnly'] && $website->isPublic();
    }

    /** @return array{panelOnly: bool} */
    public static function forApi(Website $website): array
    {
        return ['panelOnly' => self::of($website)['panelOnly']];
    }

    /** True when a user of the panel opens the website with a ticket: panel-only or a static copy. */
    public static function signsIn(Website $website): bool
    {
        return self::key($website) !== null && (self::on($website) || WebsiteStatic::on($website));
    }

    /**
     * The value for the agent (WebsiteAccess in edge.proto), or null for a website for all visitors
     * with no static copy.
     *
     * @return array{key: string, signInUrl: string, staticCopy?: true}|null
     */
    public static function forAgent(Website $website): ?array
    {
        if (! self::signsIn($website)) {
            return null;
        }
        $out = ['key' => base64_encode((string) self::key($website)), 'signInUrl' => self::signInUrl($website)];

        return self::on($website) ? $out : [...$out, 'staticCopy' => true];
    }

    /** The page of the panel that gives a ticket. */
    public static function signInUrl(Website $website): string
    {
        $website->loadMissing('customer');

        return Branding::panelUrl($website->customer).'/websites/'.$website->id.'/open';
    }

    /**
     * The new stored value: panel users only, or all visitors. The first change to panel users only
     * makes the key.
     *
     * @return array{panelOnly: bool, key: ?string}
     */
    public static function change(Website $website, bool $panelOnly): array
    {
        $a = self::of($website);
        $a['panelOnly'] = $panelOnly;
        if ($panelOnly && $a['key'] === null) {
            $a['key'] = self::newKey();
        }

        return $a;
    }

    /**
     * The stored value with a key. The static copy makes the key when it starts.
     *
     * @return array{panelOnly: bool, key: ?string}
     */
    public static function withKey(Website $website): array
    {
        $a = self::of($website);
        $a['key'] ??= self::newKey();

        return $a;
    }

    /**
     * The stored value with a new key. The cookies and the tickets of the old key are not valid.
     *
     * @return array{panelOnly: bool, key: ?string}
     */
    public static function withNewKey(Website $website): array
    {
        return ['panelOnly' => self::of($website)['panelOnly'], 'key' => self::newKey()];
    }

    /**
     * The address that signs the user in to a panel-only website: the sign-in path on a domain of
     * the website, with a one-time ticket and the path to open. An address on a different host
     * opens the home page of the primary domain.
     */
    public static function ticket(Website $website, User $user, ?string $to = null): string
    {
        $key = self::key($website) ?? throw new \LogicException('The website has no access key.');
        [$host, $path] = self::target($website, $to);
        $expiry = (string) (now()->getTimestamp() + self::TICKET_SECONDS);
        $nonce = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
        $userId = (string) $user->getKey();
        $signature = self::sign($key, 'ticket', $website->id, [$expiry, $userId, $nonce]);
        $ticket = implode('.', [$expiry, $userId, $nonce, $signature]);

        return 'https://'.$host.'/.cloudfactory/sign-in?'.http_build_query(['t' => $ticket, 'to' => $path], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * The host and the path of an address on the website. A redirect domain sends the browser to
     * the primary domain, so the cookie is for the primary domain.
     *
     * @return array{0: string, 1: string}
     */
    private static function target(Website $website, ?string $to): array
    {
        $website->loadMissing('domains');
        $verified = $website->domains->filter(fn ($d) => $d->kind !== DomainKind::Redirect && $d->verified());
        $hosts = $verified->pluck('name')->map(fn ($n) => strtolower((string) $n))->all();
        $primary = $verified->firstWhere('kind', DomainKind::Primary)?->name ?? $hosts[0] ?? null;
        abort_if($primary === null, 409, 'This website has no verified domain to sign in to.');
        $primary = strtolower((string) $primary);
        $parts = is_string($to) ? parse_url($to) : false;
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['port']) || ! in_array($host, $hosts, true)) {
            return [$primary, '/'];
        }
        $path = ($parts['path'] ?? '') === '' ? '/' : $parts['path'];
        if (str_starts_with($path, '//') || str_contains($path, '\\')) {
            $path = '/';
        }

        return [$host, $path.(isset($parts['query']) ? '?'.$parts['query'] : '')];
    }

    /** The signature of a ticket, as the agent checks it (edgehooks/access.go). */
    public static function sign(string $key, string $kind, string $websiteId, array $parts): string
    {
        return rtrim(strtr(base64_encode(hash_hmac('sha256', $kind."\n".$websiteId."\n".implode("\n", $parts), $key, true)), '+/', '-_'), '=');
    }

    /** The key of the website, decrypted, or null. */
    private static function key(Website $website): ?string
    {
        $stored = self::of($website)['key'];

        return $stored === null ? null : Crypt::decryptString($stored);
    }

    private static function newKey(): string
    {
        return Crypt::encryptString(random_bytes(self::KEY_BYTES));
    }
}
