<?php

namespace App\Console\Commands;

use App\Models\ProviderServer;
use App\Services\ServerProviders\ProviderServers;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * The new servers at cloud providers that did not join yet (docs/plugins.md#server-providers).
 * The command asks the provider for the state of each server, and fails a server that does not
 * join in time. It takes the servers that waited longest for a check first.
 */
#[Signature('cloudfactory:check-provider-servers')]
#[Description('Ask the providers for the new servers that did not join, and fail a server that did not join in time')]
class CheckProviderServers extends Command
{
    /** The most servers in one run. */
    public const LIMIT = 100;

    public function handle(ProviderServers $servers): int
    {
        $rows = ProviderServer::with('account.plugin')->whereIn('state', ProviderServer::WAITING)
            ->orderByRaw('checked_at is not null')->orderBy('checked_at')->orderBy('id')->limit(self::LIMIT)->get();
        foreach ($rows as $row) {
            $servers->check($row);
            $state = ProviderServer::whereKey($row->id)->value('state');
            if ($state !== null && $state !== $row->state) {
                $this->line("{$row->name}: {$row->state} to {$state}");
            }
        }

        return self::SUCCESS;
    }
}
