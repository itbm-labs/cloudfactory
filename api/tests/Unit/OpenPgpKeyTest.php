<?php

namespace Tests\Unit;

use App\Services\OpenPgpKey;
use Closure;
use PHPUnit\Framework\TestCase;

class OpenPgpKeyTest extends TestCase
{
    private const PASSWORD = 'First-password-123';

    /** @return array{string, string} the private numbers of the signing key and of the encryption key */
    private function secrets(string $privateKey): array
    {
        $read = Closure::bind(fn (string $armored) => array_map(
            fn (array $packet) => self::open($packet[1], OpenPgpKeyTest::PASSWORD)[1],
            array_values(array_filter(self::packets(self::dearmor($armored)), fn (array $packet) => in_array($packet[0], [5, 7], true))),
        ), null, OpenPgpKey::class);
        // A number has two octets with its length, and no zero octets at the start.
        [$sign, $encrypt] = array_map(fn (string $mpi) => str_pad(substr($mpi, 2), 32, "\0", STR_PAD_LEFT), $read($privateKey));

        return [$sign, strrev($encrypt)];
    }

    /** The encryption key that comes from a seed, in the form of a Curve25519 private key. */
    private function derived(string $seed): string
    {
        $scalar = hash('sha256', "encryption {$seed}", true);
        $scalar[0] = chr(ord($scalar[0]) & 248);
        $scalar[31] = chr((ord($scalar[31]) & 127) | 64);

        return $scalar;
    }

    public function test_the_encryption_key_does_not_come_from_the_signing_key(): void
    {
        [$sign, $encrypt] = $this->secrets(OpenPgpKey::generate('olu@acme.example', self::PASSWORD)['privateKey']);

        $this->assertNotSame($this->derived($sign), $encrypt);
    }

    public function test_a_seed_gives_the_same_keys_each_time(): void
    {
        $seed = str_repeat('s', 32);
        $first = OpenPgpKey::generate('olu@acme.example', self::PASSWORD, 1_790_000_000, $seed);
        $second = OpenPgpKey::generate('olu@acme.example', self::PASSWORD, 1_790_000_000, $seed);

        $this->assertSame($first['publicKey'], $second['publicKey']);
        $this->assertSame([$seed, $this->derived($seed)], $this->secrets($first['privateKey']));
    }
}
