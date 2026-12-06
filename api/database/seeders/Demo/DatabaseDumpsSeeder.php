<?php

namespace Database\Seeders\Demo;

use App\Demo\DemoDatabaseDump;

/**
 * The dumps of the databases (docs/databases.md). The shop database of Acme Ltd has an export
 * from yesterday that the users can download until it expires.
 */
class DatabaseDumpsSeeder extends AreaSeeder
{
    public function run(): void
    {
        $database = $this->website('shop.acme.example.com')->databases()->where('engine', 'mariadb')->firstOrFail();
        DemoDatabaseDump::seed($database, $this->user('owner@example.com'), now()->subDay()->setTime(14, 20));
    }
}
