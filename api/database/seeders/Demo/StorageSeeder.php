<?php

namespace Database\Seeders\Demo;

use App\Enums\ServerRole;
use App\Models\StorageBucket;
use App\Models\StorageInstance;
use App\Models\StorageKey;
use App\Plans\PlanFeatures;
use App\Services\Storage\StorageKeys;
use App\Services\Storage\StorageServers;

/**
 * Storage (docs/storage.md). web-2 also has the storage role, with an S3 endpoint. Acme Ltd and
 * Harbour Books have a storage instance on it, with buckets and keys. The Business plan and the
 * Agency plan permit S3 storage. The bucket acme-media has CORS origins. The Laravel website
 * api.acme.example.com has storage: a bucket and an active key in its environment variables.
 */
class StorageSeeder extends AreaSeeder
{
    private const MB = 1024 ** 2;

    private const GB = 1024 ** 3;

    public function run(): void
    {
        foreach (['Business' => [5, 25], 'Agency' => [20, 100]] as $name => [$buckets, $gb]) {
            $plan = $this->plan($name);
            $plan->update(['features' => PlanFeatures::merge(['storage_buckets' => $buckets, 'storage_bytes' => $gb * self::GB], $plan->features ?? [])]);
        }
        $server = $this->server('web-2');
        $server->update([
            'roles' => [...$server->roles, ServerRole::Storage->value],
            'agent_features' => [...($server->agent_features ?? []), StorageServers::FEATURE],
            'storage_hostname' => 's3.panel.example',
            'storage_status' => 'running',
        ]);
        $acme = StorageInstance::create([
            'customer_id' => $this->customer('it@acme.example.com')->id, 'server_id' => $server->id, 'port' => StorageInstance::FIRST_PORT,
            'limits' => ['vcpus' => 1.0, 'memoryBytes' => 512 * self::MB, 'diskBytes' => 20 * self::GB], 'status' => StorageInstance::RUNNING,
        ]);
        $books = StorageInstance::create([
            'customer_id' => $this->customer('it@harbourbooks.example.net')->id, 'server_id' => $server->id, 'port' => StorageInstance::FIRST_PORT + 1,
            'limits' => ['vcpus' => 0.5, 'memoryBytes' => 256 * self::MB, 'diskBytes' => 5 * self::GB], 'status' => StorageInstance::RUNNING,
        ]);

        $media = $this->bucket($acme, 'acme-media', ['cors_origins' => ['https://shop.acme.example.com', 'https://*.acme.example.com']]);
        $backups = $this->bucket($acme, 'acme-backups');
        $covers = $this->bucket($books, 'harbour-books-covers');
        $this->key($acme, 'Shop uploads', [$media->id => 'write']);
        $this->key($acme, 'Nightly backups', [$backups->id => 'write', $media->id => 'read']);
        $this->key($books, 'Cover images', [$covers->id => 'write']);

        $api = $this->website('api.acme.example.com');
        $files = $this->bucket($acme, 'api-acme-example-com-k7q2', ['website_id' => $api->id]);
        $this->key($acme, 'Website api.acme.example.com', [$files->id => 'write'], ['website_id' => $api->id]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function bucket(StorageInstance $instance, string $name, array $attributes = []): StorageBucket
    {
        return StorageBucket::create($attributes + [
            'customer_id' => $instance->customer_id, 'storage_instance_id' => $instance->id, 'name' => $name, 'status' => StorageBucket::READY, 'cors_origins' => [],
        ]);
    }

    /**
     * @param  array<string, string>  $grants  The access level for each bucket ID.
     * @param  array<string, mixed>  $attributes
     */
    private function key(StorageInstance $instance, string $name, array $grants, array $attributes = []): void
    {
        [$key] = StorageKeys::make($instance, $name, $grants);
        $key->update(['status' => StorageKey::ACTIVE, ...$attributes]);
    }
}
