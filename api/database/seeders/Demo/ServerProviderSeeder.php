<?php

namespace Database\Seeders\Demo;

use App\Demo\DemoServerHetzner;
use App\Demo\StableValues;
use App\Enums\Role;
use App\Models\JoinToken;
use App\Models\Plugin;
use App\Models\PluginKey;
use App\Models\ProviderServer;
use App\Models\ServerGroup;
use App\Models\ServerProviderAccount;
use App\Models\User;
use App\Services\Plugins\Manifest;
use App\Services\ServerProviders\Providers;
use Illuminate\Support\Str;

/**
 * Servers at cloud providers (docs/plugins.md#server-providers). The Hetzner Cloud servers
 * plugin (plugins/server-hetzner) has the account "Hetzner production". The demonstration mode
 * answers for the plugin with no Hetzner (App\Demo\DemoServerHetzner). web-4 waits to join, and
 * web-5 did not join in 60 minutes.
 */
class ServerProviderSeeder extends AreaSeeder
{
    public function run(): void
    {
        // The manifest with the signature of the sample key of DemoSeeder::plugins().
        $json = (string) json_encode(json_decode((string) file_get_contents(base_path('../plugins/server-hetzner/plugin.json')), true), JSON_UNESCAPED_SLASHES);
        $spec = Manifest::parse($json);
        openssl_sign($json, $signature, StableValues::ecKey('plugin key'), OPENSSL_ALGO_SHA256);
        $plugin = Plugin::create([
            'slug' => $spec['slug'], 'name' => $spec['name'], 'version' => $spec['version'], 'publisher' => $spec['publisher'],
            'manifest' => json_encode($spec, JSON_UNESCAPED_SLASHES), 'signature' => base64_encode($signature),
            'plugin_key_id' => PluginKey::where('name', 'Example Plugins Ltd')->value('id'), 'enabled' => true,
            'base_url' => rtrim((string) env('CF_DEMO_PLUGIN_URL', 'http://127.0.0.1:8000'), '/').'/demo-plugins/server-hetzner',
            'webhook_secret' => 'whsec_'.Str::random(40),
        ]);
        $user = User::create(['name' => "Plugin: {$spec['name']}", 'email' => "plugin-{$spec['slug']}@plugins.invalid", 'password' => Str::random(64), 'role' => Role::Administrator, 'plugin_id' => $plugin->id]);
        $plugin->update(['user_id' => $user->id]);
        $user->createToken('Plugin', $spec['scopes'], now()->addDays(365))->accessToken->forceFill(['last_used_at' => now()->subMinutes(3)])->save();

        $account = ServerProviderAccount::create([
            'plugin_id' => $plugin->id, 'provider' => 'hetzner', 'name' => 'Hetzner production',
            'credentials' => ['apiToken' => 'demo-'.Str::random(59), 'projectId' => '1234567'], 'account' => null, 'checked_at' => now()->subDays(12),
        ]);
        $account->forceFill(['created_at' => now()->subDays(12), 'updated_at' => now()->subDays(12)])->save();

        $catalogue = Providers::parseCatalogue(DemoServerHetzner::catalogue(), 'Hetzner');
        $europe = ServerGroup::where('name', 'Europe')->value('id');
        $this->providerServer($catalogue, $account, [
            'name' => 'web-4', 'location' => 'nbg1', 'server_type' => 'cx32', 'image' => 'debian-13', 'roles' => ['web'],
            'state' => ProviderServer::JOINING, 'provider_id' => '61822743', 'provider_state' => 'running',
            'addresses' => ['203.0.113.44', '2001:db8:44::1'], 'console_url' => 'https://console.hetzner.com/projects/1234567/servers/61822743/overview',
            'checked_at' => now()->subSeconds(40),
        ], 7, $europe);
        $this->providerServer($catalogue, $account, [
            'name' => 'web-5', 'location' => 'fsn1', 'server_type' => 'cax21', 'image' => 'ubuntu-26.04', 'roles' => ['web', 'database'],
            'state' => ProviderServer::FAILED, 'provider_id' => '61822519', 'provider_state' => 'running',
            'addresses' => ['203.0.113.45', '2001:db8:45::1'], 'console_url' => 'https://console.hetzner.com/projects/1234567/servers/61822519/overview',
            'checked_at' => now()->subMinutes(35),
            'error' => 'The server did not join the panel in 60 minutes. Open the console of Hetzner, and read /var/log/cloud-init-output.log on the server. Then delete the server.',
        ], 95, null);
    }

    /**
     * A server that the panel made at Hetzner some minutes ago, with its join token.
     *
     * @param  array<string, mixed>  $catalogue
     * @param  array<string, mixed>  $values
     */
    private function providerServer(array $catalogue, ServerProviderAccount $account, array $values, int $minutesAgo, ?string $groupId): void
    {
        $created = now()->subMinutes($minutesAgo);
        $location = collect($catalogue['locations'])->firstWhere('id', $values['location']);
        $type = collect($catalogue['serverTypes'])->firstWhere('id', $values['server_type']);
        $image = collect($catalogue['images'])->firstWhere('id', $values['image']);
        $price = collect($type['prices'])->firstWhere('location', $location['id']);
        [$join] = JoinToken::issue($created->copy()->addMinutes(60), $groupId, $location['name']);
        $row = ProviderServer::create($values + [
            'server_provider_account_id' => $account->id,
            'join_token_id' => $join->id,
            'spec' => [
                'locationName' => $location['name'],
                'serverTypeName' => $type['name'],
                'cpus' => $type['cpus'],
                'memoryBytes' => $type['memoryBytes'],
                'diskBytes' => $type['diskBytes'],
                'architecture' => $type['architecture'],
                'imageName' => $image['name'],
                'price' => ['monthly' => $price['monthly'], 'hourly' => $price['hourly'], 'currency' => $catalogue['currency']],
            ],
            'expires_at' => $created->copy()->addMinutes(60),
        ]);
        $row->forceFill(['created_at' => $created, 'updated_at' => $values['checked_at']])->save();
        $join->forceFill(['created_at' => $created, 'updated_at' => $created])->save();
    }
}
