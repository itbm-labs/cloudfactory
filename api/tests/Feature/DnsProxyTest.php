<?php

namespace Tests\Feature;

use App\Enums\JobState;
use App\Jobs\AdvanceCertificateOrder;
use App\Jobs\SyncDnsZone;
use App\Models\AgentJob;
use App\Models\Certificate;
use App\Models\Customer;
use App\Models\DnsAccount;
use App\Models\DnsZone;
use App\Models\Plugin;
use App\Services\JobOutcome;
use App\Services\Plugins\Manifest;
use App\Services\Plugins\Outbound;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * The proxy of an external DNS provider, for example Cloudflare: the setting of each A, AAAA and
 * CNAME record, the records that go to the plugin, and the domains behind the proxy.
 */
class DnsProxyTest extends TestCase
{
    private Customer $customer;

    /** @var list<array<string, mixed>> The requests that the plugins got. */
    private array $calls = [];

    /** @var list<array<string, mixed>> The records that the plugin gives for the operation "records". */
    private array $remote = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(Outbound::class, new class extends Outbound
        {
            public function addresses(string $host): array
            {
                return ['203.0.113.60'];
            }
        });
        Http::fake(function (HttpRequest $r) {
            $body = json_decode($r->body(), true);
            $this->calls[] = $body;

            return Http::response(match ($body['operation']) {
                'verify' => ['account' => 'Example Ltd'],
                'records' => ['records' => $this->remote],
                'sync' => ['nameServers' => ['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com'], 'active' => true, 'dnssec' => ['state' => 'off', 'ds' => []], 'changes' => ['added' => 0, 'changed' => 0, 'removed' => 0]],
                default => [],
            });
        });
        $this->customer = $this->customer($this->plan());
        $this->dnsServer('ns1.hosting.example');
        $this->actingWith($this->user());
    }

    /** A DNS account of the customer at a provider of a plugin. With "proxy", the provider has a proxy. */
    private function account(bool $proxy = true, string $slug = 'dns-cloudflare', string $name = 'Cloudflare'): DnsAccount
    {
        $spec = Manifest::parse(json_encode([
            'schema' => 1, 'slug' => $slug, 'name' => "{$name} DNS", 'version' => '1.0.0', 'publisher' => 'Example Ltd', 'scopes' => [],
            'dnsProviders' => [['id' => strtolower($name), 'name' => $name, 'path' => '/dns', 'proxy' => $proxy, 'credentials' => [['id' => 'apiToken', 'label' => 'API token', 'secret' => true]]]],
        ]));
        $plugin = Plugin::create([
            'slug' => $spec['slug'], 'name' => $spec['name'], 'version' => $spec['version'], 'publisher' => $spec['publisher'],
            'manifest' => json_encode($spec, JSON_UNESCAPED_SLASHES), 'enabled' => true, 'base_url' => "https://{$slug}.example.net", 'webhook_secret' => 'whsec_test',
        ]);
        $id = $this->postJson('/api/v1/dns-accounts', [
            'name' => "Our {$name}", 'pluginId' => $plugin->id, 'provider' => strtolower($name), 'credentials' => ['apiToken' => 'secret-token'], 'customerId' => $this->customer->id,
        ])->assertCreated()->json('id');

        return DnsAccount::findOrFail($id);
    }

    private function zone(?DnsAccount $account, string $name = 'example.com'): DnsZone
    {
        $response = $this->postJson('/api/v1/dns-zones', ['name' => $name, 'customerId' => $this->customer->id, 'accountId' => $account?->id])->assertAccepted();
        foreach ($response->json('jobs.*.id') as $id) {
            app(JobOutcome::class)->finish(AgentJob::findOrFail($id), JobState::Succeeded);
        }

        return DnsZone::findOrFail($response->json('zone.id'));
    }

    /** @return list<array<string, mixed>> The records of the last sync of the zone at its provider. */
    private function synced(DnsZone $zone): array
    {
        $this->calls = [];
        app()->call([new SyncDnsZone($zone->id), 'handle']);

        return collect($this->calls)->firstWhere('operation', 'sync')['zone']['records'];
    }

    public function test_the_manifest_and_the_answers_give_the_proxy_of_a_provider(): void
    {
        $plain = Manifest::parse(json_encode(['schema' => 1, 'slug' => 'x', 'name' => 'X', 'version' => '1.0.0', 'publisher' => 'X', 'scopes' => [],
            'dnsProviders' => [['id' => 'x', 'name' => 'X', 'path' => '/dns']]]));
        $this->assertFalse($plain['dnsProviders'][0]['proxy']);
        $this->assertTrue($this->account()->definition()['proxy']);
        $this->assertThrows(fn () => Manifest::parse(json_encode(['schema' => 1, 'slug' => 'x', 'name' => 'X', 'version' => '1.0.0', 'publisher' => 'X', 'scopes' => [],
            'dnsProviders' => [['id' => 'x', 'name' => 'X', 'path' => '/dns', 'proxy' => 'yes']]])), ValidationException::class, 'proxy');
    }

    public function test_the_zone_and_the_accounts_show_the_proxy(): void
    {
        $account = $this->account();
        $zone = $this->zone($account);
        $this->getJson("/api/v1/dns-zones/{$zone->id}")->assertJsonPath('provider.proxy', true);
        $this->getJson('/api/v1/dns-accounts')->assertJsonPath('data.0.proxy', true)->assertJsonPath('providers.0.proxy', true);
        $other = $this->zone($this->account(false, 'dns-other', 'Other'), 'example.org');
        $this->getJson("/api/v1/dns-zones/{$other->id}")->assertJsonPath('provider.proxy', false);
    }

    public function test_only_an_address_record_of_a_zone_at_a_provider_with_a_proxy_takes_the_switch(): void
    {
        $zone = $this->zone($this->account());
        $path = "/api/v1/dns-zones/{$zone->id}/records";

        // A new A, AAAA or CNAME record does not use the proxy, unless the request says so.
        $plain = $this->postJson($path, ['type' => 'A', 'name' => 'www', 'value' => '192.0.2.10'])->assertAccepted()->assertJsonPath('record.proxied', false)->json('record.id');
        $this->postJson($path, ['type' => 'AAAA', 'name' => 'www', 'value' => '2001:db8::10', 'proxied' => true])->assertAccepted()->assertJsonPath('record.proxied', true);
        $this->postJson($path, ['type' => 'CNAME', 'name' => 'shop', 'value' => 'shops.example.net', 'proxied' => '1'])->assertAccepted()->assertJsonPath('record.proxied', true);
        $this->postJson($path, ['type' => 'TXT', 'name' => '@', 'value' => 'hello'])->assertAccepted()->assertJsonPath('record.proxied', null);
        $this->postJson($path, ['type' => 'MX', 'name' => '@', 'value' => 'mail.example.net', 'priority' => 10, 'proxied' => false])
            ->assertUnprocessable()->assertJsonPath('errors.proxied.0', 'Cloudflare has a proxy only for A, AAAA and CNAME records.');
        $this->postJson($path, ['type' => 'A', 'name' => 'api', 'value' => '192.0.2.11', 'proxied' => 'maybe'])->assertJsonValidationErrors('proxied');

        // A change of only the switch, and a change that keeps the switch.
        $this->patchJson("{$path}/{$plain}", ['proxied' => true])->assertAccepted()->assertJsonPath('record.proxied', true)->assertJsonPath('record.ttl', 3600);
        $this->patchJson("{$path}/{$plain}", ['value' => '192.0.2.20'])->assertAccepted()->assertJsonPath('record.proxied', true)->assertJsonPath('record.value', '192.0.2.20');
        // The type of a record does not change, so a TXT record does not get the switch.
        $txt = $zone->records()->where('type', 'TXT')->value('id');
        $this->patchJson("{$path}/{$txt}", ['type' => 'A', 'proxied' => true])->assertUnprocessable()->assertJsonValidationErrors('proxied');

        // The plugin gets the setting of each record: null for the types with no proxy.
        $records = collect($this->synced($zone))->keyBy(fn ($r) => "{$r['name']} {$r['type']}");
        $this->assertTrue($records['www A']['proxied']);
        $this->assertTrue($records['www AAAA']['proxied']);
        $this->assertTrue($records['shop CNAME']['proxied']);
        $this->assertNull($records['@ TXT']['proxied']);
        $this->assertNull($records['_cloudfactory-challenge TXT']['proxied']);
        // The panel keeps the TTL of the record. The plugin gives the provider the TTL of its proxy.
        $this->assertSame(3600, $records['www A']['ttl']);
    }

    public function test_a_zone_with_no_proxy_refuses_the_switch(): void
    {
        $onPanel = $this->zone(null);
        $this->postJson("/api/v1/dns-zones/{$onPanel->id}/records", ['type' => 'A', 'name' => 'www', 'value' => '192.0.2.10', 'proxied' => true])->assertUnprocessable()
            ->assertJsonPath('errors.proxied.0', 'This zone is on the DNS servers of the panel. Only a zone at a DNS provider with a proxy, for example Cloudflare, can use a proxy.');
        $this->postJson("/api/v1/dns-zones/{$onPanel->id}/records", ['type' => 'A', 'name' => 'www', 'value' => '192.0.2.10', 'proxied' => null])->assertAccepted()->assertJsonPath('record.proxied', null);

        $other = $this->zone($this->account(false, 'dns-other', 'Other'), 'example.org');
        $this->postJson("/api/v1/dns-zones/{$other->id}/records", ['type' => 'A', 'name' => 'www', 'value' => '192.0.2.10', 'proxied' => false])->assertUnprocessable()
            ->assertJsonPath('errors.proxied.0', 'Other has no proxy.');
        $this->postJson("/api/v1/dns-zones/{$other->id}/records", ['type' => 'A', 'name' => 'www', 'value' => '192.0.2.10'])->assertAccepted()->assertJsonPath('record.proxied', null);
        // A provider with no proxy does not get the field.
        $this->assertArrayNotHasKey('proxied', $this->synced($other)[0]);
    }

    public function test_the_import_from_the_provider_keeps_the_setting(): void
    {
        $this->remote = [
            ['name' => '@', 'type' => 'A', 'ttl' => 1, 'value' => '192.0.2.1', 'proxied' => true],
            ['name' => 'www', 'type' => 'CNAME', 'ttl' => 300, 'value' => 'example.com', 'proxied' => false],
            ['name' => 'api', 'type' => 'AAAA', 'ttl' => 300, 'value' => '2001:db8::1'],
            // A plugin cannot turn on the proxy of a TXT record.
            ['name' => '@', 'type' => 'TXT', 'ttl' => 300, 'value' => 'v=spf1 -all', 'proxied' => true],
        ];
        $zone = $this->zone($this->account());
        $this->assertSame(['@ A' => true, '@ TXT' => null, 'api AAAA' => false, 'www CNAME' => false],
            $zone->records()->whereNull('managed')->orderBy('name')->orderBy('type')->get()->mapWithKeys(fn ($r) => ["{$r->name} {$r->type}" => $r->proxied])->all());
    }

    /**
     * The records of a website stay when the zone comes from the provider, but the provider can
     * have the proxy on for the name. Then the records of the website keep the proxy on, so that
     * the next sync does not show the address of the server in the public DNS.
     */
    public function test_the_import_from_the_provider_keeps_the_proxy_of_the_name_of_a_website(): void
    {
        $web = $this->server(['addresses' => ['203.0.113.7', '2001:db8::7'], 'agent_token_hash' => hash('sha256', 'cfa_web'), 'certificate_fingerprint' => str_repeat('ab', 32), 'local' => true]);
        $this->website($this->customer, $web, $this->image(), 'example.com');
        $this->website($this->customer, $web, $this->image(), 'blog.example.com');
        $this->remote = [
            ['name' => '@', 'type' => 'A', 'ttl' => 300, 'value' => '198.51.100.1', 'proxied' => true],
            ['name' => 'blog', 'type' => 'A', 'ttl' => 300, 'value' => '198.51.100.1', 'proxied' => false],
            ['name' => 'www', 'type' => 'A', 'ttl' => 300, 'value' => '192.0.2.5', 'proxied' => true],
        ];
        $zone = $this->zone($this->account());

        $setting = fn () => $zone->records()->whereIn('type', ['A', 'AAAA'])->orderBy('name')->orderBy('type')->get()
            ->mapWithKeys(fn ($r) => ["{$r->name} {$r->type} {$r->value}" => [$r->managed, $r->proxied]])->all();
        $this->assertSame([
            '@ A 203.0.113.7' => ['website', true],
            '@ AAAA 2001:db8::7' => ['website', true],
            'blog A 203.0.113.7' => ['website', false],
            'blog AAAA 2001:db8::7' => ['website', false],
            'www A 192.0.2.5' => [null, true],
        ], $setting());
        $this->assertSame(['The panel made the address records of this name for a website on this panel. The website keeps them, with the proxy on.', 'The panel made the address records of this name for a website on this panel. The website keeps them.'],
            array_column($zone->provider_state['imported']['skipped'], 'reason'));

        $records = collect($this->synced($zone))->keyBy(fn ($r) => "{$r['name']} {$r['type']}");
        $this->assertTrue($records['@ A']['proxied']);
        $this->assertTrue($records['@ AAAA']['proxied']);
        $this->assertFalse($records['blog A']['proxied']);
    }

    /**
     * A zone that moves to Cloudflare can have records that Cloudflare has already. The import
     * turns on the proxy of such a record when Cloudflare has it on. It does not turn the proxy
     * off.
     */
    public function test_a_zone_that_moves_keeps_the_proxy_of_the_records_that_the_provider_has(): void
    {
        $zone = $this->zone(null);
        $path = "/api/v1/dns-zones/{$zone->id}/records";
        foreach (['www' => '192.0.2.10', 'api' => '192.0.2.11', 'old' => '192.0.2.12'] as $name => $value) {
            $this->postJson($path, ['type' => 'A', 'name' => $name, 'value' => $value])->assertAccepted();
        }
        $setting = fn () => $zone->records()->where('type', 'A')->whereNull('managed')->orderBy('name')->pluck('proxied', 'name')->all();

        $this->remote = [
            ['name' => 'www', 'type' => 'A', 'ttl' => 300, 'value' => '192.0.2.10', 'proxied' => true],
            ['name' => 'api', 'type' => 'A', 'ttl' => 300, 'value' => '192.0.2.11', 'proxied' => false],
        ];
        $cloudflare = $this->account();
        $this->postJson("/api/v1/dns-zones/{$zone->id}/move", ['accountId' => $cloudflare->id])->assertAccepted();
        $this->assertSame(['api' => false, 'old' => false, 'www' => true], $setting());
        $this->assertSame(2, $zone->fresh()->provider_state['imported']['existing']);
        $this->assertTrue(collect($this->synced($zone))->firstWhere('name', 'www')['proxied']);

        // A second account at Cloudflare has the proxy of "old" on, and of "www" off.
        $this->remote = [
            ['name' => 'www', 'type' => 'A', 'ttl' => 300, 'value' => '192.0.2.10', 'proxied' => false],
            ['name' => 'old', 'type' => 'A', 'ttl' => 300, 'value' => '192.0.2.12', 'proxied' => true],
        ];
        $second = $this->postJson('/api/v1/dns-accounts', [
            'name' => 'Second Cloudflare', 'pluginId' => $cloudflare->plugin_id, 'provider' => 'cloudflare', 'credentials' => ['apiToken' => 'other-token'], 'customerId' => $this->customer->id,
        ])->assertCreated()->json('id');
        $this->postJson("/api/v1/dns-zones/{$zone->id}/move", ['accountId' => $second])->assertAccepted();
        $this->assertSame(['api' => false, 'old' => true, 'www' => true], $setting());
    }

    public function test_the_records_of_a_website_do_not_use_the_proxy_until_the_user_turns_it_on(): void
    {
        $web = $this->server(['addresses' => ['203.0.113.7', '2001:db8::7'], 'agent_token_hash' => hash('sha256', 'cfa_web'), 'certificate_fingerprint' => str_repeat('ab', 32), 'local' => true]);
        $this->website($this->customer, $web, $this->image(), 'example.com');
        $zone = $this->zone($this->account());
        $records = $zone->records()->where(['name' => '@', 'managed' => 'website'])->orderBy('type')->get();
        $this->assertSame([false, false], $records->pluck('proxied')->all());

        // A change of only the switch keeps the record of the website: the panel still changes it.
        $a = $records->firstWhere('type', 'A');
        $this->patchJson("/api/v1/dns-zones/{$zone->id}/records/{$a->id}", ['name' => '@', 'value' => '203.0.113.7', 'ttl' => 300, 'proxied' => true])->assertAccepted()
            ->assertJsonPath('record.proxied', true)->assertJsonPath('record.managed', 'website');
        config(['cloudfactory.agent.direct_addresses' => ['127.0.0.1']]);
        $this->withToken('cfa_web')->postJson('/api/agent/v1/report', ['agentVersion' => '0.1.0', 'addresses' => ['203.0.113.99']])->assertOk();
        $this->assertSame([['A', '203.0.113.99', true]], $zone->records()->where(['name' => '@', 'managed' => 'website'])->get()->map(fn ($r) => [$r->type, $r->value, $r->proxied])->all());

        // A different change makes the record a record of the user.
        $a = $zone->records()->where(['name' => '@', 'managed' => 'website'])->sole();
        $this->patchJson("/api/v1/dns-zones/{$zone->id}/records/{$a->id}", ['ttl' => 900])->assertAccepted()->assertJsonPath('record.managed', null)->assertJsonPath('record.proxied', true);
    }

    public function test_a_zone_that_moves_gets_the_setting_of_its_new_provider(): void
    {
        $zone = $this->zone(null);
        $this->postJson("/api/v1/dns-zones/{$zone->id}/records", ['type' => 'A', 'name' => 'www', 'value' => '192.0.2.10'])->assertAccepted();
        $this->postJson("/api/v1/dns-zones/{$zone->id}/records", ['type' => 'TXT', 'name' => '@', 'value' => 'hello'])->assertAccepted();
        $setting = fn () => $zone->records()->whereNull('managed')->orderBy('type')->pluck('proxied', 'type')->all();
        $this->assertSame(['A' => null, 'TXT' => null], $setting());

        $cloudflare = $this->account();
        $this->postJson("/api/v1/dns-zones/{$zone->id}/move", ['accountId' => $cloudflare->id])->assertAccepted();
        $this->assertSame(['A' => false, 'TXT' => null], $setting());
        $record = $zone->records()->where('type', 'A')->value('id');
        $this->patchJson("/api/v1/dns-zones/{$zone->id}/records/{$record}", ['proxied' => true])->assertAccepted();

        // A second account at the same provider keeps the setting.
        $second = $this->postJson('/api/v1/dns-accounts', [
            'name' => 'Second Cloudflare', 'pluginId' => $cloudflare->plugin_id, 'provider' => 'cloudflare', 'credentials' => ['apiToken' => 'other-token'], 'customerId' => $this->customer->id,
        ])->assertCreated()->json('id');
        $this->postJson("/api/v1/dns-zones/{$zone->id}/move", ['accountId' => $second])->assertAccepted();
        $this->assertSame(['A' => true, 'TXT' => null], $setting());

        $this->postJson("/api/v1/dns-zones/{$zone->id}/move", ['accountId' => $this->account(false, 'dns-other', 'Other')->id])->assertAccepted();
        $this->assertSame(['A' => null, 'TXT' => null], $setting());
        $this->postJson("/api/v1/dns-zones/{$zone->id}/move", ['accountId' => $cloudflare->id])->assertAccepted();
        $this->postJson("/api/v1/dns-zones/{$zone->id}/move", ['accountId' => null])->assertAccepted()
            ->assertJsonPath('zone.records.0.proxied', null);
        $this->assertSame(['A' => null, 'TXT' => null], $setting());
    }

    /**
     * The public DNS gives the addresses of Cloudflare for a proxied name, so the agent does not
     * find the server. The panel knows the records: the domain points to the server through the
     * proxy, and gets a certificate with DNS validation.
     */
    public function test_a_domain_behind_the_proxy_points_to_its_server_and_gets_a_certificate_with_dns_validation(): void
    {
        $web = $this->server(['addresses' => ['203.0.113.7', '2001:db8::7'], 'agent_token_hash' => hash('sha256', 'cfa_web'), 'certificate_fingerprint' => self::LOCAL_FINGERPRINT, 'local' => true]);
        $website = $this->website($this->customer, $web, $this->image(), 'example.com');
        $zone = $this->zone($this->account());
        // The aliases come after the zone, so that the panel makes no records for them.
        foreach (['www.example.com', 'blog.example.com', 'shop.example.com', 'api.example.com', 'old.example.com'] as $alias) {
            $website->domains()->create(['name' => $alias, 'kind' => 'alias', 'verification_token' => 'cf-test', 'verified_at' => now()]);
        }
        $zone->update(['delegation' => DnsZone::HERE]);
        $path = "/api/v1/dns-zones/{$zone->id}/records";
        $apex = $zone->records()->where(['name' => '@', 'type' => 'A'])->value('id');
        $this->patchJson("{$path}/{$apex}", ['proxied' => true])->assertAccepted();
        // A proxied CNAME record to the domain itself, and a proxied wildcard record.
        $this->postJson($path, ['type' => 'CNAME', 'name' => 'www', 'value' => 'example.com', 'proxied' => true])->assertAccepted();
        $this->postJson($path, ['type' => 'AAAA', 'name' => '*', 'value' => '2001:DB8:0::7', 'proxied' => true])->assertAccepted();
        // Not proxied, and proxied to a different server.
        $this->postJson($path, ['type' => 'A', 'name' => 'api', 'value' => '203.0.113.7'])->assertAccepted();
        $this->postJson($path, ['type' => 'A', 'name' => 'old', 'value' => '198.51.100.1', 'proxied' => true])->assertAccepted();
        // The customer has a certificate for blog.example.com already.
        Certificate::create(['customer_id' => $this->customer->id, 'source' => Certificate::ACME, 'names' => ['blog.example.com']]);
        Queue::fake();

        $report = fn () => $this->asLocalAgent('cfa_web')->postJson('/api/agent/v1/report', ['agentVersion' => '0.1.0', 'domains' => array_map(
            fn (string $name) => ['name' => $name, 'dnsPointsHere' => false, 'certificate' => 'pending'],
            ['example.com', 'www.example.com', 'blog.example.com', 'shop.example.com', 'api.example.com', 'old.example.com'],
        )])->assertOk();
        $report();
        $this->assertSame(['api.example.com' => false, 'blog.example.com' => true, 'example.com' => true, 'old.example.com' => false, 'shop.example.com' => true, 'www.example.com' => true],
            $website->domains()->orderBy('name')->pluck('dns_points_here', 'name')->all());
        $ordered = Certificate::all()->reject(fn (Certificate $c) => $c->names === ['blog.example.com']);
        $this->assertEqualsCanonicalizing([['example.com'], ['shop.example.com'], ['www.example.com']], $ordered->pluck('names')->all());
        $this->assertTrue($ordered->every(fn (Certificate $c) => $c->ordering()));
        Queue::assertPushed(AdvanceCertificateOrder::class, 3);

        // The next report does not order the certificates again.
        $report();
        $this->assertSame(4, Certificate::count());
        Queue::assertPushed(AdvanceCertificateOrder::class, 3);
    }

    /**
     * The public DNS uses the records of a zone only when the registrar gives the name servers of
     * the zone. Before that, a proxied domain does not point to the server, and the panel gets
     * no certificate for it.
     */
    public function test_a_domain_behind_the_proxy_of_a_zone_that_is_not_in_use_does_not_point_to_its_server(): void
    {
        $web = $this->server(['addresses' => ['203.0.113.7'], 'agent_token_hash' => hash('sha256', 'cfa_web'), 'certificate_fingerprint' => self::LOCAL_FINGERPRINT, 'local' => true]);
        $website = $this->website($this->customer, $web, $this->image(), 'example.com');
        $zone = $this->zone($this->account());
        $website->domains()->create(['name' => 'www.example.com', 'kind' => 'alias', 'verification_token' => 'cf-test', 'verified_at' => now()]);
        $path = "/api/v1/dns-zones/{$zone->id}/records";
        $apex = $zone->records()->where(['name' => '@', 'type' => 'A'])->value('id');
        $this->patchJson("{$path}/{$apex}", ['proxied' => true])->assertAccepted();
        // www goes through the proxy to a name in a zone on the DNS servers of the panel.
        $origin = $this->zone(null, 'example.net');
        $this->postJson("/api/v1/dns-zones/{$origin->id}/records", ['type' => 'A', 'name' => 'origin', 'value' => '203.0.113.7'])->assertAccepted();
        $this->postJson($path, ['type' => 'CNAME', 'name' => 'www', 'value' => 'origin.example.net', 'proxied' => true])->assertAccepted();
        Queue::fake();
        $report = fn () => $this->asLocalAgent('cfa_web')->postJson('/api/agent/v1/report', ['agentVersion' => '0.1.0', 'domains' => [
            ['name' => 'example.com', 'dnsPointsHere' => false, 'certificate' => 'pending'],
            ['name' => 'www.example.com', 'dnsPointsHere' => false, 'certificate' => 'pending'],
        ]])->assertOk();
        $points = fn () => $website->domains()->orderBy('name')->pluck('dns_points_here', 'name')->all();

        // The registrar does not have the name servers of Cloudflare yet.
        $report();
        $this->assertSame(['example.com' => false, 'www.example.com' => false], $points());
        $this->assertSame(0, Certificate::count());

        // The public DNS uses the zone at Cloudflare, but not the zone of the target of www.
        $zone->update(['delegation' => DnsZone::HERE]);
        $report();
        $this->assertSame(['example.com' => true, 'www.example.com' => false], $points());
        $this->assertSame([['example.com']], Certificate::all()->pluck('names')->all());

        $origin->update(['delegation' => DnsZone::HERE]);
        $report();
        $this->assertSame(['example.com' => true, 'www.example.com' => true], $points());
    }
}
