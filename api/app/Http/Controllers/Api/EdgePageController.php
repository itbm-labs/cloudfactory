<?php

namespace App\Http\Controllers\Api;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Services\Audit;
use App\Services\EdgePages;
use App\Services\JobDispatcher;
use App\Validation\Input;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The texts of the pages that the visitors of a website see in place of the website: the
 * maintenance page, the pages of a suspended and of a stopped website, and the first page of a
 * new website (App\Services\EdgePages). An administrator changes the texts of the default
 * brand. A reseller changes the texts of its own brand, which its customers see.
 */
class EdgePageController extends Controller
{
    public function __construct(private JobDispatcher $jobs) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json(self::answer($this->brandOf($request)));
    }

    public function update(Request $request): JsonResponse
    {
        $reseller = $this->brandOf($request);
        $data = $request->validate(EdgePages::rules());
        $before = EdgePages::saved($reseller);
        EdgePages::save($reseller, $data['pages']);
        $after = EdgePages::saved($reseller?->refresh());
        $jobs = 0;
        if ($after !== $before) {
            $changed = array_keys(array_filter(array_flip(EdgePages::PAGES), fn ($_, string $page) => ($before[$page] ?? []) !== ($after[$page] ?? []), ARRAY_FILTER_USE_BOTH));
            Audit::record($request, 'Changed the website pages', ($reseller?->name ?? 'Default brand').': '.implode(', ', $changed), $reseller?->id);
            // The websites that show a page now get the new page at once.
            $jobs = EdgePages::reapply($reseller, $this->jobs);
        }

        return response()->json([...self::answer($reseller), 'jobs' => $jobs]);
    }

    /** A page with texts that are not saved yet, for the preview of the form. */
    public function preview(Request $request): JsonResponse
    {
        $reseller = $this->brandOf($request);
        $data = $request->validate([
            'page' => ['required', 'string', 'in:'.implode(',', EdgePages::PAGES)],
            'title' => ['sometimes', 'nullable', 'string', Input::rule('edgePageTitle')],
            'message' => ['sometimes', 'nullable', 'string', Input::rule('edgePageMessage')],
        ]);

        return response()->json(['html' => EdgePages::render($data['page'], $reseller, [
            'title' => $data['title'] ?? null,
            'message' => $data['message'] ?? null,
        ])]);
    }

    /**
     * The brand of the user: null for the default brand of an administrator, or the reseller.
     * A website owner has no brand of its own.
     */
    private function brandOf(Request $request): ?Customer
    {
        $user = $request->user();
        if ($user->isAdministrator()) {
            return null;
        }
        abort_unless($user->role === Role::Reseller && $user->customer, 403, 'Only an administrator or a reseller can change the website pages.');

        return $user->customer;
    }

    /** @return array<string, mixed> */
    private static function answer(?Customer $reseller): array
    {
        $saved = EdgePages::saved($reseller);
        $pages = [];
        foreach (EdgePages::PAGES as $page) {
            $pages[$page] = ['title' => $saved[$page]['title'] ?? null, 'message' => $saved[$page]['message'] ?? null];
        }

        return ['pages' => $pages, 'defaults' => EdgePages::DEFAULTS];
    }
}
