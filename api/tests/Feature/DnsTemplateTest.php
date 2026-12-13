<?php

namespace Tests\Feature;

use App\Enums\JobState;
use App\Enums\Role;
use App\Models\AgentJob;
use App\Models\AuditEntry;
use App\Models\Customer;
use App\Models\DnsAccount;
use App\Models\DnsTemplate;
use App\Models\DnsZone;
use App\Models\Plugin;
use App\Models\Server;
use App\Services\Dns\Templates;
use App\Services\JobOutcome;
use App\Services\Plugins\Manifest;
use App\Services\Plugins\Outbound;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * DNS zone templates: the records that the panel adds to each new zone. The administrator sets
 * the default template, and a reseller sets the template of its brand.
 */
class DnsTemplateTest extends TestCase
{
    /** The template of the demo data: each record uses a variable or is the same for each zone. */
    private const TEMPLATE = [
        ['name' => 'www', 'type' => 'CNAME', 'value' => '{domain}', 'ttl' => 3600],
        ['name' => '@', 'type' => 'MX', 'value' => '{mailHost}', 'ttl' => 3600, 'priority' => 10],
        ['name' => '@', 'type' => 'TXT', 'value' => 'v=spf1 mx -all', 'ttl' => 3600],
        ['name' => '_dmarc', 'type' => 'TXT', 'value' => 'v=DMARC1; p=quarantine', 'ttl' => 3600],
    ];

    private Customer $customer;

    private Server $web;

    /** @var list<array<string, mixed>> The records that the plugin of a DNS provider gives for the operation "records". */
    private array $remote = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dnsServer('ns1.hosting.example');
        $this->dnsServer('ns2.hosting.example');
        $this->server(['name' => 'mail-1', 'roles' => ['email'], 'mail_hostname' => 'mail.hosting.example', 'mail_status' => 'running']);
        $this->web = $this->server(['name' => 'web-1', 'addresses' => ['203.0.113.10', '2001:db8::10']]);
        $this->customer = $this->customer();
        $this->actingWith($this->user());
    }

    private function setDefault(array $records): TestResponse
    {
        return $this->putJson('/api/v1/brand/default/dns-template', ['records' => $records]);
    }

    /** Makes a zone through the API, and completes its jobs. */
    private function zone(string $name = 'example.com', ?Customer $customer = null, array $body = []): TestResponse
    {
        $response = $this->postJson('/api/v1/dns-zones', $body + ['name' => $name, 'customerId' => ($customer ?? $this->customer)->id])->assertAccepted();
        foreach ($response->json('jobs.*.id') as $id) {
            app(JobOutcome::class)->finish(AgentJob::findOrFail($id), JobState::Succeeded);
        }

        return $response;
    }

    /** @return list<string> The records of a zone that are not of the panel, as "name type priority value proxied". */
    private static function own(TestResponse $response): array
    {
        return collect($response->json('zone.records'))->whereNull('managed')
            ->map(fn (array $r) => implode(' ', array_filter([$r['name'], $r['type'], $r['priority'], $r['value']], fn ($v) => $v !== null)).($r['proxied'] === null ? '' : ($r['proxied'] ? ' proxied' : ' direct')))
            ->sort()->values()->all();
    }

    public function test_an_administrator_sets_the_default_template_and_a_new_zone_gets_it(): void
    {
        $this->getJson('/api/v1/brand/default/dns-template')->assertOk()
            ->assertJsonPath('records', [])->assertJsonPath('variables.mailHost', 'mail.hosting.example')->assertJsonPath('fallbackRecords', null);

        $this->setDefault([...self::TEMPLATE,
            ['name' => 'mail', 'type' => 'A', 'value' => '{ipv4}', 'ttl' => '300'],
            ['name' => 'mail', 'type' => 'AAAA', 'value' => '{ipv6}', 'ttl' => 300],
            ['name' => '', 'type' => 'caa', 'value' => '0 issue "letsencrypt.org"', 'proxied' => null],
        ])->assertOk()
            ->assertJsonCount(7, 'records')
            ->assertJsonPath('records.0', ['name' => 'www', 'type' => 'CNAME', 'ttl' => 3600, 'value' => '{domain}', 'priority' => null, 'proxied' => null])
            ->assertJsonPath('records.4.ttl', 300)
            ->assertJsonPath('records.6', ['name' => '@', 'type' => 'CAA', 'ttl' => 3600, 'value' => '0 issue "letsencrypt.org"', 'priority' => null, 'proxied' => null]);
        $this->assertTrue(AuditEntry::where(['action' => 'Changed the DNS template', 'target' => 'Default brand: 7 records'])->exists());

        $this->website($this->customer, $this->web, $this->image(), 'shop.example.com');
        $response = $this->zone();
        $this->assertSame([
            '@ CAA 0 issue "letsencrypt.org"',
            '@ MX 10 mail.hosting.example',
            '@ TXT v=spf1 mx -all',
            '_dmarc TXT v=DMARC1; p=quarantine',
            'mail A 203.0.113.10',
            'mail AAAA 2001:db8::10',
            'www CNAME example.com',
        ], self::own($response));
        $response->assertJsonCount(7, 'template.added')->assertJsonPath('template.skipped', [])
            ->assertJsonPath('template.added.0', ['line' => 1, 'name' => 'www', 'type' => 'CNAME', 'value' => 'example.com', 'ttl' => 3600, 'priority' => null, 'proxied' => null]);
        // The records of the websites stay records of the panel.
        $this->assertSame(['shop A', 'shop AAAA'], collect($response->json('zone.records'))->where('managed', 'website')->map(fn ($r) => "{$r['name']} {$r['type']}")->sort()->values()->all());
        // The DNS servers get the zone with the records of the template in the first change.
        $this->assertCount(11, AgentJob::where('dns_zone_id', $response->json('zone.id'))->firstOrFail()->payload['zones'][0]['records']);
    }

    public function test_a_record_that_the_zone_cannot_take_is_skipped_with_its_reason(): void
    {
        $this->web->update(['addresses' => ['203.0.113.10']]);
        $this->website($this->customer, $this->web, $this->image(), 'www.example.com');
        $this->setDefault([
            ['name' => 'www', 'type' => 'CNAME', 'value' => '{domain}'],
            ['name' => 'v6', 'type' => 'AAAA', 'value' => '{ipv6}'],
            ['name' => '@', 'type' => 'A', 'value' => '{ipv4}'],
            ['name' => 'ftp', 'type' => 'CNAME', 'value' => 'files.{domain}'],
        ])->assertOk();

        $response = $this->zone();
        $this->assertSame(['@ A 203.0.113.10', 'ftp CNAME files.example.com'], self::own($response));
        $skipped = $response->json('template.skipped');
        $this->assertSame([[1, 'www 3600 CNAME example.com', 'website'], [2, 'v6 3600 AAAA {ipv6}', 'variable']], array_map(fn ($s) => [$s['line'], $s['text'], $s['code']], $skipped));
        $this->assertSame('The panel made the address records of this name for a website on this panel. The website keeps them.', $skipped[0]['reason']);
        $this->assertSame('The server of the website www.example.com has no public IPv6 address, so {ipv6} has no value.', $skipped[1]['reason']);

        // A zone with no website: {ipv4} has no value.
        $response = $this->zone('example.org');
        $this->assertSame([3, 'variable', 'No website of the customer has a domain in this zone, so {ipv4} has no value.'], [$response->json('template.skipped.1.line'), $response->json('template.skipped.1.code'), $response->json('template.skipped.1.reason')]);
        $this->assertSame(['ftp CNAME files.example.org', 'www CNAME example.org'], self::own($response));
    }

    public function test_the_zone_can_be_made_without_the_template(): void
    {
        $this->setDefault(self::TEMPLATE)->assertOk();
        $response = $this->zone(body: ['applyTemplate' => false]);
        $response->assertJsonPath('template', null);
        $this->assertSame([], self::own($response));
        // With no template, the answer has no result either.
        $this->setDefault([])->assertOk()->assertJsonPath('records', []);
        $this->assertSame(0, DnsTemplate::count());
        $this->zone('example.org')->assertJsonPath('template', null);
        // The list of zones gives an empty object, not a list.
        $this->assertStringContainsString('"templateRecords":{}', $this->getJson('/api/v1/dns-zones')->assertOk()->getContent());
    }

    public function test_the_template_of_the_brand_of_the_customer_applies(): void
    {
        $plan = $this->plan(['dns_zones' => 20]);
        $top = $this->customer($plan, ['name' => 'Top Hosting', 'email' => 'it@top.example', 'role' => 'reseller', 'branding' => ['mailHost' => 'mail.top.example']]);
        $agency = $this->customer($plan, ['name' => 'Agency', 'email' => 'it@agency.example', 'role' => 'reseller', 'reseller_id' => $top->id]);
        $client = $this->customer($plan, ['name' => 'Client', 'email' => 'it@client.example', 'reseller_id' => $agency->id]);
        $topUser = $this->user(Role::Reseller, $top);
        $agencyUser = $this->user(Role::Reseller, $agency);
        $this->setDefault([['name' => '@', 'type' => 'TXT', 'value' => 'default']])->assertOk();

        // No reseller above the client has a template: the default template applies.
        $this->assertSame(['@ TXT default'], self::own($this->zone('one.example', $client)));

        // The template of the reseller above the reseller of the client. {mailHost} is the mail
        // host name of the brand of the customer. The brand of the client is Agency, which has
        // none, so the client gets the mail server of the panel and does not learn Top Hosting.
        $this->actingWith($topUser);
        $this->getJson('/api/v1/brand/dns-template')->assertOk()->assertJsonPath('records', [])->assertJsonPath('fallbackRecords', 1)->assertJsonPath('variables.mailHost', 'mail.top.example');
        $this->putJson('/api/v1/brand/dns-template', ['records' => [['name' => '@', 'type' => 'MX', 'value' => '{mailHost}', 'priority' => 10]]])->assertOk()->assertJsonPath('records.0.value', '{mailHost}');
        $this->assertTrue(AuditEntry::where(['action' => 'Changed the DNS template', 'target' => 'Top Hosting: 1 record', 'customer_id' => $top->id])->exists());
        $this->actingWith($this->user());
        $this->assertSame(['@ MX 10 mail.hosting.example'], self::own($this->zone('two.example', $client)));

        // The reseller of the client has its own template now. Its own zones get it too, as it
        // sees its own brand.
        $this->actingWith($agencyUser);
        $this->getJson('/api/v1/brand/dns-template')->assertOk()->assertJsonPath('fallbackRecords', 1);
        $this->putJson('/api/v1/brand/dns-template', ['records' => [['name' => '@', 'type' => 'TXT', 'value' => 'agency {mailHost}'], ['name' => '_dmarc', 'type' => 'TXT', 'value' => 'v=DMARC1; p=none']]])->assertOk();
        $this->assertEquals([$agency->id => 2, $client->id => 2], $this->getJson('/api/v1/dns-zones')->assertOk()->json('templateRecords'));
        $this->actingWith($this->user());
        $this->assertSame(['@ TXT agency mail.hosting.example', '_dmarc TXT v=DMARC1; p=none'], self::own($this->zone('three.example', $client)));
        $this->assertSame(['@ TXT agency mail.hosting.example', '_dmarc TXT v=DMARC1; p=none'], self::own($this->zone('agency.example', $agency)));
        $this->assertSame(['@ MX 10 mail.top.example'], self::own($this->zone('top.example', $top)));
        $this->assertSame(['@ TXT default'], self::own($this->zone('panel.example')));

        // The meta of the list of zones gives the size of the template of each customer that the
        // user can see, so that the form of a new zone shows the template of the customer that
        // the user selects. It agrees with the template that the zone gets.
        $counts = $this->getJson('/api/v1/dns-zones')->assertOk()->json('templateRecords');
        $this->assertEquals([$this->customer->id => 1, $top->id => 1, $agency->id => 2, $client->id => 2], $counts);
        foreach (Customer::all() as $c) {
            $this->assertSame(count(Templates::applying($c)?->records ?? []), $counts[$c->id] ?? 0, $c->name);
        }
        $this->actingWith($topUser);
        $this->assertEquals([$top->id => 1, $agency->id => 2, $client->id => 2], $this->getJson('/api/v1/dns-zones')->json('templateRecords'));
        $this->actingWith($this->user(Role::Owner, $client));
        $this->assertEquals([$client->id => 2], $this->getJson('/api/v1/dns-zones')->json('templateRecords'));

        // An empty list removes the template of the reseller. Its customers get the template above it.
        $this->actingWith($agencyUser);
        $this->putJson('/api/v1/brand/dns-template', ['records' => []])->assertOk()->assertJsonPath('records', []);
        $this->actingWith($this->user());
        $this->assertSame(['@ MX 10 mail.hosting.example'], self::own($this->zone('four.example', $client)));
        $this->assertSame(1, DnsTemplate::where('reseller_id', $top->id)->count());
        // The template goes with its reseller.
        DnsZone::query()->delete();
        Customer::whereKey([$client->id])->delete();
        $agency->users()->delete();
        $agency->delete();
        $top->users()->delete();
        $top->delete();
        $this->assertSame(1, DnsTemplate::count());
    }

    public function test_the_panel_checks_each_record_of_a_template(): void
    {
        foreach ([
            ['records.0.value', [['name' => '@', 'type' => 'AAAA', 'value' => '{ipv4}']], 'Enter an IPv6 address'],
            ['records.0.name', [['name' => '{zone}', 'type' => 'TXT', 'value' => 'x']], 'The panel has no variable {zone}. Use {domain}, {ipv4}, {ipv6} or {mailHost}.'],
            ['records.1.value', [['name' => '@', 'type' => 'TXT', 'value' => 'a'], ['name' => '@', 'type' => 'TXT', 'value' => 'b {mailhost}']], 'The panel has no variable {mailhost}.'],
            ['records.0.priority', [['name' => '@', 'type' => 'MX', 'value' => '{mailHost}']], 'Use a priority from 0 to 65535.'],
            ['records.0.type', [['name' => '@', 'type' => 'SOA', 'value' => 'x']], 'Select one of these types'],
            ['records.2.name', [['name' => 'a', 'type' => 'TXT', 'value' => 'x'], ['name' => 'b', 'type' => 'TXT', 'value' => 'x'], ['name' => '@', 'type' => 'NS', 'value' => 'ns1.example.net']], 'The panel keeps the name servers of the zone itself.'],
            ['records.1.name', [['name' => 'www', 'type' => 'A', 'value' => '{ipv4}'], ['name' => 'www', 'type' => 'CNAME', 'value' => '{domain}']], 'Record 1 (www A {ipv4}) has the same name. A name with a CNAME record cannot have other records.'],
            ['records.1.value', [['name' => '@', 'type' => 'TXT', 'value' => 'v=spf1 -all'], ['name' => '', 'type' => 'txt', 'value' => 'v=spf1 -all']], 'Record 1 (@ TXT v=spf1 -all) is the same record.'],
            ['records.0.name', [['name' => '{domain}', 'type' => 'CNAME', 'value' => 'other.example']], 'The zone itself cannot have a CNAME record.'],
            ['records.0.name', [['name' => 'shop', 'type' => 'DS', 'value' => '12345 13 2 '.str_repeat('a', 64)]], 'The template has no NS record for shop.'],
            ['records.0.proxied', [['name' => '@', 'type' => 'MX', 'value' => '{mailHost}', 'priority' => 10, 'proxied' => true]], 'Only A, AAAA and CNAME records can use the proxy of a DNS provider.'],
            ['records.0.value', [['name' => '@', 'type' => 'MX', 'priority' => 10]], 'Enter a value.'],
            ['records.0.value', [['name' => '@', 'type' => 'TXT', 'value' => 'v=spf1 ip4:{ipv4} -all']], 'A domain can have only one SPF record, but a record with {ipv4} or {ipv6} gives one record for each address of the server.'],
            ['records.0.value', [['name' => '@', 'type' => 'TXT', 'value' => '"V=SPF1 mx ip6:{ipv6} -all"']], 'In the SPF record, use the mechanism a or mx in place of the variable.'],
            ['records', array_fill(0, 51, ['name' => '@', 'type' => 'TXT', 'value' => 'x']), 'A DNS template can have 50 records.'],
        ] as [$field, $records, $message]) {
            $this->assertStringContainsString($message, $this->setDefault($records)->assertUnprocessable()->assertJsonValidationErrors($field)->json('errors')[$field][0], $field);
        }
        $this->assertSame(0, DnsTemplate::count());
        // A DS record with the NS records of its name, and a proxied record, are correct.
        $this->setDefault([
            ['name' => 'shop', 'type' => 'NS', 'value' => 'ns1.other.example'],
            ['name' => 'shop', 'type' => 'DS', 'value' => '12345 13 2 '.str_repeat('a', 64)],
            ['name' => 'www', 'type' => 'CNAME', 'value' => '{domain}', 'proxied' => true],
            ['name' => '_25._tcp.{domain}.', 'type' => 'TLSA', 'value' => '3 1 1 '.str_repeat('b', 64)],
            // A TXT record that is not an SPF record can have an address.
            ['name' => '_info', 'type' => 'TXT', 'value' => 'server={ipv4}'],
        ])->assertOk()->assertJsonPath('records.2.proxied', true)->assertJsonPath('records.3.name', '_25._tcp.{domain}.');
    }

    public function test_only_an_administrator_and_a_reseller_change_a_template(): void
    {
        $reseller = $this->customer(null, ['name' => 'Agency', 'email' => 'it@agency.example', 'role' => 'reseller']);
        $this->getJson('/api/v1/brand/dns-template')->assertForbidden();
        $this->putJson('/api/v1/brand/dns-template', ['records' => []])->assertForbidden();

        $this->actingWith($this->user(Role::Reseller, $reseller));
        $this->getJson('/api/v1/brand/default/dns-template')->assertForbidden();
        $this->setDefault([])->assertForbidden();
        $this->getJson('/api/v1/brand/dns-template')->assertOk();

        $this->actingWith($this->user(Role::Owner, $this->customer));
        $this->getJson('/api/v1/brand/dns-template')->assertForbidden()
            ->assertJsonPath('message', 'Only a reseller has a DNS template of its own. An administrator changes the default DNS template.');

        // A token needs the scope of the customers.
        $this->actingWith($this->user(Role::Reseller, $reseller), ['dns:write']);
        $this->getJson('/api/v1/brand/dns-template')->assertForbidden();
        $this->actingWith($this->user(Role::Reseller, $reseller), ['customers:read']);
        $this->getJson('/api/v1/brand/dns-template')->assertOk();
        $this->putJson('/api/v1/brand/dns-template', ['records' => []])->assertForbidden();
    }

    public function test_the_panel_has_one_default_template(): void
    {
        DnsTemplate::create(['reseller_id' => null, 'records' => []]);
        $this->expectException(UniqueConstraintViolationException::class);
        DnsTemplate::create(['reseller_id' => null, 'records' => []]);
    }

    public function test_a_zone_at_a_provider_gets_the_template_only_when_the_provider_has_no_records(): void
    {
        $this->app->instance(Outbound::class, new class extends Outbound
        {
            public function addresses(string $host): array
            {
                return ['203.0.113.60'];
            }
        });
        Http::fake(fn (HttpRequest $r) => Http::response(match (json_decode($r->body(), true)['operation']) {
            'verify' => ['account' => 'Example Ltd'],
            'records' => ['records' => $this->remote],
            default => [],
        }));
        $spec = Manifest::parse(json_encode([
            'schema' => 1, 'slug' => 'dns-cloudflare', 'name' => 'Cloudflare DNS', 'version' => '1.0.0', 'publisher' => 'Example Ltd', 'scopes' => [],
            'dnsProviders' => [['id' => 'cloudflare', 'name' => 'Cloudflare', 'path' => '/dns', 'proxy' => true, 'types' => ['A', 'AAAA', 'CNAME', 'MX', 'TXT'],
                'credentials' => [['id' => 'apiToken', 'label' => 'API token', 'secret' => true]]]],
        ]));
        $plugin = Plugin::create([
            'slug' => $spec['slug'], 'name' => $spec['name'], 'version' => $spec['version'], 'publisher' => $spec['publisher'],
            'manifest' => json_encode($spec, JSON_UNESCAPED_SLASHES), 'enabled' => true, 'base_url' => 'https://dns-cloudflare.example.net', 'webhook_secret' => 'whsec_test',
        ]);
        $account = DnsAccount::findOrFail($this->postJson('/api/v1/dns-accounts', [
            'name' => 'Our Cloudflare', 'pluginId' => $plugin->id, 'provider' => 'cloudflare', 'credentials' => ['apiToken' => 'secret-token'], 'customerId' => $this->customer->id,
        ])->assertCreated()->json('id'));
        $this->setDefault([
            ['name' => 'www', 'type' => 'CNAME', 'value' => '{domain}', 'proxied' => true],
            ['name' => 'api', 'type' => 'CNAME', 'value' => '{domain}'],
            ['name' => '@', 'type' => 'CAA', 'value' => '0 issue "letsencrypt.org"'],
        ])->assertOk();

        // The provider does not have the zone yet: the zone gets the template, with the proxy.
        $response = $this->zone(body: ['accountId' => $account->id]);
        $this->assertSame(['api CNAME example.com direct', 'www CNAME example.com proxied'], self::own($response));
        $this->assertSame([3, 'invalid'], [$response->json('template.skipped.0.line'), $response->json('template.skipped.0.code')]);
        $this->assertStringStartsWith('Cloudflare does not take CAA records.', $response->json('template.skipped.0.reason'));

        // The provider has records: they come in place of the template.
        $this->remote = [['name' => '@', 'type' => 'TXT', 'ttl' => 300, 'value' => 'from cloudflare']];
        $response = $this->zone('example.org', body: ['accountId' => $account->id]);
        $response->assertJsonPath('template', null);
        $this->assertSame(['@ TXT from cloudflare'], self::own($response));
        // With no copy of the records of the provider, the zone gets the template.
        $response = $this->zone('example.net', body: ['accountId' => $account->id, 'importRecords' => false]);
        $this->assertCount(2, $response->json('template.added'));
    }
}
