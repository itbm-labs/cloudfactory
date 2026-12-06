<?php

namespace App\Demo;

use App\Models\AgentJob;
use App\Models\Database;
use App\Models\DatabaseDump;
use App\Models\User;
use App\Services\DatabaseDumps;
use App\Services\Exports\AccountExports;
use Illuminate\Support\Carbon;

/**
 * The demo agent sends the dump of a database export to the panel, through the same
 * DatabaseDumps::receive as a real agent: a short example dump with gzip.
 */
class DemoDatabaseDump
{
    /** @return array{sizeBytes: int, sha256: string} */
    public static function send(AgentJob $job): array
    {
        $p = $job->payload;
        $content = self::dump((string) ($p['engine'] ?? ''), (string) ($p['name'] ?? ''));
        foreach (str_split($content, AccountExports::CHUNK_BYTES) ?: [''] as $i => $piece) {
            $body = fopen('php://memory', 'w+b');
            fwrite($body, $piece);
            rewind($body);
            DatabaseDumps::receive($job->server, (string) ($p['dumpId'] ?? ''), $i * AccountExports::CHUNK_BYTES, $body);
            fclose($body);
        }

        return ['sizeBytes' => strlen($content), 'sha256' => hash('sha256', $content)];
    }

    /**
     * A complete export for the sample data (DatabaseDumpsSeeder): the panel has the example
     * dump at $at, with no job.
     */
    public static function seed(Database $database, ?User $user, Carbon $at): DatabaseDump
    {
        $content = self::dump($database->engine, $database->name);
        $dump = DatabaseDump::create([
            'database_id' => $database->id,
            'direction' => DatabaseDump::EXPORT,
            'status' => DatabaseDump::READY,
            'file_name' => DatabaseDumps::downloadName($database, $at),
            'size_bytes' => strlen($content),
            'received_bytes' => strlen($content),
            'sha256' => hash('sha256', $content),
            'expires_at' => $at->copy()->addDays(DatabaseDumps::days()),
            'created_by' => $user?->id,
        ]);
        $dump->forceFill(['path' => DatabaseDumps::DIRECTORY."/{$dump->id}/dump", 'created_at' => $at, 'updated_at' => $at->copy()->addMinute()])->save();
        $file = DatabaseDumps::file($dump);
        if (! is_dir(dirname($file))) {
            mkdir(dirname($file), 0700, true);
        }
        file_put_contents($file, $content);

        return $dump;
    }

    /** A short example dump: SQL text with gzip, as a real export of MariaDB and PostgreSQL. */
    private static function dump(string $engine, string $name): string
    {
        $sql = $engine === 'postgresql'
            ? "-- PostgreSQL dump of the database {$name} (demonstration)\nCREATE TABLE public.orders (id integer NOT NULL, total numeric(10,2) NOT NULL);\nCOPY public.orders (id, total) FROM stdin;\n1\t19.99\n2\t42.00\n\\.\n"
            : "-- MariaDB dump of the database {$name} (demonstration)\nCREATE TABLE `orders` (`id` int NOT NULL, `total` decimal(10,2) NOT NULL, PRIMARY KEY (`id`));\nINSERT INTO `orders` VALUES (1,19.99),(2,42.00);\n";

        // gzip with no time and no name, so that each run gives the same bytes.
        return (string) gzencode($sql, 9);
    }
}
