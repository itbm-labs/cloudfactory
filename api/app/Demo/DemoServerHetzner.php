<?php

namespace App\Demo;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The Hetzner Cloud servers plugin (plugins/server-hetzner) of the demonstration mode, with no
 * Hetzner: it answers the contract cf-server-provider/1 from fixed data. It accepts each token,
 * "makes" each server, and deletes nothing. A new server never joins, because no machine exists.
 */
class DemoServerHetzner
{
    private const GB = 1024 ** 3;

    public function __invoke(Request $request): JsonResponse
    {
        $server = (array) $request->input('server', []);

        return match ($request->input('operation')) {
            'verify' => response()->json(['account' => null]),
            'catalogue' => response()->json(self::catalogue()),
            'create' => response()->json(['server' => self::server((string) ($server['reference'] ?? ''), null, 'starting', $request)], 201),
            'status' => response()->json(['server' => self::server((string) ($server['reference'] ?? ''), $server['id'] ?? null, 'running', $request)]),
            'remove' => response()->json((object) []),
            default => response()->json(['error' => 'The operation is not known.'], 400),
        };
    }

    /**
     * The catalogue of the demonstration mode. It also has Debian 12 and Ubuntu 24.04, which the
     * panel drops, because install.sh does not support them.
     *
     * @return array<string, mixed>
     */
    public static function catalogue(): array
    {
        $gb = self::GB;
        $type = fn (string $id, int $cpus, int $memory, int $disk, string $architecture, array $locations, float $monthly, float $hourly) => [
            'id' => $id, 'name' => strtoupper($id), 'cpus' => $cpus, 'memoryBytes' => $memory * $gb, 'diskBytes' => $disk * $gb,
            'architecture' => $architecture, 'locations' => $locations,
            'prices' => array_map(fn (string $l) => ['location' => $l, 'monthly' => $monthly, 'hourly' => $hourly], $locations),
        ];

        return [
            'currency' => 'EUR',
            'locations' => [
                ['id' => 'fsn1', 'name' => 'Falkenstein', 'country' => 'DE'],
                ['id' => 'nbg1', 'name' => 'Nuremberg', 'country' => 'DE'],
                ['id' => 'hel1', 'name' => 'Helsinki', 'country' => 'FI'],
            ],
            'serverTypes' => [
                $type('cx22', 2, 4, 40, 'x86-64', ['fsn1', 'nbg1', 'hel1'], 3.79, 0.006),
                $type('cx32', 4, 8, 80, 'x86-64', ['fsn1', 'nbg1', 'hel1'], 6.8, 0.0109),
                $type('cx42', 8, 16, 160, 'x86-64', ['fsn1', 'nbg1', 'hel1'], 16.4, 0.0263),
                $type('cax11', 2, 4, 40, 'arm64', ['fsn1', 'hel1'], 3.79, 0.006),
                $type('cax21', 4, 8, 80, 'arm64', ['fsn1', 'hel1'], 6.49, 0.0104),
            ],
            'images' => [
                ['id' => 'debian-13', 'name' => 'Debian 13', 'os' => 'debian', 'version' => '13', 'architectures' => ['x86-64', 'arm64']],
                ['id' => 'ubuntu-26.04', 'name' => 'Ubuntu 26.04 LTS', 'os' => 'ubuntu', 'version' => '26.04', 'architectures' => ['x86-64', 'arm64']],
                ['id' => 'debian-12', 'name' => 'Debian 12', 'os' => 'debian', 'version' => '12', 'architectures' => ['x86-64', 'arm64']],
                ['id' => 'ubuntu-24.04', 'name' => 'Ubuntu 24.04 LTS', 'os' => 'ubuntu', 'version' => '24.04', 'architectures' => ['x86-64', 'arm64']],
            ],
            'sshKeys' => [
                ['id' => '4711001', 'name' => 'Admin laptop', 'fingerprint' => 'b7:2f:4e:91:0c:5a:66:d3:18:a2:7b:e0:39:c4:f1:85'],
                ['id' => '4711002', 'name' => 'Operations', 'fingerprint' => '3c:a8:17:5d:e2:90:4b:6f:c1:08:d7:52:9e:af:21:74'],
            ],
        ];
    }

    /** @return array<string, mixed> A server with an ID and addresses from the reference of the panel. */
    private static function server(string $reference, mixed $id, string $state, Request $request): array
    {
        $n = crc32($reference);
        $id = is_scalar($id) && (string) $id !== '' ? (string) $id : (string) (60000000 + $n % 10000000);
        $project = (string) $request->input('credentials.projectId', '');

        return [
            'id' => $id,
            'state' => $state,
            'addresses' => ['203.0.113.'.(100 + $n % 100), '2001:db8:'.dechex($n % 65536).'::1'],
            'consoleUrl' => preg_match('/^\d{1,12}$/D', $project) ? "https://console.hetzner.com/projects/{$project}/servers/{$id}/overview" : 'https://console.hetzner.com/projects',
        ];
    }
}
