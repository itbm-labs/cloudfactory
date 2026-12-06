<?php

namespace App\Services\Storage;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * AWS Signature Version 4 for the S3 API of the storage instances, with no package. The panel
 * signs the links of the bucket browser (presign) and its own requests to SeaweedFS (sign).
 *
 * The requests use path-style addresses: "/<bucket>/<key>". The signature includes the host
 * name of the S3 endpoint with no port, because the edge proxy gives SeaweedFS the original
 * Host header. Each path segment and each query value is encoded one time with RFC 3986
 * (rawurlencode): a space is "%20", never "+".
 */
class SigV4
{
    public const ALGORITHM = 'AWS4-HMAC-SHA256';

    /** The payload hash of a presigned link: the body is not signed. */
    public const UNSIGNED_PAYLOAD = 'UNSIGNED-PAYLOAD';

    /** The SHA-256 hash of an empty body. */
    public const EMPTY_PAYLOAD = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    /** The longest time that a presigned link is valid: 7 days. */
    public const MAX_EXPIRES = 604800;

    public function __construct(
        private string $accessKey,
        private string $secretKey,
        private string $region = StorageInstances::REGION,
        private string $service = 's3',
    ) {}

    /**
     * A presigned URL: a link that does the request with no other credentials until it expires.
     * The link signs only the host header, and not the body.
     *
     * @param  string  $path  The path, not encoded, for example "/acme-photos/2026/a b.jpg".
     * @param  array<string, string>  $query  More query parameters to sign, not encoded.
     */
    public function presign(string $method, string $host, string $path, int $expires, DateTimeInterface $at, array $query = []): string
    {
        $time = self::utc($at);
        $query += [
            'X-Amz-Algorithm' => self::ALGORITHM,
            'X-Amz-Credential' => $this->accessKey.'/'.$this->scope($time),
            'X-Amz-Date' => $time->format('Ymd\THis\Z'),
            'X-Amz-Expires' => (string) $expires,
            'X-Amz-SignedHeaders' => 'host',
        ];
        $canonicalQuery = self::canonicalQuery($query);
        $request = implode("\n", [strtoupper($method), self::encodePath($path), $canonicalQuery, "host:{$host}\n", 'host', self::UNSIGNED_PAYLOAD]);

        return "https://{$host}".self::encodePath($path).'?'.$canonicalQuery.'&X-Amz-Signature='.$this->signature($request, $time);
    }

    /**
     * The headers of a signed request: Host, X-Amz-Date, X-Amz-Content-Sha256 and
     * Authorization. The caller sends these headers, and the path and the query of the
     * signature, encoded with encodePath and canonicalQuery.
     *
     * @param  array<string, string>  $query  The query parameters, not encoded.
     * @return array<string, string>
     */
    public function headers(string $method, string $host, string $path, array $query, DateTimeInterface $at, string $payloadHash = self::EMPTY_PAYLOAD): array
    {
        $headers = ['Host' => $host, 'X-Amz-Content-Sha256' => $payloadHash, 'X-Amz-Date' => self::utc($at)->format('Ymd\THis\Z')];

        return $headers + ['Authorization' => $this->authorization($method, $path, $query, $headers, $payloadHash, $at)];
    }

    /**
     * The value of the Authorization header of a request. $headers are the headers to sign,
     * with Host and X-Amz-Date.
     *
     * @param  array<string, string>  $query  The query parameters, not encoded.
     * @param  array<string, string>  $headers
     */
    public function authorization(string $method, string $path, array $query, array $headers, string $payloadHash, DateTimeInterface $at): string
    {
        $time = self::utc($at);
        $canonical = [];
        foreach ($headers as $name => $value) {
            $canonical[strtolower($name)] = (string) preg_replace('/\s+/', ' ', trim($value));
        }
        ksort($canonical, SORT_STRING);
        $signed = implode(';', array_keys($canonical));
        $lines = '';
        foreach ($canonical as $name => $value) {
            $lines .= "{$name}:{$value}\n";
        }
        $request = implode("\n", [strtoupper($method), self::encodePath($path), self::canonicalQuery($query), $lines, $signed, $payloadHash]);

        return self::ALGORITHM." Credential={$this->accessKey}/{$this->scope($time)}, SignedHeaders={$signed}, Signature={$this->signature($request, $time)}";
    }

    /** A path with each segment encoded one time. The slashes stay. */
    public static function encodePath(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    /**
     * The query string of a signature: the names and the values encoded, in the order of the
     * encoded names. A parameter with no value has "=" and an empty value.
     *
     * @param  array<string, string>  $query
     */
    public static function canonicalQuery(array $query): string
    {
        $pairs = [];
        foreach ($query as $name => $value) {
            $pairs[rawurlencode((string) $name)] = rawurlencode((string) $value);
        }
        ksort($pairs, SORT_STRING);

        return implode('&', array_map(fn (string $name, string $value) => "{$name}={$value}", array_keys($pairs), $pairs));
    }

    private function scope(DateTimeImmutable $time): string
    {
        return $time->format('Ymd')."/{$this->region}/{$this->service}/aws4_request";
    }

    private function signature(string $canonicalRequest, DateTimeImmutable $time): string
    {
        $toSign = implode("\n", [self::ALGORITHM, $time->format('Ymd\THis\Z'), $this->scope($time), hash('sha256', $canonicalRequest)]);
        $key = 'AWS4'.$this->secretKey;
        foreach ([$time->format('Ymd'), $this->region, $this->service, 'aws4_request'] as $part) {
            $key = hash_hmac('sha256', $part, $key, true);
        }

        return hash_hmac('sha256', $toSign, $key);
    }

    private static function utc(DateTimeInterface $at): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($at)->setTimezone(new DateTimeZone('UTC'));
    }
}
