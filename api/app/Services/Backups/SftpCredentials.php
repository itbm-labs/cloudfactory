<?php

namespace App\Services\Backups;

use App\Validation\Input;
use App\Validation\InputRules;
use Illuminate\Validation\ValidationException;

/**
 * G18: the credentials of an SFTP backup target. restic opens the SFTP server with ssh, with a
 * private key that has no passphrase and the public host keys of the server. The agent writes
 * them to files for each restic command (agent/internal/actions/backup_targets.go).
 *
 * A pasted key or a pasted output of ssh-keyscan can have Windows line ends, empty lines and
 * comments. The panel removes them, and then checks the values with the input rules that the
 * agent also uses.
 */
final class SftpCredentials
{
    public const NAMES = ['SFTP_PRIVATE_KEY', 'SFTP_KNOWN_HOSTS'];

    /** @throws ValidationException */
    public static function privateKey(string $value): string
    {
        $key = trim(str_replace("\r\n", "\n", $value))."\n";
        if (! Input::valid('sshPrivateKey', $key)) {
            throw ValidationException::withMessages(['credentials.SFTP_PRIVATE_KEY' => InputRules::MESSAGES['sshPrivateKey']]);
        }
        if (self::hasPassphrase($key)) {
            throw ValidationException::withMessages(['credentials.SFTP_PRIVATE_KEY' => 'This key has a passphrase. The server cannot type it. Make a key with no passphrase for the backups, for example with ssh-keygen -t ed25519 -N "".']);
        }

        return $key;
    }

    /** @throws ValidationException */
    public static function knownHosts(string $value): string
    {
        $lines = array_filter(
            array_map('trim', explode("\n", str_replace("\r\n", "\n", $value))),
            fn (string $line) => $line !== '' && ! str_starts_with($line, '#'),
        );
        $hosts = implode("\n", $lines)."\n";
        if ($lines === [] || ! Input::valid('sshKnownHosts', $hosts)) {
            throw ValidationException::withMessages(['credentials.SFTP_KNOWN_HOSTS' => InputRules::MESSAGES['sshKnownHosts']]);
        }

        return $hosts;
    }

    /**
     * An SFTP target needs the two values.
     *
     * @param  array<string, string>  $credentials
     *
     * @throws ValidationException
     */
    public static function requireBoth(array $credentials): void
    {
        $missing = array_diff(self::NAMES, array_keys($credentials));
        if ($missing !== []) {
            throw ValidationException::withMessages(array_combine(
                array_map(fn ($name) => "credentials.{$name}", $missing),
                array_map(fn ($name) => $name === 'SFTP_PRIVATE_KEY' ? 'Paste the private SSH key for the SFTP server.' : 'Paste the public host keys of the SFTP server, for example the output of ssh-keyscan.', $missing),
            ));
        }
    }

    /**
     * True when an OpenSSH key is encrypted. The key starts with "openssh-key-v1", a zero
     * byte and the name of its cipher, which is "none" for a key with no passphrase. A PEM key
     * with a passphrase has headers, which the input rule refuses.
     */
    private static function hasPassphrase(string $key): bool
    {
        if (! str_starts_with($key, '-----BEGIN OPENSSH PRIVATE KEY-----')) {
            return false;
        }
        $lines = explode("\n", trim($key));
        $body = base64_decode(implode('', array_slice($lines, 1, -1)), true);
        $magic = "openssh-key-v1\0";
        if ($body === false || ! str_starts_with($body, $magic) || strlen($body) < strlen($magic) + 4) {
            return false;
        }
        $length = unpack('N', substr($body, strlen($magic), 4))[1];

        return substr($body, strlen($magic) + 4, $length) !== 'none';
    }
}
