<?php

namespace Database\Seeders\Demo;

/**
 * The extensions of the PostgreSQL databases (docs/databases.md). The database of the API of
 * Acme Ltd has pgvector and pg_trgm.
 */
class DatabaseExtensionsSeeder extends AreaSeeder
{
    public function run(): void
    {
        $this->website('api.acme.example.com')->databases()->where('engine', 'postgresql')->firstOrFail()->update(['extensions' => ['pg_trgm', 'vector']]);
    }
}
