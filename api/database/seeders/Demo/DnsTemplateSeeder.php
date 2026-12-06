<?php

namespace Database\Seeders\Demo;

use App\Services\Dns\Templates;

/**
 * The DNS zone templates (docs/dns.md#zone-templates). The default template of the panel has a
 * CNAME record for www and the mail records of the brand. Northwind Agency has its own template
 * with its own SPF and DMARC records, for its zones and the zones of its customers.
 */
class DnsTemplateSeeder extends AreaSeeder
{
    public function run(): void
    {
        Templates::save(null, Templates::check([
            ['name' => 'www', 'type' => 'CNAME', 'value' => '{domain}'],
            ['name' => '@', 'type' => 'MX', 'value' => '{mailHost}', 'priority' => 10],
            ['name' => '@', 'type' => 'TXT', 'value' => 'v=spf1 mx -all'],
            ['name' => '_dmarc', 'type' => 'TXT', 'value' => 'v=DMARC1; p=quarantine'],
        ]));
        Templates::save($this->customer('ops@northwind.example.com'), Templates::check([
            ['name' => 'www', 'type' => 'CNAME', 'value' => '{domain}'],
            ['name' => '@', 'type' => 'MX', 'value' => '{mailHost}', 'priority' => 10],
            ['name' => '@', 'type' => 'TXT', 'value' => 'v=spf1 mx include:_spf.northwind.example.com -all'],
            ['name' => '_dmarc', 'type' => 'TXT', 'value' => 'v=DMARC1; p=reject; rua=mailto:dmarc@northwind.example.com'],
            ['name' => '@', 'type' => 'CAA', 'value' => '0 issue "letsencrypt.org"'],
        ]));
    }
}
