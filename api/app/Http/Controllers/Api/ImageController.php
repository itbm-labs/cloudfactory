<?php

namespace App\Http\Controllers\Api;

use App\Enums\UpdatePolicy;
use App\Http\Controllers\Controller;
use App\Models\Image;
use App\Models\ImageScan;
use App\Services\Audit;
use App\Services\ImageScans;
use App\Services\ImageUpdateChecker;
use App\Services\Registry\CosignVerifier;
use App\Services\Registry\RegistryClient;
use App\Services\RolloutEngine;
use App\Validation\Input;
use App\Validation\InputRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** FR-307 and FR-1106 to FR-1110: runtime images and their update policy. */
class ImageController extends Controller
{
    public function index(): JsonResponse
    {
        // The container images of the customers are on their own page (ContainerImageController).
        $images = Image::with('pack')->whereNull('customer_id')->withCount('websites')->orderBy('name')->get();
        $scans = ImageScans::ofImages($images);

        return response()->json(['data' => $images->map(fn (Image $i) => self::present($i, $scans))]);
    }

    /**
     * The images that the user can select for a new website. A customer or a reseller sees
     * the official images only. An administrator also sees the images that they added.
     */
    public function runtimes(Request $request): JsonResponse
    {
        $images = Image::with('pack')->where('family', '!=', 'edge')->whereNull('customer_id')
            ->when(! $request->user()->isAdministrator(), fn ($q) => $q->where('custom', false))
            ->orderBy('name')->get();

        return response()->json(['data' => $images->map(fn (Image $i) => [
            'id' => $i->id, 'name' => $i->name, 'family' => $i->family, 'tag' => $i->tag,
            'phpVersion' => $i->php_version, 'version' => $i->runtime_version, 'custom' => $i->custom, 'supportEndsAt' => $i->support_ends_at?->toIso8601String(),
            // The usual commands of an application image, for the form of a new website.
            'defaults' => $i->appDefaults(),
            'pack' => self::presentPack($i),
        ])]);
    }

    /** FR-307: an administrator adds an OCI image of their choice. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            // Audit finding R5: the reference starts with the host name of a registry, because
            // the agent and the signature policy do not accept a short name such as "nginx".
            'reference' => ['required', Input::rule('imageReference')],
            'tag' => ['required', Input::rule('imageTag')],
            // FR-1110: automatic or manual updates for each image.
            'policy' => ['required', Rule::in([UpdatePolicy::Automatic->value, UpdatePolicy::Manual->value])],
            ...self::runRules(),
        ]);
        // A new runtime comes from a pack (PackController), not from an image of this form.
        $image = Image::create([...self::fields($data), 'family' => 'custom', 'custom' => true]);
        Audit::record($request, 'Added image', "{$data['reference']}:{$data['tag']}");

        return response()->json(self::present($image), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $image = Image::with('pack')->whereNull('customer_id')->findOrFail($id);
        $data = $request->validate(['policy' => ['sometimes', Rule::enum(UpdatePolicy::class)], ...($image->custom ? self::runRules() : [])]);
        $image->update(self::fields($data));
        Audit::record($request, 'Changed image', $image->name.(isset($data['policy']) ? ": {$data['policy']}" : ''));

        return response()->json(self::present($image));
    }

    /** FR-1110: check the registry for a new version of this image now. */
    public function check(Request $request, string $id, RolloutEngine $rollouts): JsonResponse
    {
        $image = Image::whereNull('customer_id')->findOrFail($id);
        $checker = new ImageUpdateChecker(new RegistryClient, CosignVerifier::fromConfig(), $rollouts);
        $checker->check($image);
        Audit::record($request, 'Checked image for updates', $image->name);

        return response()->json(self::present($image->fresh()));
    }

    /** FR-307: the HTTP port and the start command of a custom image. The agent checks the same limits. */
    private static function runRules(): array
    {
        return [
            'containerPort' => ['sometimes', 'nullable', 'integer', 'between:1,65535'],
            'command' => ['sometimes', 'nullable', 'array', 'max:'.InputRules::MAX_COMMAND_ARGUMENTS],
            'command.*' => ['string', Input::rule('commandArgument')],
        ];
    }

    private static function fields(array $data): array
    {
        $out = array_diff_key($data, ['containerPort' => true, 'command' => true]);
        if (array_key_exists('containerPort', $data)) {
            $out['container_port'] = $data['containerPort'];
        }
        if (array_key_exists('command', $data)) {
            $out['command'] = $data['command'] ?: null;
        }

        return $out;
    }

    /** @return array{id: string, slug: string, name: string, version: string}|null The pack of the image. */
    private static function presentPack(Image $i): ?array
    {
        $p = $i->pack;

        return $p ? ['id' => $p->id, 'slug' => $p->slug, 'name' => $p->name, 'version' => $p->version] : null;
    }

    /** @param  array<string, ImageScan>|null  $scans  the scans of a list (ImageScans::ofImages) */
    public static function present(Image $i, ?array $scans = null): array
    {
        return [
            'id' => $i->id,
            'name' => $i->name,
            'family' => $i->family,
            'reference' => $i->reference,
            'tag' => $i->tag,
            'digest' => $i->digest,
            'availableTag' => $i->available_tag,
            'availableDigest' => $i->available_digest,
            'phpVersion' => $i->php_version,
            'version' => $i->runtime_version,
            'supportEndsAt' => $i->support_ends_at?->toDateString(),
            'policy' => $i->policy->value,
            'custom' => $i->custom,
            'pack' => self::presentPack($i),
            'defaults' => $i->appDefaults(),
            'signatureVerified' => $i->signature_verified,
            'checkedAt' => $i->checked_at?->toIso8601String(),
            'checkError' => $i->check_error,
            'containerPort' => $i->custom ? ($i->container_port ?? 8080) : 8080,
            'command' => $i->command ?? [],
            'websites' => $i->websites_count ?? null,
            // The last vulnerability scan of the current version of a custom image (ImageScans).
            'imageScan' => ImageScans::summary(ImageScans::ofImage($i, $scans)),
        ];
    }
}
