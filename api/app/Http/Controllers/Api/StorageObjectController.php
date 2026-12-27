<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\StorageBucket;
use App\Services\Audit;
use App\Services\Storage\StorageObjects;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The bucket browser of the panel (docs/storage.md#the-bucket-browser): the objects of a bucket
 * and the links that download or upload an object. The panel uses the panel key of the storage
 * instance. Each user that can see the customer of the bucket lists the objects with the scope
 * storage:read. A removal and a link need storage:write.
 */
class StorageObjectController extends Controller
{
    public function __construct(private StorageObjects $objects) {}

    /** A bucket of a customer that the user can see, ready for a request to SeaweedFS. */
    private function find(Request $request, string $id): StorageBucket
    {
        $ids = $request->user()->visibleCustomerIds();
        $bucket = StorageBucket::with(['customer', 'storageInstance.server'])->when($ids !== null, fn ($q) => $q->whereIn('customer_id', $ids))->findOrFail($id);
        StorageObjects::checkReady($bucket);

        return $bucket;
    }

    /** The objects and the folders of a folder of the bucket, 1000 objects on each page. */
    public function index(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'prefix' => ['nullable', 'string', self::keyRule(true)],
            'token' => ['nullable', 'string', 'max:1024'],
        ]);
        $bucket = $this->find($request, $id);

        return response()->json($this->objects->list($bucket, $data['prefix'] ?? '', $data['token'] ?? null));
    }

    public function destroy(Request $request, string $id): Response
    {
        $data = $request->validate(['key' => ['required', 'string', self::keyRule(false)]]);
        $bucket = $this->find($request, $id);
        abort_if($bucket->customer->isSuspended(), 409, 'This customer is suspended. Lift the suspension before you remove objects.');
        $this->objects->delete($bucket, $data['key']);
        Audit::record($request, 'Removed storage object', "{$bucket->customer->name} {$bucket->name}/{$data['key']}", $bucket->customer_id);

        return response()->noContent();
    }

    /** A presigned link that downloads or uploads one object until it expires. */
    public function link(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'key' => ['required', 'string', self::keyRule(false)],
            'method' => ['required', 'string', 'in:get,put'],
            'expiresIn' => ['sometimes', 'integer', 'min:'.StorageObjects::MIN_EXPIRES, 'max:'.StorageObjects::MAX_EXPIRES],
        ]);
        $bucket = $this->find($request, $id);
        abort_if($bucket->customer->isSuspended(), 409, 'This customer is suspended. Lift the suspension before you make a link.');
        $expiresIn = (int) ($data['expiresIn'] ?? StorageObjects::DEFAULT_EXPIRES);
        $link = $this->objects->presign($bucket, $data['key'], $data['method'], $expiresIn);
        $what = $data['method'] === 'put' ? 'upload' : 'download';
        Audit::record($request, 'Made storage link', "{$bucket->customer->name} {$bucket->name}/{$data['key']}: {$what}, {$expiresIn} seconds", $bucket->customer_id);

        return response()->json($link, 201);
    }

    /** The validation rule of an object key, or of a prefix. */
    private static function keyRule(bool $prefix): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($prefix): void {
            if (! is_string($value) || ! StorageObjects::validKey($value, $prefix)) {
                $fail('Use 1 to 1024 bytes of UTF-8 with no control characters. Do not start with "/", and do not use "//" or a part "." or "..".');
            }
        };
    }
}
