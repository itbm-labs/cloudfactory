<?php

namespace App\Services\Storage;

use App\Models\StorageBucket;
use App\Models\StorageInstance;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use SimpleXMLElement;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The objects of a bucket for the bucket browser of the panel (docs/storage.md#the-bucket-browser):
 * the list, the removal and the links. The panel sends the requests to the S3 endpoint of the
 * storage server (https://<host name>/<bucket>), with the panel key of the storage instance.
 * The links are presigned URLs: the browser uses them with no other credentials.
 *
 * The tests and the demonstration mode replace this class (DemoServiceProvider).
 */
class StorageObjects
{
    /** The largest number of objects in one page of the list. */
    public const MAX_KEYS = 1000;

    /** The time limits of a link, in seconds: 1 minute to 7 days, 15 minutes by default. */
    public const MIN_EXPIRES = 60;

    public const MAX_EXPIRES = SigV4::MAX_EXPIRES;

    public const DEFAULT_EXPIRES = 900;

    /**
     * One page of the objects and the folders of a bucket that start with $prefix. A folder is a
     * prefix that ends with "/". $token is the nextToken of the previous page.
     *
     * @return array{data: list<array{key: string, size: int, lastModified: string|null, etag: string|null}>, prefixes: list<string>, nextToken: string|null}
     */
    public function list(StorageBucket $bucket, string $prefix = '', ?string $token = null): array
    {
        $query = ['delimiter' => '/', 'list-type' => '2', 'max-keys' => (string) self::MAX_KEYS, 'prefix' => $prefix];
        if ($token !== null && $token !== '') {
            $query['continuation-token'] = $token;
        }
        $xml = self::xml($this->request($bucket, 'GET', "/{$bucket->name}", $query));
        $data = [];
        foreach ($xml->Contents as $item) {
            $key = (string) $item->Key;
            // The empty object that marks a folder is not an item of the folder.
            if ($key === $prefix && str_ends_with($prefix, '/')) {
                continue;
            }
            $data[] = [
                'key' => $key,
                'size' => (int) $item->Size,
                'lastModified' => isset($item->LastModified) ? (string) $item->LastModified : null,
                'etag' => isset($item->ETag) ? trim((string) $item->ETag, '"') : null,
            ];
        }
        $prefixes = [];
        foreach ($xml->CommonPrefixes as $item) {
            $prefixes[] = (string) $item->Prefix;
        }
        $truncated = strtolower((string) $xml->IsTruncated) === 'true';
        $next = (string) $xml->NextContinuationToken;

        return ['data' => $data, 'prefixes' => $prefixes, 'nextToken' => $truncated && $next !== '' ? $next : null];
    }

    /** Removes an object. S3 also answers 204 for an object that does not exist. */
    public function delete(StorageBucket $bucket, string $key): void
    {
        $this->request($bucket, 'DELETE', "/{$bucket->name}/{$key}", []);
    }

    /**
     * A presigned link that downloads ("get") or uploads ("put") an object until it expires. The
     * upload sends the file as the body of a PUT request, with no other headers.
     *
     * @return array{url: string, method: string, expiresAt: string}
     */
    public function presign(StorageBucket $bucket, string $key, string $method, int $expiresIn): array
    {
        $instance = $bucket->storageInstance;
        $at = now();
        $url = self::signer($instance)->presign(strtoupper($method), self::host($bucket), "/{$bucket->name}/{$key}", $expiresIn, $at);

        return ['url' => $url, 'method' => $method, 'expiresAt' => $at->copy()->addSeconds($expiresIn)->toIso8601String()];
    }

    /**
     * Refuses a request for the objects of a bucket that is not ready, of a storage instance
     * that does not operate, or of a storage server with no host name.
     *
     * @throws ValidationException
     */
    public static function checkReady(StorageBucket $bucket): void
    {
        $message = match ($bucket->status) {
            StorageBucket::READY => null,
            StorageBucket::CREATING => 'The panel makes this bucket. Wait until it is ready.',
            StorageBucket::REMOVING => 'The panel removes this bucket.',
            default => 'The panel could not make this bucket. Make it again first.',
        };
        if ($message !== null) {
            throw ValidationException::withMessages(['storageBucket' => $message]);
        }
        StorageBuckets::checkUsable($bucket->storageInstance, 'storageBucket');
        if (($bucket->storageInstance->server?->storage_hostname ?? null) === null) {
            throw ValidationException::withMessages(['storageBucket' => 'Storage on the server of this bucket has no host name. Ask your provider to set up storage on the server.']);
        }
    }

    /**
     * True for an object key: 1 to 1024 bytes of UTF-8, with no control characters, no "/" at
     * the start, no "//", and no path segment "." or "..". The edge proxy cleans paths with
     * these parts, and could send the request to a different bucket. A prefix can also be
     * empty.
     */
    public static function validKey(string $key, bool $prefix = false): bool
    {
        if ($key === '') {
            return $prefix;
        }
        if (strlen($key) > 1024 || ! mb_check_encoding($key, 'UTF-8') || preg_match('/\p{Cc}/u', $key) === 1) {
            return false;
        }
        if (str_starts_with($key, '/') || str_contains($key, '//')) {
            return false;
        }

        return array_intersect(['.', '..'], explode('/', $key)) === [];
    }

    /**
     * A signed request to the S3 endpoint of the storage server of the bucket. The path is not
     * encoded. An error of SeaweedFS gives the status 502, with the S3 error code.
     *
     * @param  array<string, string>  $query
     */
    protected function request(StorageBucket $bucket, string $method, string $path, array $query): Response
    {
        $host = self::host($bucket);
        $headers = self::signer($bucket->storageInstance)->headers($method, $host, $path, $query, now());
        $url = "https://{$host}".SigV4::encodePath($path).($query === [] ? '' : '?'.SigV4::canonicalQuery($query));
        try {
            $response = Http::timeout(15)->connectTimeout(5)->withOptions(['allow_redirects' => false])
                ->withHeaders($headers)->send($method, $url);
        } catch (ConnectionException $e) {
            throw new HttpException(502, "The panel could not connect to the S3 endpoint {$host}: {$e->getMessage()}");
        }
        if (! $response->successful()) {
            $error = self::xml($response, false);
            $code = trim((string) ($error?->Code ?? '')) ?: "HTTP {$response->status()}";
            $detail = trim((string) ($error?->Message ?? ''));
            throw new HttpException(502, "SeaweedFS refused the request: {$code}".($detail === '' ? '.' : ". {$detail}"));
        }

        return $response;
    }

    private static function host(StorageBucket $bucket): string
    {
        return (string) $bucket->storageInstance->server->storage_hostname;
    }

    private static function signer(StorageInstance $instance): SigV4
    {
        return new SigV4((string) $instance->panel_access_key, (string) $instance->panel_secret_key, StorageInstances::REGION);
    }

    /** The XML body of an answer. With $required, a body that is not XML gives the status 502. */
    private static function xml(Response $response, bool $required = true): ?SimpleXMLElement
    {
        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($response->body(), SimpleXMLElement::class, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if ($xml === false) {
            if ($required) {
                throw new HttpException(502, 'The S3 endpoint did not answer with XML.');
            }

            return null;
        }

        return $xml;
    }
}
