<?php

namespace Database\Seeders\Demo;

use App\Models\Project;
use App\Models\SecretAccount;
use App\Models\SecretRef;

/**
 * Secret managers (docs/secret-managers.md). Acme Ltd has a Vault account and a Doppler
 * account. The website shop.acme.example.com and the environment "production" of the project
 * "Shop" have references to them. Harbour Books has an Infisical account. The demonstration
 * mode connects to no secret manager: the values are "demo-" and the key.
 */
class SecretSeeder extends AreaSeeder
{
    public function run(): void
    {
        $acme = $this->customer('it@acme.example.com');
        $vault = SecretAccount::create([
            'customer_id' => $acme->id, 'kind' => SecretAccount::VAULT, 'name' => 'Acme Vault', 'address' => 'https://vault.acme.example.com:8200',
            'credentials' => ['token' => 'hvs.demo'], 'settings' => ['auth' => 'token', 'mount' => 'secret', 'authMount' => 'approle'],
            'checked_at' => now()->subHours(2),
        ]);
        $doppler = SecretAccount::create([
            'customer_id' => $acme->id, 'kind' => SecretAccount::DOPPLER, 'name' => 'Acme Doppler', 'address' => 'https://api.doppler.com',
            'credentials' => ['token' => 'dp.st.demo'], 'checked_at' => now()->subHours(2),
        ]);
        $shop = $this->website('shop.acme.example.com');
        foreach (['DATABASE_PASSWORD' => 'password', 'REDIS_PASSWORD' => 'redis_password'] as $name => $key) {
            SecretRef::create(['secret_account_id' => $vault->id, 'website_id' => $shop->id, 'name' => $name, 'path' => 'shop/production', 'key' => $key]);
        }
        $production = Project::where('customer_id', $acme->id)->where('name', 'Shop')->firstOrFail()->environments()->where('name', 'production')->firstOrFail();
        SecretRef::create(['secret_account_id' => $doppler->id, 'project_environment_id' => $production->id, 'name' => 'STRIPE_SECRET', 'path' => 'shop/prd', 'key' => 'STRIPE_SECRET_KEY']);

        SecretAccount::create([
            'customer_id' => $this->customer('it@harbourbooks.example.net')->id, 'kind' => SecretAccount::INFISICAL, 'name' => 'Harbour Infisical',
            'address' => 'https://app.infisical.com', 'credentials' => ['clientId' => 'demo-client', 'clientSecret' => 'demo-secret'],
            'settings' => ['projectId' => 'demo-project', 'environment' => 'prod'], 'checked_at' => now()->subDay(),
            'check_error' => 'Infisical refused the machine identity of the account Harbour Infisical (HTTP status 401).',
        ]);
    }
}
