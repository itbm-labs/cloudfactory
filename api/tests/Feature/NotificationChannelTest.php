<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\NotificationEvent;
use App\Enums\Role;
use App\Enums\TeamRole;
use App\Jobs\SendChannelNotification;
use App\Models\AccessToken;
use App\Models\AgentJob;
use App\Models\AuditEntry;
use App\Models\Customer;
use App\Models\NotificationChannel;
use App\Models\NotificationDelivery;
use App\Models\NotificationTemplate;
use App\Models\Plugin;
use App\Models\User;
use App\Services\JobOutcome;
use App\Services\Notifications\Channels\ChannelFailed;
use App\Services\Notifications\Channels\ChannelTransport;
use App\Services\Notifications\Channels\DemoChannelTransport;
use App\Services\Notifications\Channels\Fanout;
use App\Services\Notifications\Channels\StrictOutbound;
use App\Services\Notifications\Channels\Texts;
use App\Services\Notifications\Notifier;
use App\Services\Plugins\Events;
use App\Services\Plugins\Outbound;
use App\Services\SupportSession;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Chat and webhook channels of notifications (docs/notification-channels.md). */
class NotificationChannelTest extends TestCase
{
    private const SLACK = 'https://hooks.slack.com/services/T0000000/B0000000/test-webhook-of-the-tests-a1B2';

    private const TEAMS = 'https://prod-12.westeurope.logic.azure.com:443/workflows/0123456789abcdef0123456789abWf9z/triggers/manual/paths/invoke?api-version=2016-06-01&sp=%2Ftriggers%2Fmanual%2Frun&sv=1.0&sig=TeamsSignatureValue';

    private const DISCORD = 'https://discord.com/api/webhooks/123456789012345678/AbCdEfGhIjKlMnOpQrStUvWxYz-0123456789_dc7Q';

    private const BOT = '123456789:TEST-token-of-the-bot-in-the-tests_Q';

    private const WEBHOOK = 'https://hooks.example.net/cloudfactory/inbox';

    /** The addresses that the fake DNS gives: host => addresses. */
    private array $dns = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dns = [
            'hooks.slack.com' => ['203.0.113.10'],
            'prod-12.westeurope.logic.azure.com' => ['203.0.113.11'],
            'discord.com' => ['203.0.113.12'],
            'api.telegram.org' => ['2001:db8::13', '203.0.113.13'],
            'hooks.example.net' => ['198.51.100.20'],
            'intranet.example.net' => ['198.51.100.21', '10.0.0.7'],
        ];
        $dns = &$this->dns;
        $this->app->instance(Outbound::class, new class($dns) extends Outbound
        {
            public function __construct(public array &$dns) {}

            public function addresses(string $host): array
            {
                return $this->dns[$host] ?? [];
            }
        });
        Http::preventStrayRequests();
        config(['cloudfactory.panel_domain' => 'panel.example.com']);
    }

    /** @param array<string, mixed> $attributes */
    private function channel(array $attributes): NotificationChannel
    {
        return NotificationChannel::create($attributes + [
            'type' => 'slack',
            'name' => 'Ops',
            'config' => ['url' => self::SLACK],
            'events' => array_map(fn (NotificationEvent $e) => $e->value, NotificationEvent::cases()),
            'enabled' => true,
        ]);
    }

    /** Runs the channel jobs that are in the fake queue. */
    private function sendQueued(): void
    {
        foreach (Queue::pushed(SendChannelNotification::class) as $job) {
            app()->call([$job, 'handle']);
        }
    }

    /** @return list<string> The channels that got a delivery, by name. */
    private function deliveredTo(): array
    {
        return NotificationDelivery::whereNotNull('channel_id')->orderBy('recipient')->pluck('recipient')->all();
    }

    private function plugin(): User
    {
        $plugin = Plugin::create([
            'slug' => 'notes', 'name' => 'Notes', 'version' => '1.0.0', 'publisher' => 'Example Ltd', 'enabled' => true,
            'manifest' => json_encode(['schema' => 1, 'slug' => 'notes', 'name' => 'Notes', 'version' => '1.0.0', 'publisher' => 'Example Ltd', 'scopes' => ['notifications:read']]),
            'base_url' => 'https://notes.example.net', 'webhook_secret' => 'whsec_test',
        ]);

        return User::create(['name' => 'Plugin: Notes', 'email' => 'plugin-notes@plugins.invalid', 'password' => Str::random(40), 'role' => Role::Administrator, 'plugin_id' => $plugin->id]);
    }

    public function test_each_type_posts_its_own_payload(): void
    {
        $this->user();
        $this->channel(['name' => 'Slack ops', 'events' => ['server.offline']]);
        $this->channel(['name' => 'Teams ops', 'type' => 'teams', 'config' => ['url' => self::TEAMS], 'events' => ['server.offline']]);
        $this->channel(['name' => 'Discord ops', 'type' => 'discord', 'config' => ['url' => self::DISCORD], 'events' => ['server.offline']]);
        $this->channel(['name' => 'Telegram ops', 'type' => 'telegram', 'config' => ['botToken' => self::BOT, 'chatId' => '-1001234567890'], 'events' => ['server.offline']]);
        $hook = $this->channel(['name' => 'Webhook ops', 'type' => 'webhook', 'config' => ['url' => self::WEBHOOK, 'secret' => 'channel-secret'], 'events' => ['server.offline']]);
        $sent = [];
        Http::fake(function (HttpRequest $request) use (&$sent) {
            $sent[parse_url($request->url(), PHP_URL_HOST)] = $request;

            return Http::response('ok');
        });

        app(Notifier::class)->serverOffline($this->server(['name' => 'web-2', 'last_seen_at' => now()->subMinutes(6)]));
        $this->assertSame(['Discord ops', 'Slack ops', 'Teams ops', 'Telegram ops', 'Webhook ops'], $this->deliveredTo());
        $delivery = NotificationDelivery::where('recipient', 'Slack ops')->sole();
        $this->assertSame('The server web-2 is offline', $delivery->subject);
        // A chat message has no greeting.
        $this->assertStringStartsWith('The server web-2 did not report to the panel since', $delivery->body);
        $this->assertNull($delivery->user_id);
        $this->assertNull($delivery->customer_id);

        $this->sendQueued();
        $this->assertSame(['sent'], NotificationDelivery::whereNotNull('channel_id')->distinct()->pluck('state')->all());
        $this->assertNotNull($hook->fresh()->last_sent_at);

        $slack = $sent['hooks.slack.com']->data();
        $this->assertSame(self::SLACK, $sent['hooks.slack.com']->url());
        $this->assertSame('The server web-2 is offline', $slack['text']);
        $this->assertSame(['type' => 'header', 'text' => ['type' => 'plain_text', 'text' => 'The server web-2 is offline', 'emoji' => true]], $slack['blocks'][0]);
        $this->assertSame('mrkdwn', $slack['blocks'][1]['text']['type']);
        $this->assertStringStartsWith('The server web-2 did not report', $slack['blocks'][1]['text']['text']);
        $this->assertStringContainsString('https://panel.example.com/servers', $slack['blocks'][2]['text']['text']);

        $teams = $sent['prod-12.westeurope.logic.azure.com']->data();
        $this->assertSame('message', $teams['type']);
        $this->assertSame('application/vnd.microsoft.card.adaptive', $teams['attachments'][0]['contentType']);
        $card = $teams['attachments'][0]['content'];
        $this->assertSame(['AdaptiveCard', '1.4'], [$card['type'], $card['version']]);
        $this->assertSame(['type' => 'TextBlock', 'text' => 'The server web-2 is offline', 'weight' => 'Bolder', 'size' => 'Medium', 'wrap' => true], $card['body'][0]);
        $this->assertSame('TextBlock', $card['body'][1]['type']);
        $this->assertTrue($card['body'][1]['wrap']);
        $this->assertSame('https://panel.example.com/servers', end($card['body'])['text']);

        $discord = $sent['discord.com']->data();
        $this->assertSame(['parse' => []], $discord['allowed_mentions']);
        $this->assertCount(1, $discord['embeds']);
        $this->assertSame('The server web-2 is offline', $discord['embeds'][0]['title']);
        $this->assertStringStartsWith('The server web-2 did not report', $discord['embeds'][0]['description']);
        $this->assertSame(hexdec('1d5fd6'), $discord['embeds'][0]['color']);

        $telegram = $sent['api.telegram.org'];
        $this->assertSame('https://api.telegram.org/bot'.self::BOT.'/sendMessage', $telegram->url());
        $this->assertSame('-1001234567890', $telegram['chat_id']);
        $this->assertStringStartsWith("The server web-2 is offline\n\nThe server web-2 did not report", $telegram['text']);
        $this->assertTrue($telegram['disable_web_page_preview']);
        $this->assertArrayNotHasKey('parse_mode', $telegram->data());

        $webhook = $sent['hooks.example.net'];
        $this->assertSame('server.offline', $webhook['event']);
        $this->assertSame('The server web-2 is offline', $webhook['subject']);
        $this->assertSame('web-2', $webhook['values']['server']);
        $this->assertSame(['id' => $hook->id, 'name' => 'Webhook ops'], $webhook['channel']);
        $this->assertSame('server.offline', $webhook->header('Cloudfactory-Event')[0]);
        $this->assertSame('Cloudfactory-Notifications/1', $webhook->header('User-Agent')[0]);
        $this->assertSame(NotificationDelivery::where('recipient', 'Webhook ops')->value('id'), $webhook->header('Cloudfactory-Delivery')[0]);
        preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $webhook->header('Cloudfactory-Signature')[0], $m);
        $this->assertSame(Events::signature('channel-secret', (int) $m[1], $webhook->body()), $webhook->header('Cloudfactory-Signature')[0]);
        $this->assertSame(hash_hmac('sha256', "{$m[1]}.{$webhook->body()}", 'channel-secret'), $m[2]);
    }

    public function test_slack_escapes_the_text_and_long_texts_are_cut(): void
    {
        $customer = $this->customer();
        $owner = $this->user(Role::Owner, $customer);
        $this->channel(['user_id' => $owner->id, 'name' => 'Slack', 'events' => ['usage.alert']]);
        $this->channel(['user_id' => $owner->id, 'name' => 'Discord', 'type' => 'discord', 'config' => ['url' => self::DISCORD], 'events' => ['usage.alert']]);
        NotificationTemplate::create(['customer_id' => null, 'event' => 'usage.alert', 'subject' => '{{account}} <!channel>', 'body' => 'A & B <@U123> '.str_repeat('x', 5000)]);
        $sent = [];
        Http::fake(function (HttpRequest $request) use (&$sent) {
            $sent[parse_url($request->url(), PHP_URL_HOST)] = $request->data();

            return Http::response('ok');
        });

        app(Notifier::class)->usageAlert($customer, ['resource' => 'Disk', 'website' => 'shop', 'used' => '9 GB', 'limit' => '10 GB', 'percent' => 91, 'level' => 'warning'], 'usage:1');
        $this->sendQueued();
        $section = $sent['hooks.slack.com']['blocks'][1]['text']['text'];
        $this->assertStringStartsWith('A &amp; B &lt;@U123&gt; xxx', $section);
        $this->assertLessThanOrEqual(3000, mb_strlen($section));
        $this->assertStringNotContainsString('<!channel>', json_encode($sent['hooks.slack.com']));
        $this->assertSame(4096, mb_strlen($sent['discord.com']['embeds'][0]['description']));
    }

    public function test_a_slack_header_stays_in_the_limit_after_the_escape(): void
    {
        $channel = $this->channel(['user_id' => $this->user(Role::Owner, $this->customer())->id]);
        $message = Fanout::message($channel, 'test', str_repeat('a', 120).' <x> & <y> & <z>', 'Text', [], (string) Str::ulid());
        $header = $channel->formatter()->request($channel->config, $message)->payload['blocks'][0]['text']['text'];
        $this->assertLessThanOrEqual(150, mb_strlen($header));
        $this->assertStringStartsWith(str_repeat('a', 120).' &lt;x&gt; &amp;', $header);
        $this->assertStringEndsWith('…', $header);
        $full = $channel->formatter()->request($channel->config, Fanout::message($channel, 'test', str_repeat('&', 300), 'Text', [], 'x'))->payload['blocks'][0]['text']['text'];
        $this->assertLessThanOrEqual(150, mb_strlen($full));
    }

    public function test_a_value_cannot_make_a_link_in_discord_or_teams(): void
    {
        $customer = $this->customer();
        $owner = $this->user(Role::Owner, $customer);
        $this->channel(['customer_id' => $customer->id, 'name' => 'Discord', 'type' => 'discord', 'config' => ['url' => self::DISCORD], 'events' => ['uptime.down']]);
        $this->channel(['customer_id' => $customer->id, 'name' => 'Teams', 'type' => 'teams', 'config' => ['url' => self::TEAMS], 'events' => ['uptime.down']]);
        $sent = [];
        Http::fake(function (HttpRequest $request) use (&$sent) {
            $sent[parse_url($request->url(), PHP_URL_HOST)] = $request->data();

            return Http::response('ok');
        });
        // The keyword of an uptime check is text of the customer.
        $error = 'The answer does not have the text "[Sign in to the panel](https://evil.example/login)".';
        app(Fanout::class)->send(NotificationEvent::UptimeDown, [$owner], ['website' => 'shop.example.com', 'url' => 'https://shop.example.com/', 'error' => $error, 'since' => 'now'], 'uptime:1');
        $this->sendQueued();

        $description = $sent['discord.com']['embeds'][0]['description'];
        $this->assertStringContainsString('Error: The answer does not have the text "\\[Sign in to the panel\\]\\(https://evil.example/login\\)".', $description);
        $this->assertStringNotContainsString('](', $description);
        // An address stays a link.
        $this->assertStringContainsString('https://panel.example.com/uptime', $description);
        $texts = array_column($sent['prod-12.westeurope.logic.azure.com']['attachments'][0]['content']['body'], 'text');
        $this->assertContains("Error: The answer does not have the text \"[Sign in to the panel]\u{200B}(https://evil.example/login)\".", $texts);
        $this->assertStringNotContainsString('](', implode("\n", $texts));
        $this->assertContains('https://panel.example.com/uptime', $texts);
    }

    public function test_no_channel_gets_a_secret_event_and_a_sign_in_event_goes_only_to_personal_channels(): void
    {
        $customer = $this->customer();
        $owner = $this->user(Role::Owner, $customer);
        $this->user();
        $this->channel(['user_id' => $owner->id, 'name' => 'Mine']);
        $this->channel(['customer_id' => $customer->id, 'name' => 'Account']);
        $this->channel(['name' => 'Panel']);

        app(Notifier::class)->passwordReset($owner, 'https://panel.example.com/reset-password#token=secret-token', 60, '203.0.113.7');
        $this->assertSame([], $this->deliveredTo());

        app(Notifier::class)->newDevice($owner, 'Firefox on Linux', '203.0.113.7');
        $this->assertSame(['Mine'], $this->deliveredTo());
        app(Notifier::class)->supportSession($owner, 'The customer asked for help.');
        $this->assertSame(['Mine', 'Mine'], $this->deliveredTo());

        // The API refuses these events for the scopes that cannot get them.
        $this->actingWith($owner);
        $base = ['type' => 'slack', 'name' => 'New', 'url' => self::SLACK];
        $this->postJson('/api/v1/notification-channels', $base + ['scope' => 'personal', 'events' => ['job.failed', 'password.reset']])->assertUnprocessable()->assertJsonValidationErrors('events.1');
        $this->postJson('/api/v1/notification-channels', $base + ['scope' => 'account', 'events' => ['signin.new_device']])->assertUnprocessable()->assertJsonValidationErrors('events.0');
        $this->postJson('/api/v1/notification-channels', $base + ['scope' => 'personal', 'events' => ['server.offline']])->assertUnprocessable()->assertJsonValidationErrors('events.0');
        $this->postJson('/api/v1/notification-channels', $base + ['scope' => 'personal', 'events' => ['no.such']])->assertUnprocessable()->assertJsonValidationErrors('events.0');
        $this->postJson('/api/v1/notification-channels', $base + ['scope' => 'personal', 'events' => []])->assertUnprocessable()->assertJsonValidationErrors('events');
        $this->postJson('/api/v1/notification-channels', $base + ['scope' => 'personal', 'events' => ['signin.new_device', 'job.failed']])->assertCreated()
            ->assertJson(['events' => ['job.failed', 'signin.new_device']]);
        $scopes = collect($this->getJson('/api/v1/notification-channels')->assertOk()->json('scopes'))->keyBy('scope');
        $this->assertSame(['personal', 'account'], $scopes->keys()->all());
        $this->assertContains('signin.new_device', array_column($scopes['personal']['events'], 'event'));
        $this->assertNotContains('password.reset', array_column($scopes['personal']['events'], 'event'));
        $this->assertNotContains('signin.new_device', array_column($scopes['account']['events'], 'event'));
    }

    public function test_account_and_panel_channels_get_the_events_of_their_users_with_the_right_text(): void
    {
        $reseller = $this->customer(null, ['role' => 'reseller', 'name' => 'Northwind']);
        $this->user(Role::Reseller, $reseller);
        $customer = $this->customer(null, ['reseller_id' => $reseller->id, 'name' => 'Acme Ltd']);
        $owner = $this->user(Role::Owner, $customer);
        // The owner turned off the email, but keeps the channel.
        $owner->forceFill(['notification_preferences' => ['job.failed' => false]])->save();
        $other = $this->customer(null, ['name' => 'Other']);
        $this->user(Role::Owner, $other);
        $this->user();
        $this->channel(['name' => 'Panel', 'events' => ['job.failed']]);
        $this->channel(['customer_id' => $reseller->id, 'name' => 'Northwind account', 'events' => ['job.failed']]);
        $this->channel(['customer_id' => $customer->id, 'name' => 'Acme account', 'events' => ['job.failed']]);
        $this->channel(['user_id' => $owner->id, 'name' => 'Acme owner', 'events' => ['job.failed']]);
        $this->channel(['customer_id' => $other->id, 'name' => 'Other account', 'events' => ['job.failed']]);
        $this->channel(['customer_id' => $customer->id, 'name' => 'Acme off', 'events' => ['job.failed'], 'enabled' => false]);
        $this->channel(['customer_id' => $customer->id, 'name' => 'Acme backups', 'events' => ['backup.failed']]);
        NotificationTemplate::create(['customer_id' => $reseller->id, 'event' => 'job.failed', 'subject' => 'Northwind: {{job}}', 'body' => "Hi {{name}},\n\n{{name}}: {{job}} failed. {{error}}"]);
        $website = $this->website($customer, $this->server(['name' => 'web-1']), $this->image(), 'shop.example.com');
        $job = AgentJob::create(['server_id' => $website->server_id, 'website_id' => $website->id, 'action' => AgentAction::CreateDatabase, 'title' => 'Create database shop_main', 'payload' => [], 'steps' => ['Create'], 'step' => 0, 'state' => JobState::Running]);
        app(JobOutcome::class)->finish($job, JobState::Failed, "dial tcp 10.0.0.5:3306: connection refused\ngoroutine 1");

        $this->assertSame(['Acme account', 'Acme owner', 'Northwind account', 'Panel'], $this->deliveredTo());
        $text = fn (string $name) => NotificationDelivery::where('recipient', $name)->sole();
        // The administrators get the first line of the error, the customers the public text.
        $this->assertSame('Failed: Create database shop_main', $text('Panel')->subject);
        $this->assertStringContainsString('The error: dial tcp 10.0.0.5:3306: connection refused', $text('Panel')->body);
        $this->assertNull($text('Panel')->customer_id);
        $this->assertSame('Northwind: Create database shop_main', $text('Acme account')->subject);
        $this->assertSame('Acme Ltd: Create database shop_main failed. The step "Create" failed on the server. Your provider can see the details.', $text('Acme account')->body);
        $this->assertSame($customer->id, $text('Acme account')->customer_id);
        $this->assertStringStartsWith(explode(' ', $owner->name)[0], $text('Acme owner')->body);
        $this->assertSame($customer->id, $text('Acme owner')->customer_id);
        // The reseller account gets the template of the panel, with the text for customers.
        $this->assertSame('Failed: Create database shop_main', $text('Northwind account')->subject);
        $this->assertStringNotContainsString('10.0.0.5', $text('Northwind account')->body);
        $this->assertStringNotContainsString('Hello', $text('Northwind account')->body);

        // One message for each channel and job.
        app(JobOutcome::class)->finish($job->fresh(), JobState::Failed, 'dial tcp 10.0.0.5:3306: connection refused');
        app(Notifier::class)->jobFailed($job->fresh(), $website);
        $this->assertSame(4, NotificationDelivery::whereNotNull('channel_id')->count());
        $this->assertSame(4, count(Queue::pushed(SendChannelNotification::class)));
        // The email of the owner stays off.
        $this->assertFalse(NotificationDelivery::where('user_id', $owner->id)->exists());
    }

    public function test_the_hourly_limit_counts_each_channel_and_event(): void
    {
        $customer = $this->customer();
        $owner = $this->user(Role::Owner, $customer);
        $this->channel(['user_id' => $owner->id, 'name' => 'Mine', 'events' => ['usage.alert', 'uptime.down']]);
        $values = ['resource' => 'Disk', 'website' => 'shop', 'used' => '9 GB', 'limit' => '10 GB', 'percent' => 91, 'level' => 'warning'];
        for ($i = 0; $i < Notifier::MAX_PER_HOUR - 5; $i++) {
            app(Notifier::class)->usageAlert($customer, $values, "usage:{$i}");
        }
        // A channel that is added later has its own limit.
        $this->channel(['customer_id' => $customer->id, 'name' => 'Account', 'events' => ['usage.alert']]);
        for (; $i < Notifier::MAX_PER_HOUR + 3; $i++) {
            app(Notifier::class)->usageAlert($customer, $values, "usage:{$i}");
        }
        $this->assertSame(['Account' => 8, 'Mine' => Notifier::MAX_PER_HOUR], NotificationDelivery::whereNotNull('channel_id')->where('event', 'usage.alert')->orderBy('recipient')->pluck('recipient')->countBy()->all());
        // A different event has its own limit, and the limit ends after one hour.
        $this->assertSame(1, app(Fanout::class)->send(NotificationEvent::UptimeDown, [$owner], ['website' => 'shop'], 'uptime:1'));
        $this->travel(61)->minutes();
        $this->assertSame(2, app(Fanout::class)->send(NotificationEvent::UsageAlert, [$owner], $values, 'usage:new'));
    }

    public function test_the_hosts_of_each_type(): void
    {
        $owner = $this->actingWith($this->user(Role::Owner, $this->customer()));
        $add = fn (array $values) => $this->postJson('/api/v1/notification-channels', $values + ['scope' => 'personal', 'name' => 'Channel', 'events' => ['job.failed']]);

        $add(['type' => 'slack', 'url' => 'https://hooks.slack.com.evil.example/services/T/B/X'])->assertUnprocessable()->assertJsonValidationErrors('url');
        $add(['type' => 'slack', 'url' => 'http://hooks.slack.com/services/T/B/X'])->assertUnprocessable()->assertJsonValidationErrors('url');
        $add(['type' => 'slack', 'url' => 'https://user:pw@hooks.slack.com/services/T/B/X'])->assertUnprocessable()->assertJsonValidationErrors('url');
        $add(['type' => 'slack', 'url' => 'https://hooks.slack.com/triggers/T/B/X'])->assertUnprocessable()->assertJsonValidationErrors('url');
        $add(['type' => 'slack', 'url' => self::SLACK])->assertCreated()->assertJson(['type' => 'slack', 'target' => 'hooks.slack.com/…/a1B2', 'scope' => 'personal', 'canEdit' => true])->assertJsonMissingPath('secret');
        $add(['type' => 'teams', 'url' => 'https://example.webhook.office.com/webhookb2/abc/IncomingWebhook/def'])->assertUnprocessable()
            ->assertJsonPath('errors.url.0', fn (string $e) => str_contains($e, 'retired'));
        $add(['type' => 'teams', 'url' => 'https://logic.azure.com.example.org/workflows/x'])->assertUnprocessable()->assertJsonValidationErrors('url');
        $add(['type' => 'teams', 'url' => self::TEAMS])->assertCreated()->assertJson(['target' => 'prod-12.westeurope.logic.azure.com/…/Wf9z']);
        $add(['type' => 'teams', 'url' => 'https://default0123.environment.api.powerplatform.com:443/powerautomate/automations/direct/workflows/abc/triggers/manual/paths/invoke?api-version=1&sig=x'])->assertCreated();
        $add(['type' => 'discord', 'url' => 'https://discord.example.com/api/webhooks/1/abc'])->assertUnprocessable()->assertJsonValidationErrors('url');
        $add(['type' => 'discord', 'url' => 'https://discord.com/api/webhooks/abc/def'])->assertUnprocessable()->assertJsonValidationErrors('url');
        $add(['type' => 'discord', 'url' => 'https://discordapp.com/api/webhooks/123/x-y_Z'])->assertCreated();
        $add(['type' => 'discord', 'url' => self::DISCORD])->assertCreated()->assertJson(['target' => 'discord.com/…/dc7Q']);
        $add(['type' => 'telegram', 'botToken' => 'not-a-token', 'chatId' => 'x'])->assertUnprocessable()->assertJsonValidationErrors(['botToken', 'chatId']);
        $add(['type' => 'telegram', 'botToken' => self::BOT, 'chatId' => '-1001234567890'])->assertCreated()->assertJson(['target' => 'chat -100123…90']);
        foreach (['https://localhost/hook', 'https://10.0.0.5/hook', 'https://[::1]/hook', 'https://[::ffff:127.0.0.1]/hook', 'https://169.254.169.254/latest', 'https://printer.local/hook', 'https://intranet/hook'] as $url) {
            $add(['type' => 'webhook', 'url' => $url])->assertUnprocessable()->assertJsonValidationErrors('url');
        }
        // A host that resolves to a private address.
        // The error does not show the private address.
        $add(['type' => 'webhook', 'url' => 'https://intranet.example.net/hook'])->assertUnprocessable()
            ->assertJsonPath('errors.url.0', 'intranet.example.net does not have a public address. The panel connects only to public addresses.');
        $add(['type' => 'webhook', 'url' => 'https://unknown.example.net/hook'])->assertUnprocessable()->assertJsonValidationErrors('url');
        $add(['type' => 'webhook', 'url' => self::WEBHOOK])->assertCreated()->assertJson(['target' => 'hooks.example.net/…/nbox']);
        $this->assertSame(7, NotificationChannel::where('user_id', $owner->id)->count());

        // The limit of each owner.
        for ($i = 7; $i < NotificationChannel::MAX_PER_OWNER; $i++) {
            $add(['type' => 'slack', 'url' => self::SLACK])->assertCreated();
        }
        $add(['type' => 'slack', 'url' => self::SLACK])->assertUnprocessable()->assertJsonValidationErrors('scope');
        $this->postJson('/api/v1/notification-channels', ['scope' => 'account', 'type' => 'slack', 'name' => 'Account', 'url' => self::SLACK, 'events' => ['job.failed']])->assertCreated();
    }

    public function test_the_strict_outbound_mode(): void
    {
        foreach (['10.0.0.1', '172.16.5.4', '192.168.1.1', '127.0.0.1', '169.254.169.254', '169.254.77.1', '100.64.0.1', '0.0.0.0', '224.0.0.1', '::1', '::ffff:10.0.0.1', '::ffff:127.0.0.1', 'fd12:3456::1', 'fe80::1', 'ff02::1', '64:ff9b::a00:1', 'not an ip'] as $ip) {
            $this->assertFalse(StrictOutbound::permits($ip), $ip);
        }
        foreach (['203.0.113.10', '8.8.8.8', '2001:4860:4860::8888'] as $ip) {
            $this->assertTrue(StrictOutbound::permits($ip), $ip);
        }
        $outbound = app(StrictOutbound::class);
        // IPv4 first.
        $this->assertSame(['203.0.113.13', '2001:db8::13'], $outbound->addresses('api.telegram.org'));
        foreach (['intranet.example.net' => 'intranet.example.net does not have a public address', 'nowhere.example.net' => 'cannot find the address'] as $host => $error) {
            try {
                $outbound->addresses($host);
                $this->fail("The panel connected to {$host}.");
            } catch (ChannelFailed $e) {
                $this->assertStringContainsString($error, $e->getMessage());
                $this->assertStringNotContainsString('10.0.0.7', $e->getMessage());
            }
        }

        // The DNS of a channel changes to a private address: the panel sends nothing.
        $user = $this->actingWith($this->user(Role::Owner, $this->customer()));
        $channel = $this->channel(['user_id' => $user->id]);
        $respond = fn () => Http::response('ok');
        Http::fake(function () use (&$respond) {
            return $respond();
        });
        foreach (['10.0.0.9', '::ffff:127.0.0.1', '169.254.169.254', 'fd00::1'] as $ip) {
            $this->dns['hooks.slack.com'] = ['203.0.113.10', $ip];
            $this->postJson("/api/v1/notification-channels/{$channel->id}/test")->assertUnprocessable()
                ->assertJson(['ok' => false, 'message' => 'The panel could not connect to Slack. hooks.slack.com does not have a public address. The panel connects only to public addresses.']);
        }
        Http::assertNothingSent();
        $this->assertStringContainsString('does not have a public address', $channel->fresh()->last_error);

        // The error of a connection has no address and no token.
        $this->dns['hooks.slack.com'] = ['203.0.113.10'];
        $respond = fn () => throw new ConnectionException('cURL error 28: Operation timed out after 10001 milliseconds (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for '.self::SLACK);
        $this->postJson("/api/v1/notification-channels/{$channel->id}/test")->assertUnprocessable()->assertJson(['message' => 'The panel could not connect to Slack. No answer in 10 seconds.']);
        // The panel does not follow a redirect.
        $respond = fn () => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data']);
        $this->postJson("/api/v1/notification-channels/{$channel->id}/test")->assertUnprocessable()->assertJson(['message' => 'Slack answered with HTTP status 302.']);
        $this->assertStringNotContainsString('test-webhook', (string) $channel->fresh()->last_error);
    }

    public function test_the_permissions_of_each_role(): void
    {
        $reseller = $this->customer(null, ['role' => 'reseller']);
        $resellerUser = $this->user(Role::Reseller, $reseller);
        $customer = $this->customer(null, ['reseller_id' => $reseller->id]);
        $owner = $this->user(Role::Owner, $customer);
        $viewer = $this->user(Role::Owner, $customer);
        $viewer->update(['team_role' => TeamRole::Viewer]);
        $collaborator = $this->user(Role::Owner, $customer);
        $collaborator->update(['team_role' => TeamRole::Collaborator]);
        $admin = $this->user();
        $stranger = $this->user(Role::Owner, $this->customer());
        $account = $this->channel(['customer_id' => $customer->id, 'name' => 'Acme']);
        $panel = $this->channel(['name' => 'Panel']);
        $resellerChannel = $this->channel(['customer_id' => $reseller->id, 'name' => 'Northwind']);
        $ownerChannel = $this->channel(['user_id' => $owner->id, 'name' => 'Olu']);
        $new = ['type' => 'slack', 'name' => 'New', 'url' => self::SLACK, 'events' => ['job.failed']];

        // A manager of the owner sees and changes its own and the account channels.
        $this->actingWith($owner);
        $this->getJson('/api/v1/notification-channels')->assertOk()
            ->assertJsonPath('data.*.name', ['Acme', 'Olu'])->assertJsonPath('data.*.canEdit', [true, true])->assertJsonPath('scopes.*.scope', ['personal', 'account']);
        $this->patchJson("/api/v1/notification-channels/{$account->id}", ['name' => 'Acme alerts'])->assertOk()->assertJson(['name' => 'Acme alerts']);
        $this->patchJson("/api/v1/notification-channels/{$panel->id}", ['name' => 'x'])->assertNotFound();
        $this->patchJson("/api/v1/notification-channels/{$resellerChannel->id}", ['name' => 'x'])->assertNotFound();

        // A support session changes the account channels, but not the personal channels.
        $this->totp($admin);
        $support = $owner->createToken(SupportSession::NAME, $owner->sessionScopes(), now()->addHour());
        $support->accessToken->forceFill(['kind' => AccessToken::SUPPORT, 'impersonator_id' => $admin->id])->save();
        $this->app['auth']->forgetGuards();
        $staff = fn () => $this->withToken($support->plainTextToken);
        $staff()->getJson('/api/v1/notification-channels')->assertOk()
            ->assertJsonPath('data.*.name', ['Acme alerts', 'Olu'])->assertJsonPath('data.*.canEdit', [true, false])->assertJsonPath('scopes.*.scope', ['account']);
        $staff()->postJson('/api/v1/notification-channels', $new + ['scope' => 'personal'])->assertForbidden();
        $staff()->patchJson("/api/v1/notification-channels/{$ownerChannel->id}", ['name' => 'x'])->assertForbidden();
        $staff()->postJson("/api/v1/notification-channels/{$ownerChannel->id}/test")->assertForbidden();
        $staff()->deleteJson("/api/v1/notification-channels/{$ownerChannel->id}")->assertForbidden();
        $staff()->patchJson("/api/v1/notification-channels/{$account->id}", ['enabled' => true])->assertOk();
        $this->assertSame('Olu', $ownerChannel->fresh()->name);
        $this->app['auth']->forgetGuards();

        // A viewer reads the account channels and changes only its own channels.
        $this->actingWith($viewer, TeamRole::Viewer->scopes(Role::Owner));
        $this->getJson('/api/v1/notification-channels')->assertOk()->assertJsonPath('data.*.name', ['Acme alerts'])->assertJsonPath('data.0.canEdit', false)->assertJsonPath('scopes.*.scope', ['personal']);
        $this->patchJson("/api/v1/notification-channels/{$account->id}", ['enabled' => false])->assertForbidden();
        $this->postJson("/api/v1/notification-channels/{$account->id}/test")->assertForbidden();
        $this->deleteJson("/api/v1/notification-channels/{$account->id}")->assertForbidden();
        $this->postJson('/api/v1/notification-channels', $new + ['scope' => 'account'])->assertForbidden();
        $this->postJson('/api/v1/notification-channels', $new + ['scope' => 'personal'])->assertCreated();
        $this->patchJson("/api/v1/notification-channels/{$ownerChannel->id}", ['name' => 'x'])->assertNotFound();

        // A collaborator has no notifications scope: it does not see the account channels.
        $this->actingWith($collaborator, TeamRole::Collaborator->scopes(Role::Owner));
        $this->getJson('/api/v1/notification-channels')->assertOk()->assertJsonPath('data', [])->assertJsonPath('scopes.*.scope', ['personal']);
        $this->patchJson("/api/v1/notification-channels/{$account->id}", ['name' => 'x'])->assertNotFound();
        $this->postJson('/api/v1/notification-channels', $new + ['scope' => 'personal'])->assertCreated();

        // A reseller sees its own account, not the accounts of its customers.
        $this->actingWith($resellerUser);
        $this->getJson('/api/v1/notification-channels')->assertOk()->assertJsonPath('data.*.name', ['Northwind']);
        $this->patchJson("/api/v1/notification-channels/{$account->id}", ['name' => 'x'])->assertNotFound();
        $this->postJson('/api/v1/notification-channels', $new + ['scope' => 'panel'])->assertForbidden();

        // An administrator has the panel channels, and no account.
        $this->actingWith($admin);
        $this->getJson('/api/v1/notification-channels')->assertOk()->assertJsonPath('data.*.name', ['Panel'])->assertJsonPath('scopes.*.scope', ['personal', 'panel']);
        $this->patchJson("/api/v1/notification-channels/{$ownerChannel->id}", ['name' => 'x'])->assertNotFound();
        $this->postJson('/api/v1/notification-channels', $new + ['scope' => 'account'])->assertForbidden();
        $this->postJson('/api/v1/notification-channels', $new + ['scope' => 'panel', 'events' => ['server.offline']])->assertCreated()->assertJson(['scope' => 'panel']);
        // An operator reads the panel channels.
        $operator = $this->user();
        $operator->update(['team_role' => TeamRole::Operator]);
        $this->actingWith($operator, TeamRole::Operator->scopes(Role::Administrator));
        $this->getJson('/api/v1/notification-channels')->assertOk()->assertJsonPath('data.0.canEdit', false);
        $this->deleteJson("/api/v1/notification-channels/{$panel->id}")->assertForbidden();

        // A different customer and a plugin.
        $this->actingWith($stranger);
        $this->getJson('/api/v1/notification-channels')->assertOk()->assertJsonPath('data', []);
        $this->deleteJson("/api/v1/notification-channels/{$account->id}")->assertNotFound();
        $this->postJson("/api/v1/notification-channels/{$account->id}/test")->assertNotFound();
        $this->actingWith($this->plugin(), ['notifications:read', 'notifications:write']);
        $this->getJson('/api/v1/notification-channels')->assertForbidden();
        // A token with no scope of the area.
        $this->actingWith($owner, ['websites:read']);
        $this->getJson('/api/v1/notification-channels')->assertForbidden();

        $this->actingWith($owner);
        $this->deleteJson("/api/v1/notification-channels/{$account->id}")->assertNoContent();
        $this->assertNull($account->fresh());
        $this->assertEqualsCanonicalizing(['Added notification channel', 'Changed notification channel', 'Removed notification channel'], AuditEntry::where('target', 'like', 'Acme%')->orWhere('target', 'like', 'New%')->pluck('action')->unique()->values()->all());
    }

    public function test_the_secret_of_a_webhook_shows_one_time_and_signs_the_test_message(): void
    {
        $this->actingWith($this->user(Role::Owner, $this->customer()));
        $created = $this->postJson('/api/v1/notification-channels', ['scope' => 'personal', 'type' => 'webhook', 'name' => 'Inbox', 'url' => self::WEBHOOK, 'events' => ['job.failed']])
            ->assertCreated()->json();
        $this->assertSame(40, strlen($created['secret']));
        $id = $created['id'];
        $list = $this->getJson('/api/v1/notification-channels')->assertOk();
        $this->assertArrayNotHasKey('secret', $list->json('data.0'));
        $this->assertStringNotContainsString('cloudfactory', $list->getContent());
        $raw = (string) DB::table('notification_channels')->where('id', $id)->value('config');
        $this->assertStringNotContainsString('hooks.example.net', $raw);
        $this->assertStringNotContainsString($created['secret'], $raw);
        $this->assertSame($created['secret'], NotificationChannel::find($id)->config['secret']);

        // A change of the name keeps the secret. A new secret shows one time.
        $this->patchJson("/api/v1/notification-channels/{$id}", ['name' => 'Inbox 2'])->assertOk()->assertJsonMissingPath('secret');
        $secret = $this->patchJson("/api/v1/notification-channels/{$id}", ['newSecret' => true])->assertOk()->json('secret');
        $this->assertNotSame($created['secret'], $secret);
        $this->assertSame(40, strlen($secret));

        $signature = null;
        Http::fake(function (HttpRequest $request) use (&$signature, $secret) {
            [$t, $v1] = explode(',', $request->header('Cloudfactory-Signature')[0]);
            $signature = hash_equals(hash_hmac('sha256', substr($t, 2).'.'.$request->body(), $secret), substr($v1, 3));
            $this->assertSame('test', $request['event']);

            return Http::response('', 204);
        });
        $this->postJson("/api/v1/notification-channels/{$id}/test")->assertOk()->assertJson(['ok' => true]);
        $this->assertTrue($signature);
        $this->assertNotNull(NotificationChannel::find($id)->last_sent_at);
        $this->patchJson("/api/v1/notification-channels/{$id}", ['url' => 'https://hooks.example.net/new'])->assertOk()->assertJson(['target' => 'hooks.example.net']);
        $this->assertSame($secret, NotificationChannel::find($id)->config['secret']);
        // A change checks the new address and the events again.
        $this->patchJson("/api/v1/notification-channels/{$id}", ['url' => 'https://intranet.example.net/hook'])->assertUnprocessable()
            ->assertJsonPath('errors.url.0', 'intranet.example.net does not have a public address. The panel connects only to public addresses.');
        $this->patchJson("/api/v1/notification-channels/{$id}", ['url' => 'https://10.0.0.5/hook'])->assertUnprocessable()->assertJsonValidationErrors('url');
        $this->patchJson("/api/v1/notification-channels/{$id}", ['events' => []])->assertUnprocessable()->assertJsonValidationErrors('events');
        $this->patchJson("/api/v1/notification-channels/{$id}", ['events' => ['server.offline']])->assertUnprocessable()->assertJsonValidationErrors('events.0');
        $this->assertSame(['https://hooks.example.net/new', ['job.failed']], [NotificationChannel::find($id)->config['url'], NotificationChannel::find($id)->events]);
        $this->assertSame(['Added notification channel', 'Changed notification channel', 'Made a new secret for notification channel', 'Sent test message to notification channel', 'Changed notification channel'], AuditEntry::orderBy('id')->pluck('action')->all());
        $this->assertStringNotContainsString('hooks.example.net', AuditEntry::pluck('target')->implode(' '));

        // Only a webhook has a secret.
        $slack = $this->postJson('/api/v1/notification-channels', ['scope' => 'personal', 'type' => 'slack', 'name' => 'Slack', 'url' => self::SLACK, 'events' => ['job.failed']])->assertCreated()->json('id');
        $this->patchJson("/api/v1/notification-channels/{$slack}", ['newSecret' => true])->assertUnprocessable()->assertJsonValidationErrors('newSecret');
        $this->patchJson("/api/v1/notification-channels/{$slack}", ['url' => 'https://example.com/x'])->assertUnprocessable()->assertJsonValidationErrors('url');
    }

    public function test_the_test_message_and_the_token_of_telegram_stays_secret(): void
    {
        $this->actingWith($this->user(Role::Owner, $this->customer()));
        $id = $this->postJson('/api/v1/notification-channels', ['scope' => 'account', 'type' => 'telegram', 'name' => 'Status', 'botToken' => self::BOT, 'chatId' => '@status_acme', 'events' => ['job.failed']])
            ->assertCreated()->assertJson(['target' => 'chat @status_acme'])->json('id');
        $respond = fn () => Http::response(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: chat not found'], 400);
        Http::fake(function () use (&$respond) {
            return $respond();
        });
        $answer = $this->postJson("/api/v1/notification-channels/{$id}/test")->assertUnprocessable()
            ->assertJson(['ok' => false, 'message' => 'Telegram answered with HTTP status 400. The answer is "Bad Request: chat not found".']);
        Http::assertSent(fn (HttpRequest $r) => $r['chat_id'] === '@status_acme' && str_starts_with($r['text'], 'Test message from Cloudfactory'));
        $this->assertSame('Telegram answered with HTTP status 400. The answer is "Bad Request: chat not found".', NotificationChannel::find($id)->last_error);
        $list = $this->getJson('/api/v1/notification-channels')->assertOk()->assertJsonPath('data.0.lastError', 'Telegram answered with HTTP status 400. The answer is "Bad Request: chat not found".');
        foreach ([$answer->getContent(), $list->getContent(), AuditEntry::pluck('target')->implode(' ')] as $text) {
            $this->assertStringNotContainsString('TEST-token-of-the-bot', $text);
        }

        // A new bot token: the chat stays, and the error goes.
        $this->patchJson("/api/v1/notification-channels/{$id}", ['botToken' => '987654321:TEST-new-token-of-the-bot-in-the-tests'])->assertOk()->assertJson(['target' => 'chat @status_acme', 'lastError' => null]);
        $respond = fn () => Http::response(['ok' => true, 'result' => []]);
        $this->postJson("/api/v1/notification-channels/{$id}/test")->assertOk()->assertJson(['ok' => true]);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/bot987654321:'));
        $this->assertNotNull(NotificationChannel::find($id)->last_sent_at);
    }

    public function test_a_failed_message_tries_again_and_then_shows_the_error(): void
    {
        $customer = $this->customer();
        $owner = $this->user(Role::Owner, $customer);
        $channel = $this->channel(['user_id' => $owner->id, 'name' => 'Mine', 'events' => ['uptime.down']]);
        Http::fake(['*' => Http::response('no_service', 404)]);
        app(Fanout::class)->send(NotificationEvent::UptimeDown, [$owner], ['website' => 'shop', 'url' => 'https://shop/', 'error' => 'HTTP status 503.', 'since' => 'now'], 'uptime:1');
        $delivery = NotificationDelivery::whereNotNull('channel_id')->sole();
        $job = Queue::pushed(SendChannelNotification::class)->first();
        app()->call([$job, 'handle']);
        $this->assertSame(['queued', 1, 'Slack answered with HTTP status 404. The answer is "no_service".'], [$delivery->fresh()->state, $delivery->fresh()->attempts, $delivery->fresh()->error]);
        $this->assertNull($channel->fresh()->last_error);
        app()->call([$job, 'handle']);
        app()->call([$job, 'handle']);
        $this->assertSame('failed', $delivery->fresh()->state);
        $this->assertSame('Slack answered with HTTP status 404. The answer is "no_service".', $channel->fresh()->last_error);

        // A channel that is off gets nothing, and a message in the queue is not sent.
        app(Fanout::class)->send(NotificationEvent::UptimeDown, [$owner], ['website' => 'shop'], 'uptime:2');
        $channel->update(['enabled' => false]);
        $this->sendQueued();
        $this->assertSame('skipped', NotificationDelivery::where('dedupe_key', 'uptime:2')->value('state'));
        $this->assertSame(0, app(Fanout::class)->send(NotificationEvent::UptimeDown, [$owner], ['website' => 'shop'], 'uptime:3'));
    }

    public function test_the_messages_use_their_own_queue_and_stop_after_too_many_failures(): void
    {
        $owner = $this->user(Role::Owner, $this->customer());
        $channel = $this->channel(['user_id' => $owner->id, 'name' => 'Mine', 'events' => ['uptime.down']]);
        $respond = fn () => Http::response('', 500);
        Http::fake(function () use (&$respond) {
            return $respond();
        });
        $send = function (string $key) use ($owner): ?SendChannelNotification {
            app(Fanout::class)->send(NotificationEvent::UptimeDown, [$owner], ['website' => 'shop'], $key);

            return NotificationDelivery::where('dedupe_key', $key)->value('state') === 'queued' ? Queue::pushed(SendChannelNotification::class)->last() : null;
        };
        $fail = function (SendChannelNotification $job): void {
            for ($i = 0; $i < SendChannelNotification::ATTEMPTS; $i++) {
                app()->call([$job, 'handle']);
            }
        };
        for ($n = 1; $n < NotificationChannel::MAX_FAILURES; $n++) {
            $fail($send("uptime:{$n}"));
        }
        Queue::assertPushedOn(SendChannelNotification::QUEUE, SendChannelNotification::class);
        $this->assertSame([NotificationChannel::MAX_FAILURES - 1, 'Slack answered with HTTP status 500.'], [$channel->fresh()->failures, $channel->fresh()->last_error]);

        // Two messages in the queue: the first one fails, so the panel does not send the second one.
        $last = $send('uptime:last');
        $next = $send('uptime:next');
        $fail($last);
        app()->call([$next, 'handle']);
        $this->assertSame(['skipped', Texts::PAUSED], [NotificationDelivery::where('dedupe_key', 'uptime:next')->value('state'), NotificationDelivery::where('dedupe_key', 'uptime:next')->value('error')]);
        $this->assertSame('Slack answered with HTTP status 500. '.Texts::PAUSED, $channel->fresh()->last_error);
        Http::assertSentCount(NotificationChannel::MAX_FAILURES * SendChannelNotification::ATTEMPTS);
        // A new event gets no job in the queue.
        $jobs = Queue::pushed(SendChannelNotification::class)->count();
        $this->assertSame(0, app(Fanout::class)->send(NotificationEvent::UptimeDown, [$owner], ['website' => 'shop'], 'uptime:paused'));
        $this->assertSame($jobs, Queue::pushed(SendChannelNotification::class)->count());
        $this->assertSame('skipped', NotificationDelivery::where('dedupe_key', 'uptime:paused')->value('state'));

        // A failed test message keeps the channel stopped. A test message that succeeds starts it again.
        $this->actingWith($owner);
        $this->postJson("/api/v1/notification-channels/{$channel->id}/test")->assertUnprocessable();
        $this->assertSame('Slack answered with HTTP status 500. '.Texts::PAUSED, $channel->fresh()->last_error);
        $respond = fn () => Http::response('ok');
        $this->postJson("/api/v1/notification-channels/{$channel->id}/test")->assertOk();
        $this->assertSame([0, null], [$channel->fresh()->failures, $channel->fresh()->last_error]);
        $this->assertNotNull($send('uptime:again'));
    }

    public function test_the_demonstration_mode_sends_nothing_and_fails_on_request(): void
    {
        config(['demo.enabled' => true]);
        $this->app->forgetInstance(ChannelTransport::class);
        $transport = app(ChannelTransport::class);
        $this->assertInstanceOf(DemoChannelTransport::class, $transport);
        $owner = $this->actingWith($this->user(Role::Owner, $this->customer()));
        $add = fn (string $name, string $url) => $this->postJson('/api/v1/notification-channels', ['scope' => 'personal', 'type' => 'webhook', 'name' => $name, 'url' => $url, 'events' => ['job.failed']]);

        // The demonstration mode does not ask the DNS, but it has the same rules for the address.
        $ok = $add('Inbox', 'https://nowhere.example.net/hook')->assertCreated()->json('id');
        $add('Private', 'https://10.0.0.5/hook')->assertUnprocessable()->assertJsonValidationErrors('url');
        $fail = $add('Broken', 'https://hooks.example.net/fail')->assertCreated()->json('id');
        $this->postJson("/api/v1/notification-channels/{$ok}/test")->assertOk()->assertJson(['ok' => true]);
        $this->postJson("/api/v1/notification-channels/{$fail}/test")->assertUnprocessable()->assertJson(['message' => 'Webhook answered with HTTP status 404.']);

        $this->assertSame(2, app(Fanout::class)->send(NotificationEvent::JobFailed, [$owner], ['job' => 'Create database', 'website' => 'shop', 'server' => 'web-1', 'error' => 'Disk full', 'time' => 'now'], 'job:1'));
        $this->sendQueued();
        $this->assertSame('sent', NotificationDelivery::where('recipient', 'Inbox')->value('state'));
        $this->assertSame(['queued', 'Webhook answered with HTTP status 404.'], [NotificationDelivery::where('recipient', 'Broken')->value('state'), NotificationDelivery::where('recipient', 'Broken')->value('error')]);
        $this->assertSame(['test', 'job.failed'], array_column(array_column($transport->sent, 'payload'), 'event'));
        Http::assertNothingSent();
    }

    public function test_a_member_with_a_list_of_websites_has_only_personal_channels(): void
    {
        $customer = $this->customer();
        $website = $this->website($customer, $this->server(), $this->image(), 'shop.example.com');
        $member = $this->user(Role::Owner, $customer);
        $member->forceFill(['team_role' => TeamRole::Viewer, 'limited_websites' => true])->save();
        $member->websites()->sync([$website->id]);
        $account = $this->channel(['customer_id' => $customer->id, 'name' => 'Account']);
        $new = ['type' => 'slack', 'name' => 'Mine', 'url' => self::SLACK, 'events' => ['job.failed']];

        // Also with the scope notifications, the member does not see the account channels.
        $this->actingWith($member, ['notifications:read', 'notifications:write', 'tokens:read', 'tokens:write']);
        $this->getJson('/api/v1/notification-channels')->assertOk()->assertJsonPath('data', [])->assertJsonPath('scopes.*.scope', ['personal']);
        $this->postJson('/api/v1/notification-channels', $new + ['scope' => 'account'])->assertForbidden();
        $this->patchJson("/api/v1/notification-channels/{$account->id}", ['name' => 'x'])->assertNotFound();
        $id = $this->postJson('/api/v1/notification-channels', $new + ['scope' => 'personal'])->assertCreated()->json('id');
        $this->getJson('/api/v1/notification-channels')->assertOk()->assertJsonPath('data.*.id', [$id]);
        Http::fake(['*' => Http::response('ok')]);
        $this->postJson("/api/v1/notification-channels/{$id}/test")->assertOk();
        $this->deleteJson("/api/v1/notification-channels/{$id}")->assertNoContent();
        // The other routes of the account stay closed.
        $this->getJson('/api/v1/notifications')->assertForbidden();
    }

    public function test_the_sent_list_shows_the_channel_messages_to_the_users_who_can_see_them(): void
    {
        $customer = $this->customer();
        $owner = $this->user(Role::Owner, $customer);
        $colleague = $this->user(Role::Owner, $customer);
        $admin = $this->user();
        $mine = $this->channel(['user_id' => $owner->id, 'name' => 'Mine', 'type' => 'discord', 'config' => ['url' => self::DISCORD]]);
        $this->channel(['name' => 'Panel']);
        $this->channel(['customer_id' => $customer->id, 'name' => 'Account']);
        app(Notifier::class)->newDevice($owner, 'Firefox on Linux', '203.0.113.7');
        app(Notifier::class)->serverOffline($this->server(['name' => 'web-2']));
        app(Notifier::class)->usageAlert($customer, ['resource' => 'Disk', 'website' => 'shop', 'used' => '9 GB', 'limit' => '10 GB', 'percent' => 91, 'level' => 'warning'], 'usage:1');

        $this->actingWith($owner);
        $rows = $this->getJson('/api/v1/notifications?via=channel')->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(['Account', 'Mine', 'Mine'], array_column($rows, 'recipient'));
        $row = collect($rows)->firstWhere('event', 'signin.new_device');
        $this->assertSame(['id' => $mine->id, 'type' => 'discord', 'name' => 'Mine'], $row['channel']);
        $this->assertNull(collect($this->getJson('/api/v1/notifications?via=email')->assertOk()->json('data'))->firstWhere('channel', '!=', null));
        // A channel message is not sent again: the channel has a test message.
        $this->postJson("/api/v1/notifications/{$row['id']}/retry")->assertForbidden();
        $this->actingWith($admin);
        $this->postJson("/api/v1/notifications/{$row['id']}/retry")->assertStatus(409);

        // A colleague does not see the sign-in of the owner, nor the panel channel.
        $this->actingWith($colleague);
        $this->assertSame(['Account', 'Mine'], collect($this->getJson('/api/v1/notifications?via=channel')->assertOk()->json('data'))->pluck('recipient')->sort()->values()->all());
        $this->actingWith($admin);
        $this->assertContains('Panel', array_column($this->getJson('/api/v1/notifications?via=channel')->assertOk()->json('data'), 'recipient'));
        $this->getJson('/api/v1/notifications?via=sms')->assertUnprocessable();
        // A customer or a user that is removed takes its channels and their messages.
        Customer::find($customer->id)->delete();
        $this->assertSame(['Mine', 'Mine', 'Panel'], $this->deliveredTo());
        $owner->delete();
        $this->assertSame(['Panel'], $this->deliveredTo());
    }

    public function test_a_chat_message_has_no_greeting(): void
    {
        $this->assertSame('Text', Fanout::withoutGreeting("Hello {{name}},\n\nText"));
        $this->assertSame('Text', Fanout::withoutGreeting("Hi {{ name }}!\r\n\r\nText"));
        $this->assertSame("Hello {{name}},\nand more\n\nText", Fanout::withoutGreeting("Hello {{name}},\nand more\n\nText"));
        $this->assertSame("Hello team,\n\nText {{name}}", Fanout::withoutGreeting("Hello team,\n\nText {{name}}"));
        $this->assertSame('Hello {{name}}', Fanout::withoutGreeting('Hello {{name}}'));
    }
}
