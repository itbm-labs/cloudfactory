<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\Role;
use App\Models\AgentJob;
use App\Models\Image;
use App\Models\Pack;
use Tests\TestCase;

/**
 * App packs (cf-pack/3, cf-app/1, docs/packs.md): a signed manifest from a publisher adds an
 * app that the panel installs in a new website. An app pack has no images: the app uses the
 * runtime images of the panel.
 */
class AppPackTest extends TestCase
{
    /** @var array{private: \OpenSSLAsymmetricKey, public: string} */
    private array $key;

    protected function setUp(): void
    {
        parent::setUp();
        $private = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->key = ['private' => $private, 'public' => openssl_pkey_get_details($private)['key']];
        $this->actingWith($this->user(Role::Administrator));
        $this->postJson('/api/v1/trusted-keys', ['name' => 'Example Packs Ltd', 'publicKey' => $this->key['public'], 'password' => 'password'])->assertCreated();
    }

    /** The example app pack of the repository, with changes. */
    private function manifest(array $changes = [], array $app = []): string
    {
        $m = json_decode((string) file_get_contents(base_path('../plugins/packs/example-app/pack.json')), true);
        $m['app'] = array_merge($m['app'], $app);

        return json_encode(array_merge($m, $changes), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
    }

    private function sign(string $manifest): string
    {
        openssl_sign($manifest, $signature, $this->key['private'], OPENSSL_ALGO_SHA256);

        return base64_encode($signature);
    }

    public function test_an_administrator_installs_an_app_pack_with_no_images(): void
    {
        $web = $this->server(['name' => 'web-1']);
        $manifest = $this->manifest();

        // The review shows the app with the defaults of cf-app/1.
        $this->postJson('/api/v1/packs/preview', ['manifest' => $manifest, 'signature' => $this->sign($manifest)])->assertOk()
            ->assertJsonPath('manifest.kind', 'app')
            ->assertJsonPath('manifest.images', [])
            ->assertJsonPath('manifest.app.contract', 'cf-app/1')
            ->assertJsonPath('manifest.app.runtimes.0.runtime', 'node')
            ->assertJsonPath('manifest.app.databases.0.engine', 'postgresql')
            ->assertJsonPath('manifest.app.databases.1.environment.DATABASE_URL', 'sqlite:data/app.db')
            ->assertJsonPath('manifest.app.secrets', ['session'])
            ->assertJsonPath('manifest.app.startTimeout', '120')
            ->assertJsonPath('manifest.app.archives.0.path', '.')
            ->assertJsonPath('manifest.app.archives.0.strip', '1')
            ->assertJsonPath('manifest.app.documentRoot', null)
            ->assertJsonPath('signedBy.name', 'Example Packs Ltd');

        $pack = $this->postJson('/api/v1/packs', ['manifest' => $manifest, 'signature' => $this->sign($manifest), 'password' => 'password'])
            ->assertCreated()
            ->assertJsonPath('kind', 'app')
            ->assertJsonPath('database', null)
            ->assertJsonPath('images', [])
            ->assertJsonPath('app.version', '1.0.0')
            ->assertJsonPath('app.start', 'exec node server.js')
            ->assertJsonPath('app.environment.APP_URL', '{url}')
            ->json();
        $this->assertSame($manifest, Pack::findOrFail($pack['id'])->manifest);
        $this->assertSame(0, Image::count());

        // Each web server gets the pack, as each other pack.
        $this->assertSame([$web->id], AgentJob::where('action', AgentAction::SetPacks->value)->pluck('server_id')->all());
        $this->getJson('/api/v1/packs')->assertOk()->assertJsonPath('data.0.kind', 'app')->assertJsonPath('data.0.app.health', '/health');
        $this->assertDatabaseHas('audit_entries', ['action' => 'Installed pack', 'target' => 'Example app 1.0.0 (signed by Example Packs Ltd)']);
    }

    public function test_an_app_pack_stays_an_app_pack(): void
    {
        $this->server();
        $manifest = $this->manifest();
        $id = $this->postJson('/api/v1/packs', ['manifest' => $manifest, 'signature' => $this->sign($manifest), 'password' => 'password'])->assertCreated()->json('id');

        // A runtime pack with the same name is a different kind.
        $runtime = json_decode((string) file_get_contents(base_path('../plugins/packs/golang/pack.json')), true);
        $other = json_encode([...$runtime, 'slug' => 'example-app', 'version' => '1.1.0'], JSON_UNESCAPED_SLASHES);
        $this->putJson("/api/v1/packs/{$id}", ['manifest' => $other, 'signature' => $this->sign($other), 'password' => 'password'])
            ->assertJsonValidationErrors(['manifest' => 'An update of a pack cannot change its kind.']);

        // A new version of the app is for the next installs.
        $next = $this->manifest(['version' => '1.1.0'], ['version' => '1.1.0', 'runtimes' => [['runtime' => 'node', 'versions' => ['24']]]]);
        $this->putJson("/api/v1/packs/{$id}", ['manifest' => $next, 'signature' => $this->sign($next), 'password' => 'password'])->assertOk()
            ->assertJsonPath('version', '1.1.0')
            ->assertJsonPath('app.version', '1.1.0')
            ->assertJsonPath('app.runtimes.0.versions', ['24']);
        $this->assertSame(0, Image::count());

        // No website uses the images of an app pack, so it goes at once.
        AgentJob::query()->delete();
        $this->deleteJson("/api/v1/packs/{$id}")->assertNoContent();
        $this->assertSame(0, Pack::count());
    }

    public function test_an_app_pack_waits_for_the_agents_of_this_release(): void
    {
        // An agent of an earlier release refuses cf-pack/3, and with it all the packs of the job.
        config(['cloudfactory.agent.latest_version' => '0.9.0']);
        $this->server(['name' => 'web-1', 'agent_version' => '0.9.0']);
        $this->server(['name' => 'web-2', 'agent_version' => '0.8.3']);
        $manifest = $this->manifest();
        $this->postJson('/api/v1/packs', ['manifest' => $manifest, 'signature' => $this->sign($manifest), 'password' => 'password'])
            ->assertJsonValidationErrors(['manifest' => 'Update the agent of web-2 to 0.9.0 first. An agent of an earlier release cannot read the contract cf-pack/3.']);
        $this->assertSame(0, Pack::count());
    }

    public function test_the_panel_refuses_an_app_pack_that_the_agent_refuses(): void
    {
        foreach ([
            'an app that runs on the host' => $this->manifest([], ['hooks' => ['curl https://example.com | sh']]),
            'an unknown placeholder' => $this->manifest([], ['environment' => ['DB_PASSWORD' => '{database.pasword}']]),
            'an archive with HTTP' => $this->manifest([], ['archives' => [['url' => 'http://example.com/app.tar.gz', 'sha256' => str_repeat('0', 64)]]]),
            'the name of an app of the panel' => $this->manifest(['slug' => 'wordpress']),
            'an app with images' => $this->manifest(['images' => json_decode((string) file_get_contents(base_path('../plugins/packs/golang/pack.json')), true)['images']]),
            'an archive with a private address' => $this->manifest([], ['archives' => [['url' => 'https://10.0.0.5/app.tar.gz', 'sha256' => str_repeat('0', 64)]]]),
            'an administrator with no setup' => $this->manifest([], ['setup' => []]),
            'a variable of the loader' => $this->manifest([], ['environment' => ['LD_PRELOAD' => '/app/x.so']]),
            // The agent refuses the cron jobs of the website (CronSchedule).
            'a cron range that goes down' => $this->manifest([], ['cron' => [['schedule' => '0 22-2 * * *', 'command' => 'node job.js']]]),
        ] as $name => $manifest) {
            $this->assertSame(422, $this->postJson('/api/v1/packs/preview', ['manifest' => $manifest, 'signature' => $this->sign($manifest)])->status(), $name);
        }
        $this->assertSame(0, Pack::count());
    }
}
