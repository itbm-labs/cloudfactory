<?php

namespace Database\Seeders\Demo;

use App\Http\Controllers\Api\GitHubAppController;
use App\Models\GitHubApp;
use App\Models\GitHubInstallation;
use RuntimeException;

/**
 * The GitHub App of the panel and one GitHub account of Acme Ltd (docs/github-app.md). The
 * demonstration mode makes no request to GitHub: App\Demo\DemoGitHubApp gives the two sample
 * repositories of the account. The Git source of api.acme.example.com keeps its SSH address and
 * its deploy key, so that the demonstration shows both ways.
 */
class GitHubSeeder extends AreaSeeder
{
    public function run(): void
    {
        // A new key on each run. No answer of the API has it, so the fixtures stay the same.
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        if ($key === false || ! openssl_pkey_export($key, $pem)) {
            throw new RuntimeException('OpenSSL did not make a key.');
        }
        $app = GitHubApp::create([
            'app_id' => 1234567,
            'slug' => 'cloudfactory-demo',
            'name' => 'Cloudfactory Demo',
            'owner_login' => 'cloudfactory-demo',
            'owner_type' => 'Organization',
            'html_url' => 'https://github.com/apps/cloudfactory-demo',
            'client_id' => 'Iv23liDEMO0000000000',
            'client_secret' => 'demo-client-secret-0000000000',
            'private_key' => $pem,
            'webhook_secret' => 'demo-webhook-secret-0000000000',
            'permissions' => GitHubAppController::PERMISSIONS,
            'events' => GitHubAppController::EVENTS,
            'created_by' => $this->user('admin@example.com')->id,
        ]);
        GitHubInstallation::create([
            'github_app_id' => $app->id,
            'customer_id' => $this->customer('it@acme.example.com')->id,
            'installation_id' => 55500001,
            'account_id' => 7300001,
            'account_login' => 'acme-example',
            'account_type' => 'Organization',
            'repository_selection' => 'selected',
            'state' => GitHubInstallation::ACTIVE,
            'connected_by' => $this->user('owner@example.com')->id,
        ]);
    }
}
