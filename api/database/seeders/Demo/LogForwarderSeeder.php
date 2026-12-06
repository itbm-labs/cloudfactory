<?php

namespace Database\Seeders\Demo;

use App\Models\LogForwarder;

/**
 * Log forwarding (docs/log-forwarding.md). The shop of Acme Ltd sends its logs to Grafana Cloud
 * Loki and its errors to a syslog service.
 */
class LogForwarderSeeder extends AreaSeeder
{
    public function run(): void
    {
        $shop = $this->website('shop.acme.example.com');
        (new LogForwarder)->forceFill([
            'website_id' => $shop->id, 'kind' => LogForwarder::LOKI, 'name' => 'Grafana Cloud',
            'url' => 'https://logs-prod-012.grafana.net/loki/api/v1/push', 'sources' => ['access', 'output', 'error'],
            'credentials' => ['username' => '1029384', 'password' => 'glc_demo-token'], 'enabled' => true,
            'created_at' => now()->subDays(9), 'updated_at' => now()->subDays(9),
        ])->save();
        (new LogForwarder)->forceFill([
            'website_id' => $shop->id, 'kind' => LogForwarder::SYSLOG, 'name' => 'Papertrail',
            'url' => 'syslog+tls://logs5.papertrailapp.com:21234', 'sources' => ['error'], 'enabled' => true,
            'created_at' => now()->subDays(3), 'updated_at' => now()->subDays(3),
        ])->save();
    }
}
