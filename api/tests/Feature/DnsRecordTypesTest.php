<?php

namespace Tests\Feature;

use App\Enums\JobState;
use App\Models\AgentJob;
use App\Models\Customer;
use App\Models\DnsZone;
use App\Services\Dns\Records;
use App\Services\JobOutcome;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * The record types DS, TLSA, HTTPS and SVCB: their forms, the rules of their names, and the
 * import and the export of zone files with them.
 */
class DnsRecordTypesTest extends TestCase
{
    private const DIGEST = 'D0BAF129E411F0ADCAB4CE8D1A821803AF18DFDB101C50269A11F61F67FEBEFF';

    private const TLSA = '2236bc74006fa2d31e9fc6a3c62ae7056dba0722f215f68b243f81e6a733ee66';

    private Customer $customer;

    private DnsZone $zone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->customer = $this->customer();
        $this->dnsServer('ns1.hosting.example');
        $this->actingWith($this->user());
        $response = $this->postJson('/api/v1/dns-zones', ['name' => 'example.com', 'customerId' => $this->customer->id])->assertAccepted();
        $this->finish($response->json('jobs.*.id'));
        $this->zone = DnsZone::findOrFail($response->json('zone.id'));
    }

    private function finish(array $jobs): void
    {
        foreach ($jobs as $id) {
            app(JobOutcome::class)->finish(AgentJob::findOrFail($id), JobState::Succeeded);
        }
    }

    private function record(array $record): TestResponse
    {
        return $this->postJson("/api/v1/dns-zones/{$this->zone->id}/records", $record);
    }

    /**
     * The cases of schema/dns-record-vectors.json. The agent has the same test
     * (TestRenderRecordAgreesWithThePanel), so that the agent writes each record that the panel
     * keeps, and refuses each record that the panel refuses.
     */
    public function test_the_panel_and_the_agent_use_the_same_cases(): void
    {
        $cases = json_decode((string) file_get_contents(base_path('../schema/dns-record-vectors.json')), true, flags: JSON_THROW_ON_ERROR)['records'];
        $this->assertNotEmpty($cases);
        $zone = new DnsZone(['name' => 'example.com']);
        foreach ($cases as $case) {
            $input = ['type' => $case['type'], 'name' => $case['name'], 'value' => $case['value'], 'priority' => $case['priority'] ?? null];
            $label = "{$case['name']} {$case['type']} ".json_encode($case['value']);
            try {
                $record = Records::normalize($zone, $input);
            } catch (ValidationException $e) {
                $this->assertArrayNotHasKey('stored', $case, "{$label}: the panel refuses the record: ".collect($e->errors())->flatten()->first());

                continue;
            }
            $this->assertArrayHasKey('stored', $case, "{$label}: the panel accepts a record that the agent refuses.");
            $this->assertSame($case['stored'], $record['value'], "{$label}: the form that the panel keeps.");
        }
    }

    public function test_each_new_type_has_its_own_form_and_goes_to_the_dns_server(): void
    {
        $valid = [
            ['type' => 'NS', 'name' => 'shop', 'value' => 'ns1.shop-dns.example'],
            ['type' => 'DS', 'name' => 'shop', 'value' => '12345 13 2 '.strtolower(self::DIGEST)],
            ['type' => 'TLSA', 'name' => '_443._tcp', 'value' => '3 1 1 '.strtoupper(self::TLSA)],
            ['type' => 'HTTPS', 'name' => '@', 'value' => '. port=8443 alpn=h3,h2', 'priority' => 1],
            ['type' => 'SVCB', 'name' => '_dns', 'value' => 'DNS.Example.NET.', 'priority' => '0'],
        ];
        foreach ($valid as $record) {
            $this->finish($this->record($record)->assertAccepted()->json('jobs.*.id'));
        }
        $saved = $this->zone->records()->whereNull('managed')->get()->keyBy('type');
        $this->assertSame('12345 13 2 '.self::DIGEST, $saved['DS']->value);
        $this->assertNull($saved['DS']->priority);
        $this->assertSame('3 1 1 '.self::TLSA, $saved['TLSA']->value);
        $this->assertSame(['. alpn=h3,h2 port=8443', 1], [$saved['HTTPS']->value, $saved['HTTPS']->priority]);
        $this->assertSame(['dns.example.net', 0], [$saved['SVCB']->value, $saved['SVCB']->priority]);

        $sent = collect(AgentJob::latest('id')->first()->payload['zones'][0]['records'])->keyBy('type');
        $this->assertSame(['name' => '@', 'type' => 'HTTPS', 'ttl' => 3600, 'value' => '. alpn=h3,h2 port=8443', 'priority' => 1], $sent['HTTPS']);

        $invalid = [
            [['type' => 'HTTPS', 'name' => '@', 'value' => '. alpn=h2'], 'priority', 'Use a priority from 0 to 65535: 0 for an alias of a different name, or 1 and more for a service. A lower number comes first.'],
            [['type' => 'HTTPS', 'name' => 'www', 'value' => 'cdn.example.net alpn=h2', 'priority' => 0], 'value', 'A record with the priority 0 (alias mode) has only a target. Remove the parameters, or use a priority from 1 to 65535.'],
            [['type' => 'HTTPS', 'name' => 'www', 'value' => '. alpn="h2"', 'priority' => 1], 'value', 'Do not use quotation marks or backslashes. Write a list with commas, for example alpn=h3,h2.'],
            [['type' => 'HTTPS', 'name' => 'www', 'value' => '. alpn=h2 alpn=h3', 'priority' => 1], 'value', 'The parameter alpn is in the value two times. Give each parameter one time, with a list after it if necessary.'],
            [['type' => 'HTTPS', 'name' => 'www', 'value' => '. dohpath=/q', 'priority' => 1], 'value', 'The panel does not know the parameter dohpath. Use mandatory, alpn, no-default-alpn, port, ipv4hint, ech or ipv6hint, in lower-case letters.'],
            [['type' => 'HTTPS', 'name' => 'www', 'value' => '. mandatory=port alpn=h2', 'priority' => 1], 'value', 'The parameter mandatory names port, but the value has no port. Add port, or remove it from mandatory.'],
            [['type' => 'HTTPS', 'name' => 'www', 'value' => '. no-default-alpn', 'priority' => 1], 'value', 'The parameter no-default-alpn needs alpn in the same record, for example alpn=h2 no-default-alpn.'],
            [['type' => 'HTTPS', 'name' => 'www', 'value' => '. port=70000', 'priority' => 1], 'value', 'Give one port from 0 to 65535, for example port=8443.'],
            [['type' => 'HTTPS', 'name' => 'www', 'value' => '. alpn=a,bb', 'priority' => 1], 'value', 'Give the protocols (ALPN IDs) with commas, for example alpn=h3,h2. An ID has lower-case letters, digits, dots, hyphens, underscores and slashes. In a list, each ID before the last ID has 2 or more characters.'],
            [['type' => 'SVCB', 'name' => 'www', 'value' => 'svc alpn=h2', 'priority' => 1], 'value', 'Start with the target: "." for the name of the record itself, or the full host name of the service, for example svc.example.net.'],
            [['type' => 'DS', 'name' => '@', 'value' => '12345 13 2 '.self::DIGEST], 'name', null],
            [['type' => 'DS', 'name' => 'lab', 'value' => '12345 13 2 '.self::DIGEST], 'name', 'The zone has no NS record for lab. A DS record is for a sub-domain at different name servers: first add the NS records of lab, then its DS record.'],
            [['type' => 'DS', 'name' => 'shop', 'value' => '12345 13 1 '.substr(self::DIGEST, 0, 40)], 'value', 'The panel does not take the digest type 1 (SHA-1), because it is not safe. Ask for a DS record with the digest type 2 (SHA-256) or 4 (SHA-384).'],
            [['type' => 'DS', 'name' => 'shop', 'value' => '12345 5 2 '.self::DIGEST], 'value', 'The panel does not take the algorithm 5. Use the algorithm 8, 10, 13, 14, 15 or 16. The older algorithms are not safe.'],
            [['type' => 'DS', 'name' => 'shop', 'value' => '12345 13 4 '.self::DIGEST], 'value', 'A digest of the type 4 (SHA-384) has 96 hexadecimal digits. This digest has 64.'],
            [['type' => 'TLSA', 'name' => 'www', 'value' => '3 1 1 '.self::TLSA], 'name', 'Start the name with the port and the protocol, for example _443._tcp for the domain itself or _25._tcp.mail for a mail server. The protocol is tcp, udp or sctp.'],
            [['type' => 'TLSA', 'name' => '_443._tcp', 'value' => '3 1 2 '.self::TLSA], 'value', 'The data of the matching type 2 (SHA-512) has 128 hexadecimal digits. This data has 64.'],
            [['type' => 'TLSA', 'name' => '_443._tcp', 'value' => '3 1 1 '.self::TLSA], 'value', 'The zone has this record already.'],
            // The rules for a name with a CNAME record apply to each type.
            [['type' => 'CNAME', 'name' => '_443._tcp', 'value' => 'tlsa.example.net'], 'name', 'This name has other records. A name with a CNAME record cannot have other records.'],
        ];
        $this->record(['type' => 'CNAME', 'name' => 'blog', 'value' => 'blog.host.example'])->assertAccepted();
        $invalid[] = [['type' => 'HTTPS', 'name' => 'blog', 'value' => '.', 'priority' => 1], 'name', 'This name has a CNAME record. A name with a CNAME record cannot have other records.'];
        $jobs = AgentJob::count();
        foreach ($invalid as [$record, $field, $message]) {
            $response = $this->record($record)->assertUnprocessable()->assertJsonValidationErrors($field);
            if ($message !== null) {
                $response->assertJsonPath("errors.{$field}.0", $message);
            }
        }
        $this->assertSame($jobs, AgentJob::count());
    }

    public function test_a_ds_record_keeps_the_ns_records_of_its_name(): void
    {
        $first = $this->record(['type' => 'NS', 'name' => 'shop', 'value' => 'ns1.shop-dns.example'])->assertAccepted()->json('record.id');
        $second = $this->record(['type' => 'NS', 'name' => 'shop', 'value' => 'ns2.shop-dns.example'])->assertAccepted()->json('record.id');
        $ds = $this->record(['type' => 'DS', 'name' => 'shop', 'value' => '12345 13 2 '.self::DIGEST])->assertAccepted()->json('record.id');
        $path = "/api/v1/dns-zones/{$this->zone->id}/records";

        // One NS record of the name can go. The last one stays while the name has a DS record.
        $this->deleteJson("{$path}/{$first}")->assertAccepted();
        $this->deleteJson("{$path}/{$second}")->assertUnprocessable()
            ->assertJsonPath('errors.record.0', 'This is the last NS record of shop, and shop has DS records. Remove the DS records of shop first.');
        $this->patchJson("{$path}/{$second}", ['name' => 'lab'])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->patchJson("{$path}/{$second}", ['value' => 'ns3.shop-dns.example'])->assertAccepted();
        // A DS record moves only to a name with NS records.
        $this->patchJson("{$path}/{$ds}", ['name' => 'lab'])->assertUnprocessable()->assertJsonValidationErrors('name');

        $this->deleteJson("{$path}/{$ds}")->assertAccepted();
        $this->deleteJson("{$path}/{$second}")->assertAccepted();
        $this->assertSame(0, $this->zone->records()->where('name', 'shop')->count());
    }

    /**
     * The checks of a change or a removal compare the record with the other records of its
     * name. They and the write are in one transaction that locks the zone first, as for a new
     * record: two requests at the same time cannot remove the last two NS records of a name
     * with DS records. SQLite has no "for update", so the test looks at the order of the queries.
     */
    public function test_a_change_or_a_removal_of_a_record_locks_the_zone_first(): void
    {
        $first = $this->record(['type' => 'NS', 'name' => 'shop', 'value' => 'ns1.shop-dns.example'])->assertAccepted()->json('record.id');
        $second = $this->record(['type' => 'NS', 'name' => 'shop', 'value' => 'ns2.shop-dns.example'])->assertAccepted()->json('record.id');
        $this->record(['type' => 'DS', 'name' => 'shop', 'value' => '12345 13 2 '.self::DIGEST])->assertAccepted();
        $path = "/api/v1/dns-zones/{$this->zone->id}/records";
        $transactions = [];
        Event::listen(TransactionBeginning::class, function () use (&$transactions) {
            $transactions[] = [];
        });
        DB::listen(function (QueryExecuted $q) use (&$transactions) {
            if ($q->connection->transactionLevel() > 1 && $transactions !== []) {
                $transactions[array_key_last($transactions)][] = $q->sql;
            }
        });
        // The queries of the transaction that has the write.
        $writes = function (string $start) use (&$transactions): array {
            $found = collect($transactions)->first(fn (array $queries) => collect($queries)->contains(fn (string $sql) => str_starts_with($sql, $start)));
            $this->assertNotNull($found, "No transaction has the query {$start}.");
            $transactions = [];

            return $found;
        };

        $this->patchJson("{$path}/{$second}", ['value' => 'ns3.shop-dns.example'])->assertAccepted();
        $queries = $writes('update "dns_records"');
        $this->assertMatchesRegularExpression('/^select \* from "dns_zones" where "dns_zones"."id" = \?/', $queries[0]);

        $this->deleteJson("{$path}/{$first}")->assertAccepted();
        $queries = $writes('delete from "dns_records"');
        $this->assertMatchesRegularExpression('/^select \* from "dns_zones" where "dns_zones"."id" = \?/', $queries[0]);
        $this->assertTrue(collect($queries)->contains(fn (string $sql) => str_contains($sql, '"type" in (?, ?)')), 'The check of the NS and DS records is in the transaction.');
    }

    public function test_a_zone_file_with_the_new_types_goes_in_and_comes_out_the_same(): void
    {
        $digest = substr(self::DIGEST, 0, 32).' '.substr(self::DIGEST, 32);
        $file = <<<ZONE
            \$ORIGIN example.com.
            ; The DS record comes before the NS record of its name.
            shop        IN  DS     12345 ECDSAP256SHA256 2 ( {$digest} )
            shop        IN  NS     ns1.shop-dns.example.
            _443._tcp   IN  TLSA   3 1 1 {$this->tlsaUpper()}
            @           IN  HTTPS  1 . alpn="h3,h2" ipv4hint=192.0.2.10 ech="AEX+DQBBpQAgACB/RyeLDb2uRTOXAV2g8/X6YB0tb8H3hMN4vAp6EAtKIwAEAAEAAQASY2xvdWRmbGFyZS1lY2guY29tAAA="
            www         IN  HTTPS  0 cdn.provider.example.
            _dns        IN  SVCB   1 dns port=853 alpn=dot
            old         IN  DS     12345 13 1 3490A6806D47F17A34C29E2CE80E8A999FFBE4BE
            bad         IN  HTTPS  1 . key65000=x
            ZONE;
        $result = $this->postJson("/api/v1/dns-zones/{$this->zone->id}/import", ['zoneFile' => $file])->assertAccepted();
        $added = collect($result->json('added'))->map(fn ($r) => "{$r['name']} {$r['type']} ".($r['priority'] !== null ? "{$r['priority']} " : '').$r['value'])->all();
        $this->assertSame([
            'shop DS 12345 13 2 '.self::DIGEST,
            'shop NS ns1.shop-dns.example',
            '_443._tcp TLSA 3 1 1 '.self::TLSA,
            '@ HTTPS 1 . alpn=h3,h2 ipv4hint=192.0.2.10 ech=AEX+DQBBpQAgACB/RyeLDb2uRTOXAV2g8/X6YB0tb8H3hMN4vAp6EAtKIwAEAAEAAQASY2xvdWRmbGFyZS1lY2guY29tAAA=',
            'www HTTPS 0 cdn.provider.example',
            '_dns SVCB 1 dns.example.com alpn=dot port=853',
        ], $added);
        $this->assertSame([9, 10], array_column($result->json('skipped'), 'line'));
        $this->assertStringContainsString('SHA-1', $result->json('skipped.0.reason'));
        $this->assertStringContainsString('key65000', $result->json('skipped.1.reason'));

        // The export has each record in the format of the DNS server, and a second import of
        // the export adds nothing.
        $export = $this->getJson("/api/v1/dns-zones/{$this->zone->id}/export")->assertOk()->json('zoneFile');
        $this->assertMatchesRegularExpression('/^@ +3600 +IN HTTPS 1 \. alpn=h3,h2 ipv4hint=192\.0\.2\.10 ech=\S+$/m', $export);
        $this->assertMatchesRegularExpression('/^www +3600 +IN HTTPS 0 cdn\.provider\.example\.$/m', $export);
        $this->assertMatchesRegularExpression('/^_dns +3600 +IN SVCB  1 dns\.example\.com\. alpn=dot port=853$/m', $export);
        $this->assertMatchesRegularExpression('/^shop +3600 +IN DS    12345 13 2 '.self::DIGEST.'$/m', $export);
        $this->assertMatchesRegularExpression('/^_443\._tcp +3600 +IN TLSA  3 1 1 '.self::TLSA.'$/m', $export);
        $again = $this->postJson("/api/v1/dns-zones/{$this->zone->id}/import", ['zoneFile' => $export, 'dryRun' => true])->assertOk();
        $this->assertSame([], $again->json('added'));
        $this->assertSame(6, $again->json('existing'));
    }

    private function tlsaUpper(): string
    {
        return strtoupper(substr(self::TLSA, 0, 32)).' '.strtoupper(substr(self::TLSA, 32));
    }
}
