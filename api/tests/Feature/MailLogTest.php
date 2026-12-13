<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Customer;
use App\Models\MailCluster;
use App\Models\MailDomain;
use App\Models\Server;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The delivery log of the mail server. The agent reads it from the journal of the server. A
 * user sees only the entries of a mail domain of the user. Each member of a mail cluster has its
 * own journal, and the panel merges them.
 */
class MailLogTest extends TestCase
{
    private const AGENT = 'https://web-1.internal:7443/cloudfactory.agent.v1.AgentService/';

    /** The time at which the panel added the mail domain of the tests. */
    private const ADDED = '2026-01-01T00:00:00.000000Z';

    private Customer $customer;

    private function domain(array $server = []): MailDomain
    {
        config(['cloudfactory.agent.certificates' => sys_get_temp_dir().'/cloudfactory-test-pki']);
        $this->customer = $this->customer();
        $host = $this->server($server + ['roles' => ['web', 'email'], 'mail_hostname' => 'mail.host.example', 'mail_status' => 'running', 'certificate_pem' => 'test', 'certificate_fingerprint' => str_repeat('ab', 32)]);

        return tap(MailDomain::create(['customer_id' => $this->customer->id, 'server_id' => $host->id, 'name' => 'acme.example', 'status' => MailDomain::ACTIVE, 'records' => []])
            ->forceFill(['created_at' => self::ADDED]))->save();
    }

    /**
     * A mail cluster of members with different agents. The mail domain is on the member "mail-2".
     *
     * @param  array<string, string>  $states  the state of each member
     */
    private function cluster(array $states = ['mail-1' => 'healthy', 'mail-2' => 'healthy', 'mail-3' => 'healthy']): MailDomain
    {
        $cluster = MailCluster::create(['name' => 'eu', 'hostname' => 'mail.example.net', 'status' => MailCluster::RUNNING, 'phase' => 'done', 'network' => '10.77.16', 'secrets' => []]);
        // The members are made in a different order than their names.
        $members = [];
        foreach (array_reverse($states, true) as $name => $state) {
            $members[$name] = $this->server([
                'name' => $name, 'state' => $state, 'agent_url' => "https://{$name}.internal:7443", 'mail_cluster_id' => $cluster->id,
                'mail_cluster_member' => ['id' => (int) substr($name, 5)], 'roles' => ['email'], 'mail_hostname' => "{$name}.example.net", 'mail_status' => 'running',
                'certificate_pem' => 'test', 'certificate_fingerprint' => str_repeat('ab', 32),
            ]);
        }
        config(['cloudfactory.agent.certificates' => sys_get_temp_dir().'/cloudfactory-test-pki']);
        $this->customer = $this->customer();

        return tap(MailDomain::create(['customer_id' => $this->customer->id, 'server_id' => $members['mail-2']->id, 'name' => 'acme.example', 'status' => MailDomain::ACTIVE, 'records' => []])
            ->forceFill(['created_at' => self::ADDED]))->save();
    }

    private static function agent(string $name): string
    {
        return "https://{$name}.internal:7443/cloudfactory.agent.v1.AgentService/SearchMailLogs";
    }

    /** @param  array<string, string>  $cursors */
    private static function cursor(array $cursors): string
    {
        return rtrim(strtr(base64_encode((string) json_encode($cursors)), '+/', '-_'), '=');
    }

    /** @return array<string, string> */
    private static function cursors(string $cursor): array
    {
        return json_decode((string) base64_decode(strtr($cursor, '-_', '+/')), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * An agent with a log of entries at these times, the newest first. The cursor of an entry
     * is the name of the server and the position of the next entry.
     *
     * @param  list<string>  $times
     */
    private static function journal(string $name, array $times): \Closure
    {
        return function (Request $r) use ($name, $times) {
            $start = isset($r['cursor']) ? (int) substr($r['cursor'], strlen($name) + 1) : 0;
            $page = array_slice($times, $start, $r['limit'], true);
            $more = $start + $r['limit'] < count($times);

            return Http::response(array_filter([
                'entries' => array_map(fn (string $t, int $i) => ['at' => "2026-11-14T{$t}.000000Z", 'status' => 'delivered', 'detail' => "{$name} {$t}", 'cursor' => "{$name}-".($i + 1)], $page, array_keys($page)),
                'next' => $more ? "{$name}-".($start + $r['limit']) : '',
                'readBackTo' => $more ? '2026-11-14T'.end($page).'.000000Z' : '',
            ]));
        };
    }

    public function test_a_search_goes_to_the_agent_with_its_filters(): void
    {
        $domain = $this->domain();
        $this->actingWith($this->user(Role::Owner, $this->customer));
        Http::fake([self::AGENT.'SearchMailLogs' => Http::sequence()
            // The JSON of the agent has each 64-bit number as text, and no field with an empty value.
            ->push([
                'entries' => [
                    ['at' => '2026-11-14T09:59:29.000123Z', 'status' => 'delivered', 'event' => 'delivery.delivered', 'queueId' => '343233253429217280', 'sender' => 'info@acme.example',
                        'recipients' => ['ok@partner.example.net'], 'account' => 'info@acme.example', 'remote' => 'mx.partner.example.net', 'code' => 250, 'detail' => 'Ok: queued as 4F2A1', 'size' => '231', 'cursor' => 'c1'],
                    ['at' => '2026-11-14T09:58:00Z', 'status' => 'bounced', 'event' => 'delivery.dsn-perm-fail', 'recipients' => ['info@acme.example'], 'cursor' => 'c2'],
                ],
                'next' => 'eyJ0IjoxfQ',
                'readBackTo' => '2026-11-13T10:00:00.000000Z',
            ])
            ->push(['entries' => [['at' => '2026-11-14T09:00:00Z', 'status' => 'accepted']]]),
        ]);

        $query = http_build_query(['address' => 'info@acme.example', 'status' => 'bounced, refused,bounced', 'q' => 'queued -"spam"',
            'from' => '2026-11-14T09:00:00+01:00', 'to' => '2026-11-14T10:00:00Z', 'cursor' => self::cursor([$domain->server_id => 'eyJ0IjoyfQ']), 'limit' => 20]);
        $next = $this->getJson("/api/v1/mail/domains/{$domain->id}/logs?{$query}")->assertOk()
            ->assertJsonCount(2, 'entries')
            ->assertJsonPath('entries.0', [
                'at' => '2026-11-14T09:59:29.000123Z', 'status' => 'delivered', 'event' => 'delivery.delivered', 'queueId' => '343233253429217280', 'sender' => 'info@acme.example',
                'recipients' => ['ok@partner.example.net'], 'account' => 'info@acme.example', 'remote' => 'mx.partner.example.net', 'code' => 250, 'detail' => 'Ok: queued as 4F2A1', 'size' => 231,
            ])
            // A bounce message has no sender, and the empty fields are null.
            ->assertJsonPath('entries.1', [
                'at' => '2026-11-14T09:58:00Z', 'status' => 'bounced', 'event' => 'delivery.dsn-perm-fail', 'queueId' => null, 'sender' => '',
                'recipients' => ['info@acme.example'], 'account' => null, 'remote' => null, 'code' => null, 'detail' => '', 'size' => null,
            ])
            ->assertJsonPath('readBackTo', '2026-11-13T10:00:00.000000Z')->assertJsonPath('partial', false)->json('next');
        $this->assertSame([$domain->server_id => 'eyJ0IjoxfQ'], self::cursors($next));
        // The agent gets the domain of the database row, the states with no copies, and each time in UTC.
        Http::assertSent(fn ($r) => $r->data() === [
            'domains' => ['acme.example'], 'address' => 'info@acme.example', 'statuses' => ['bounced', 'refused'], 'text' => 'queued -"spam"',
            'from' => '2026-11-14T08:00:00.000000Z', 'to' => '2026-11-14T10:00:00.000000Z', 'cursor' => 'eyJ0IjoyfQ', 'limit' => 20,
        ]);

        // With no filter, the agent gets only the domain and the limit. The last page has no next.
        $this->getJson("/api/v1/mail/domains/{$domain->id}/logs")->assertOk()->assertJsonPath('next', null)->assertJsonPath('readBackTo', null)
            ->assertJsonPath('entries.0.recipients', [])->assertJsonPath('entries.0.event', '');
        // The search starts when the panel added the domain.
        Http::assertSent(fn ($r) => $r->data() === ['domains' => ['acme.example'], 'from' => self::ADDED, 'limit' => 100]);
    }

    public function test_a_search_refuses_a_filter_that_is_not_valid(): void
    {
        $domain = $this->domain();
        $this->actingWith($this->user(Role::Owner, $this->customer));
        Http::fake([self::AGENT.'SearchMailLogs' => Http::response([])]);
        $base = "/api/v1/mail/domains/{$domain->id}/logs";

        foreach ([
            'address' => ['Info@acme.example', 'info', 'info@acme.example,sales@acme.example'],
            'status' => ['sent', 'Bounced', 'bounced,', 'accepted,delivered,junk,deferred,bounced,refused,accepted'],
            'q' => ["a\u{7}b", str_repeat('a', 201)],
            'limit' => ['0', '1001', 'ten'],
            'from' => ['not a date'],
            'cursor' => ['a+b', str_repeat('a', 513), 'abc', self::cursor(['01aaaaaaaaaaaaaaaaaaaaaaaa' => 'x']), self::cursor([$domain->server_id => ['x']]), self::cursor([$domain->server_id => 'a+b'])],
            // The domain of the search is always the domain of the route.
            'domain' => ['other.example'],
        ] as $key => $values) {
            foreach ($values as $value) {
                $this->getJson($base.'?'.http_build_query([$key => $value]))->assertJsonValidationErrors($key);
            }
        }
        $this->getJson($base.'?status=sent')->assertJsonPath('errors.status.0', 'Use accepted, delivered, junk, deferred, bounced or refused.');
        $this->getJson($base.'?cursor=abc')->assertJsonPath('errors.cursor.0', 'Use the value next of an earlier search.');
        $this->getJson($base.'?'.http_build_query(['from' => '2026-11-14T10:00:00Z', 'to' => '2026-11-14T09:00:00Z']))->assertJsonValidationErrors('to');
        $this->getJson($base.'?'.http_build_query(['status' => 'accepted,delivered,junk,deferred,bounced,refused', 'cursor' => self::cursor([$domain->server_id => 'end'])]))->assertOk()
            ->assertJsonPath('entries', [])->assertJsonPath('next', null);
        // A cursor with only "end" asks no server.
        Http::assertNothingSent();
    }

    public function test_only_users_of_the_customer_search_the_delivery_log_of_a_domain(): void
    {
        $domain = $this->domain();
        $other = $this->customer(null, ['name' => 'Other', 'email' => 'other@example.com']);
        Http::fake([self::AGENT.'SearchMailLogs' => Http::response([])]);

        $this->actingWith($this->user(Role::Owner, $other));
        $this->getJson("/api/v1/mail/domains/{$domain->id}/logs")->assertNotFound();
        $this->getJson('/api/v1/mail/domains/01aaaaaaaaaaaaaaaaaaaaaaaa/logs')->assertNotFound();
        Http::assertNothingSent();

        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user(Role::Owner, $this->customer), ['mail:read']);
        $this->getJson("/api/v1/mail/domains/{$domain->id}/logs")->assertOk()->assertExactJson(['entries' => [], 'next' => null, 'readBackTo' => null, 'partial' => false]);

        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user(Role::Owner, $this->customer), ['databases:read']);
        $this->getJson("/api/v1/mail/domains/{$domain->id}/logs")->assertForbidden();

        // An administrator sees each domain.
        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user());
        $this->getJson("/api/v1/mail/domains/{$domain->id}/logs")->assertOk();
        Http::assertSentCount(2);
    }

    public function test_only_an_administrator_searches_the_delivery_log_of_a_server(): void
    {
        $domain = $this->domain();
        Http::fake([self::AGENT.'SearchMailLogs' => Http::response(['entries' => [['at' => '2026-11-14T10:00:00Z', 'status' => 'refused', 'sender' => 'spam@example.net', 'recipients' => ['info@other.example']]]])]);
        $base = "/api/v1/servers/{$domain->server_id}/mail/logs";
        $this->actingWith($this->user(Role::Owner, $this->customer));
        $this->getJson($base)->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user(), ['mail:read']);
        $this->getJson($base)->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user());
        // With no domain, the search covers all the domains of the mail server.
        $this->getJson($base)->assertOk()->assertJsonPath('entries.0.recipients', ['info@other.example']);
        Http::assertSent(fn ($r) => $r->data() === ['allDomains' => true, 'limit' => 100]);
        $this->getJson("{$base}?domain=other.example&status=refused")->assertOk();
        Http::assertSent(fn ($r) => $r->data() === ['domains' => ['other.example'], 'statuses' => ['refused'], 'limit' => 100]);
        $this->getJson("{$base}?domain=Other.example")->assertJsonValidationErrors('domain');
        $this->getJson("{$base}?status=sent")->assertJsonValidationErrors('status');

        $web = $this->server(['name' => 'web-only']);
        $this->getJson("/api/v1/servers/{$web->id}/mail/logs")->assertStatus(409)->assertJsonPath('message', 'Email is not turned on for this server.');
        $this->getJson('/api/v1/servers/01aaaaaaaaaaaaaaaaaaaaaaaa/mail/logs')->assertNotFound();
        Http::assertSentCount(2);
    }

    public function test_a_search_gives_the_errors_of_the_agent(): void
    {
        $domain = $this->domain();
        $this->actingWith($this->user(Role::Owner, $this->customer));
        Http::fake([self::AGENT.'SearchMailLogs' => Http::sequence()
            ->pushResponse(Http::response(['code' => 'invalid_argument', 'message' => 'the cursor is not valid'], 400))
            ->pushResponse(Http::response(['code' => 'failed_precondition', 'message' => 'the server has no mail server'], 400))
            ->pushResponse(Http::response(['code' => 'deadline_exceeded', 'message' => 'the search took too long'], 504))
            ->pushResponse(Http::response(['code' => 'internal', 'message' => 'journalctl: exit status 1'], 500))
            // An agent of an earlier release does not have the method.
            ->pushResponse(Http::response('404 page not found', 404))
            ->pushResponse(fn () => throw new ConnectionException('cURL error 7: Failed to connect')),
        ]);
        $url = "/api/v1/mail/domains/{$domain->id}/logs";

        $this->getJson($url)->assertStatus(422)->assertJsonPath('message', 'The cursor is not valid');
        $this->getJson($url)->assertStatus(409)->assertJsonPath('message', 'The mail server of this domain is not ready.');
        $this->getJson($url)->assertStatus(503)->assertJsonPath('message', 'The server did not answer in time. Try again.');
        // An error with no clear cause does not show the server from the inside.
        $this->getJson($url)->assertStatus(502)->assertJsonPath('message', 'The server could not do this. Try again later.');
        $this->getJson($url)->assertStatus(503)->assertJsonPath('message', 'The agent of this server is from an earlier release. Update the agent of the server.');
        $this->getJson($url)->assertStatus(503)->assertJsonPath('message', 'The panel cannot connect to the mail server. Try again later.');
    }

    public function test_the_search_of_a_domain_in_a_cluster_merges_the_journals_of_the_members(): void
    {
        $domain = $this->cluster();
        $this->actingWith($this->user(Role::Owner, $this->customer));
        Http::fake([
            self::agent('mail-1') => self::journal('mail-1', ['10:00:05', '10:00:01', '09:59:58']),
            self::agent('mail-2') => self::journal('mail-2', ['10:00:04', '10:00:03', '09:59:59']),
            self::agent('mail-3') => self::journal('mail-3', ['10:00:02', '10:00:01']),
        ]);
        $url = "/api/v1/mail/domains/{$domain->id}/logs?limit=2";
        $ids = Server::orderBy('name')->pluck('id', 'name');

        // Each member gets the same search, in the order of the names.
        $page = $this->getJson($url)->assertOk()->assertJsonPath('partial', false)->json();
        $this->assertSame(['mail-1 10:00:05', 'mail-2 10:00:04'], array_column($page['entries'], 'detail'));
        $this->assertSame(['mail-1', 'mail-2', 'mail-3'], Http::recorded()->map(fn (array $pair) => explode('.', (string) parse_url($pair[0]->url(), PHP_URL_HOST))[0])->all());
        Http::assertSent(fn ($r) => $r->data() === ['domains' => ['acme.example'], 'from' => self::ADDED, 'limit' => 2]);
        // A member continues after its last entry in the page. A member with no entry in the
        // page starts again at its newest entry.
        $this->assertSame([$ids['mail-1'] => 'mail-1-1', $ids['mail-2'] => 'mail-2-1'], self::cursors($page['next']));
        // The page is full: it has all entries back to its last entry.
        $this->assertSame('2026-11-14T10:00:04.000000Z', $page['readBackTo']);

        $page = $this->getJson("{$url}&cursor={$page['next']}")->assertOk()->assertJsonPath('readBackTo', '2026-11-14T10:00:02.000000Z')->json();
        $this->assertSame(['mail-2 10:00:03', 'mail-3 10:00:02'], array_column($page['entries'], 'detail'));
        Http::assertSent(fn ($r) => str_starts_with($r->url(), 'https://mail-1.') && ($r['cursor'] ?? '') === 'mail-1-1');
        Http::assertSent(fn ($r) => str_starts_with($r->url(), 'https://mail-2.') && ($r['cursor'] ?? '') === 'mail-2-1');
        $this->assertSame([$ids['mail-1'] => 'mail-1-1', $ids['mail-2'] => 'mail-2-2', $ids['mail-3'] => 'mail-3-1'], self::cursors($page['next']));

        // Two entries at the same time keep the order of the members. A member that gave all
        // its entries, with no next page, is at the end.
        $page = $this->getJson("{$url}&cursor={$page['next']}")->assertOk()->json();
        $this->assertSame(['mail-1 10:00:01', 'mail-3 10:00:01'], array_column($page['entries'], 'detail'));
        $this->assertSame([$ids['mail-1'] => 'mail-1-2', $ids['mail-2'] => 'mail-2-2', $ids['mail-3'] => 'end'], self::cursors($page['next']));

        // A member at the end gets no request. The last page has no next.
        $page = $this->getJson("{$url}&cursor={$page['next']}")->assertOk()->assertJsonPath('next', null)->json();
        $this->assertSame(['mail-2 09:59:59', 'mail-1 09:59:58'], array_column($page['entries'], 'detail'));
        Http::assertSentCount(11);

        // The cursor of a server that is not a member is not valid.
        $this->getJson("{$url}&cursor=".self::cursor([$this->server()->id => 'end']))->assertJsonValidationErrors('cursor');

        // The route of the administrator asks only one member.
        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user());
        $this->getJson("/api/v1/servers/{$ids['mail-3']}/mail/logs?limit=3")->assertOk()->assertJsonCount(2, 'entries')->assertJsonPath('next', null);
        Http::assertSentCount(12);
    }

    public function test_a_cluster_search_with_a_member_that_does_not_answer_is_partial(): void
    {
        $domain = $this->cluster(['mail-1' => 'healthy', 'mail-2' => 'healthy', 'mail-3' => 'offline']);
        $this->actingWith($this->user(Role::Owner, $this->customer));
        Http::fake([
            self::agent('mail-1') => Http::sequence()
                ->pushResponse(self::journal('mail-1', ['10:00:05', '10:00:01']))
                ->pushResponse(fn () => throw new ConnectionException('cURL error 7: Failed to connect'))
                ->pushResponse(Http::response(['code' => 'failed_precondition', 'message' => 'the server has no mail server'], 400)),
            self::agent('mail-2') => Http::sequence()
                ->pushResponse(Http::response(['code' => 'internal', 'message' => 'journalctl: exit status 1'], 500))
                ->pushResponse(Http::response(['code' => 'internal', 'message' => 'journalctl: exit status 1'], 500))
                ->pushResponse(Http::response(['code' => 'internal', 'message' => 'journalctl: exit status 1'], 500)),
            self::agent('mail-3') => Http::response(['entries' => [['at' => '2026-11-14T10:00:09Z', 'status' => 'accepted']]]),
        ]);
        $url = "/api/v1/mail/domains/{$domain->id}/logs";
        $ids = Server::orderBy('name')->pluck('id', 'name');

        // The entries of the members that answered. The panel does not ask a member that is
        // offline. A member that failed or is offline is at the end: the page is the last page.
        $this->getJson($url)->assertOk()->assertJsonPath('partial', true)->assertJsonCount(2, 'entries')->assertJsonPath('next', null);
        Http::assertNotSent(fn ($r) => str_starts_with($r->url(), 'https://mail-3.'));

        // When no member answers, the answer is the error of the first member.
        $this->getJson($url)->assertStatus(503)->assertJsonPath('message', 'The panel cannot connect to the mail server. Try again later.');
        $this->getJson($url)->assertStatus(409)->assertJsonPath('message', 'The mail server of this domain is not ready.');
        Http::assertNotSent(fn ($r) => str_starts_with($r->url(), 'https://mail-3.'));

        // A member that is offline does not stop the last page, and the panel asks no member.
        $sent = Http::recorded()->count();
        $this->getJson("{$url}?cursor=".self::cursor([$ids['mail-1'] => 'end', $ids['mail-2'] => 'end']))->assertOk()
            ->assertJsonPath('entries', [])->assertJsonPath('next', null)->assertJsonPath('partial', true);
        $this->assertSame($sent, Http::recorded()->count());
    }

    public function test_a_member_that_fails_gets_no_requests_for_the_next_pages(): void
    {
        $domain = $this->cluster(['mail-1' => 'healthy', 'mail-2' => 'healthy']);
        $this->actingWith($this->user(Role::Owner, $this->customer));
        Http::fake([
            self::agent('mail-1') => self::journal('mail-1', ['10:00:05', '10:00:04', '10:00:01']),
            self::agent('mail-2') => Http::sequence()
                ->pushResponse(Http::response(['code' => 'internal', 'message' => 'journalctl: exit status 1'], 500))
                ->pushResponse(self::journal('mail-2', ['10:00:03'])),
        ]);
        $url = "/api/v1/mail/domains/{$domain->id}/logs?limit=2";
        $ids = Server::orderBy('name')->pluck('id', 'name');

        $page = $this->getJson($url)->assertOk()->assertJsonPath('partial', true)->json();
        $this->assertSame(['mail-1 10:00:05', 'mail-1 10:00:04'], array_column($page['entries'], 'detail'));
        $this->assertSame([$ids['mail-1'] => 'mail-1-2', $ids['mail-2'] => 'end'], self::cursors($page['next']));

        // The next page does not start the member again at its newest entry.
        $this->getJson("{$url}&cursor={$page['next']}")->assertOk()->assertJsonPath('partial', false)
            ->assertJsonPath('entries.0.detail', 'mail-1 10:00:01')->assertJsonCount(1, 'entries')->assertJsonPath('next', null);
        Http::assertSentCount(3);
    }

    public function test_the_merge_stops_at_the_time_back_to_which_a_member_read_its_journal(): void
    {
        $domain = $this->cluster(['mail-1' => 'healthy', 'mail-2' => 'healthy']);
        $this->actingWith($this->user(Role::Owner, $this->customer));
        $entry = fn (string $time, string $name, int $i) => ['at' => "2026-11-14T{$time}.000000Z", 'status' => 'delivered', 'detail' => "{$name} {$time}", 'cursor' => "{$name}-{$i}"];
        Http::fake([
            // The member read its journal back to 10:00:04, and it has older entries.
            self::agent('mail-1') => Http::sequence()
                ->push(['entries' => [$entry('10:00:05', 'mail-1', 1)], 'next' => 'mail-1-1', 'readBackTo' => '2026-11-14T10:00:04.000000Z'])
                ->push(['entries' => [$entry('10:00:03', 'mail-1', 2)]]),
            self::agent('mail-2') => Http::sequence()
                ->push(['entries' => [$entry('10:00:04', 'mail-2', 1), $entry('10:00:02', 'mail-2', 2)]])
                ->push(['entries' => [$entry('10:00:02', 'mail-2', 2)]]),
        ]);
        $url = "/api/v1/mail/domains/{$domain->id}/logs";
        $ids = Server::orderBy('name')->pluck('id', 'name');

        // The entry at 10:00:02 waits for the older entries of the first member.
        $page = $this->getJson($url)->assertOk()->assertJsonPath('readBackTo', '2026-11-14T10:00:04.000000Z')->json();
        $this->assertSame(['mail-1 10:00:05', 'mail-2 10:00:04'], array_column($page['entries'], 'detail'));
        $this->assertSame([$ids['mail-1'] => 'mail-1-1', $ids['mail-2'] => 'mail-2-1'], self::cursors($page['next']));

        $page = $this->getJson("{$url}?cursor={$page['next']}")->assertOk()->assertJsonPath('next', null)->assertJsonPath('readBackTo', null)->json();
        $this->assertSame(['mail-1 10:00:03', 'mail-2 10:00:02'], array_column($page['entries'], 'detail'));
    }

    public function test_a_page_keeps_the_entries_of_one_line_of_the_journal_together(): void
    {
        $domain = $this->domain();
        $this->actingWith($this->user(Role::Owner, $this->customer));
        // The line at 10:00:05 gives two entries: the refusal of the line before it, which
        // waited for a second line, and the event of the line itself. Both have its cursor, and
        // the agent read its journal back to the time of that line.
        $line = ['entries' => [
            ['at' => '2026-11-14T10:00:05.000000Z', 'status' => 'queued', 'detail' => 'queued', 'cursor' => 'line-5'],
            ['at' => '2026-11-14T10:00:04.000000Z', 'status' => 'refused', 'detail' => 'refused', 'cursor' => 'line-5'],
        ], 'next' => 'line-5', 'readBackTo' => '2026-11-14T10:00:05.000000Z'];
        Http::fake([self::AGENT.'SearchMailLogs' => Http::response($line)]);
        $url = "/api/v1/mail/domains/{$domain->id}/logs";
        $id = (string) $domain->server_id;

        foreach ([1, 2] as $limit) {
            $page = $this->getJson("{$url}?limit={$limit}")->assertOk()->json();
            $this->assertSame(['queued', 'refused'], array_column($page['entries'], 'detail'), "limit {$limit}");
            $this->assertSame([$id => 'line-5'], self::cursors($page['next']));
        }
    }

    public function test_the_search_of_a_domain_starts_when_the_panel_added_the_domain(): void
    {
        $domain = $this->domain();
        $this->actingWith($this->user(Role::Owner, $this->customer));
        Http::fake([self::AGENT.'SearchMailLogs' => Http::response(['entries' => []])]);
        $url = "/api/v1/mail/domains/{$domain->id}/logs";

        // A time "from" before the domain: the entries can be of an earlier owner of the name.
        $this->getJson("{$url}?from=2025-06-01T00:00:00Z")->assertOk();
        Http::assertSent(fn ($r) => ($r['from'] ?? '') === self::ADDED);
        $this->getJson("{$url}?from=2026-02-01T00:00:00Z")->assertOk();
        Http::assertSent(fn ($r) => ($r['from'] ?? '') === '2026-02-01T00:00:00.000000Z');

        // A range before the domain gives no entries, and the panel does not ask the agent.
        $this->getJson("{$url}?to=2025-12-31T23:59:59Z")->assertOk()
            ->assertExactJson(['entries' => [], 'next' => null, 'readBackTo' => null, 'partial' => false]);
        $this->getJson("{$url}?to=2026-01-01T00:00:00Z")->assertOk()->assertJsonPath('entries', []);
        Http::assertSentCount(2);

        // The route of the administrator searches the full journal.
        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user());
        $this->getJson("/api/v1/servers/{$domain->server_id}/mail/logs?domain=acme.example&to=2025-12-31T23:59:59Z")->assertOk();
        Http::assertSent(fn ($r) => ($r['to'] ?? '') === '2025-12-31T23:59:59.000000Z' && ! isset($r['from']));
    }
}
