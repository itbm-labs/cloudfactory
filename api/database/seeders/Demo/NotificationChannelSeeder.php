<?php

namespace Database\Seeders\Demo;

use App\Models\NotificationChannel;
use App\Services\Notifications\Channels\Webhook;

/**
 * Chat and webhook channels (docs/notification-channels.md): a personal Slack channel of the
 * owner, a Telegram channel of the account Acme Ltd, a Teams channel of the reseller, and two
 * channels of the panel. The Discord channel of the panel shows an error. The seeder makes no
 * deliveries.
 */
class NotificationChannelSeeder extends AreaSeeder
{
    public function run(): void
    {
        $this->add([
            'user_id' => $this->user('owner@example.com')->id,
            'type' => 'slack',
            'name' => '#acme-alerts',
            'config' => ['url' => 'https://hooks.slack.com/services/T0ACME0001/B0ALERTS01/demo-webhook-of-the-sample-data-3Zt1'],
            'events' => ['job.failed', 'backup.failed', 'certificate.expiring', 'signin.new_device', 'uptime.down', 'uptime.up'],
            'last_sent_at' => now()->subHours(2),
        ], 20);
        $this->add([
            'customer_id' => $this->customer('it@acme.example.com')->id,
            'type' => 'telegram',
            'name' => 'Acme on-call',
            'config' => ['botToken' => '7012345678:demo-token-of-the-sample-data_x9', 'chatId' => '-1002233445566'],
            'events' => ['uptime.down', 'uptime.up', 'malware.found'],
            'last_sent_at' => now()->subDays(3),
        ], 12);
        $this->add([
            'customer_id' => $this->customer('ops@northwind.example.com')->id,
            'type' => 'teams',
            'name' => 'Northwind support',
            'config' => ['url' => 'https://default4a7b1c2d.environment.api.powerplatform.com:443/powerautomate/automations/direct/workflows/5d1e8f0a2b3c4d5e6f70819a2b3cNw42/triggers/manual/paths/invoke?api-version=1&sp=%2Ftriggers%2Fmanual%2Frun&sv=1.0&sig=sampleSignatureOfTheDemo'],
            'events' => ['job.failed', 'backup.failed', 'account.suspended', 'usage.alert', 'deploy.attention'],
            'last_sent_at' => now()->subDay(),
        ], 30);
        $this->add([
            'type' => 'discord',
            'name' => 'Operations',
            'config' => ['url' => 'https://discord.com/api/webhooks/1180000000000000001/sampleTokenOfTheDemoData-Ops7'],
            'events' => ['job.failed', 'server.offline', 'malware.found'],
            'last_sent_at' => now()->subDays(6),
            'last_error' => 'Discord answered with HTTP status 404. The answer is "Unknown Webhook".',
        ], 40);
        $this->add([
            'type' => 'webhook',
            'name' => 'Incident tool',
            'config' => ['url' => 'https://incidents.example.net/hooks/cloudfactory', 'secret' => Webhook::newSecret()],
            'events' => ['server.offline', 'uptime.down', 'uptime.up'],
            'enabled' => false,
        ], 8);
    }

    /** @param array<string, mixed> $attributes */
    private function add(array $attributes, int $daysAgo): void
    {
        $channel = new NotificationChannel($attributes + ['enabled' => true]);
        $channel->created_at = now()->subDays($daysAgo);
        $channel->save();
    }
}
