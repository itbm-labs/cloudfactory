<?php

namespace Database\Seeders\Demo;

use App\Enums\ServerRole;
use App\Models\StorageInstance;
use App\Services\Storage\StorageServers;

/**
 * Storage (docs/storage.md). web-2 also has the storage role, with an S3 endpoint. Acme Ltd and
 * Harbour Books have a storage instance on it.
 */
class StorageSeeder extends AreaSeeder
{
    private const MB = 1024 ** 2;

    private const GB = 1024 ** 3;

    public function run(): void
    {
        $server = $this->server('web-2');
        $server->update([
            'roles' => [...$server->roles, ServerRole::Storage->value],
            'agent_features' => [...($server->agent_features ?? []), StorageServers::FEATURE],
            'storage_hostname' => 's3.panel.example',
            'storage_status' => 'running',
        ]);
        StorageInstance::create([
            'customer_id' => $this->customer('it@acme.example.com')->id, 'server_id' => $server->id, 'port' => StorageInstance::FIRST_PORT,
            'limits' => ['vcpus' => 1.0, 'memoryBytes' => 512 * self::MB, 'diskBytes' => 20 * self::GB], 'status' => StorageInstance::RUNNING,
        ]);
        StorageInstance::create([
            'customer_id' => $this->customer('it@harbourbooks.example.net')->id, 'server_id' => $server->id, 'port' => StorageInstance::FIRST_PORT + 1,
            'limits' => ['vcpus' => 0.5, 'memoryBytes' => 256 * self::MB, 'diskBytes' => 5 * self::GB], 'status' => StorageInstance::RUNNING,
        ]);
    }
}
