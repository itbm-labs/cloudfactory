<?php

namespace App\Http\Controllers\Api;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Services\Audit;
use App\Services\Dns\Templates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * DNS zone templates: the records that the panel adds to each new zone (App\Services\Dns\Templates).
 * The administrator changes the default template of the panel. A reseller changes the template
 * of its own brand, which its zones and the zones of its customers get.
 */
class DnsTemplateController extends Controller
{
    /** The default template. Only an administrator. */
    public function showDefault(): JsonResponse
    {
        return response()->json(self::answer(null));
    }

    public function updateDefault(Request $request): JsonResponse
    {
        return $this->save($request, null);
    }

    /** The template of the reseller of the user. */
    public function show(Request $request): JsonResponse
    {
        return response()->json(self::answer(self::reseller($request)));
    }

    public function update(Request $request): JsonResponse
    {
        return $this->save($request, self::reseller($request));
    }

    private function save(Request $request, ?Customer $reseller): JsonResponse
    {
        $data = $request->validate([
            'records' => ['present', 'array', 'list', 'max:'.Templates::MAX_RECORDS],
            'records.*' => ['array'],
            'records.*.name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'records.*.type' => ['required', 'string', 'max:10'],
            // A TLSA record can have 4096 hexadecimal digits and its three numbers.
            'records.*.value' => ['required', 'string', 'max:8192'],
            'records.*.ttl' => ['sometimes', 'nullable', 'integer'],
            'records.*.priority' => ['sometimes', 'nullable', 'integer'],
            'records.*.proxied' => ['sometimes', 'nullable', 'boolean'],
        ], [
            'records.max' => 'A DNS template can have '.Templates::MAX_RECORDS.' records.',
            'records.*.type.required' => 'Select a type.',
            'records.*.value.required' => 'Enter a value.',
        ]);
        // A form sends a number as text. The rule "integer" accepts it, thus the value becomes a
        // number here.
        $input = array_map(function (array $r) {
            foreach (['ttl', 'priority'] as $field) {
                if (is_string($r[$field] ?? null) && preg_match('/^-?\d{1,10}$/D', $r[$field])) {
                    $r[$field] = (int) $r[$field];
                }
            }

            return $r;
        }, $data['records']);
        $records = Templates::check($input);
        $before = Templates::of($reseller)?->records ?? [];
        Templates::save($reseller, $records);
        if ($records !== $before) {
            $count = count($records);
            Audit::record($request, 'Changed the DNS template', ($reseller?->name ?? 'Default brand').': '.($count === 0 ? 'no records' : "{$count} ".($count === 1 ? 'record' : 'records')), $reseller?->id);
        }

        return response()->json(self::answer($reseller));
    }

    /**
     * The reseller of the user. Only a reseller has a template of its own: an administrator
     * changes the default template.
     */
    private static function reseller(Request $request): Customer
    {
        $user = $request->user();
        abort_unless($user->role === Role::Reseller && $user->customer?->role === 'reseller', 403, 'Only a reseller has a DNS template of its own. An administrator changes the default DNS template.');

        return $user->customer;
    }

    /** @return array<string, mixed> */
    private static function answer(?Customer $reseller): array
    {
        $template = Templates::of($reseller);

        return [
            'records' => $template?->records ?? [],
            // The values of the variables where the brand gives them. The other variables have a
            // value for each zone.
            'variables' => ['domain' => null, 'ipv4' => null, 'ipv6' => null, 'mailHost' => Templates::mailHost($reseller)],
            // A reseller: the number of records that its zones and the zones of its customers get
            // when it has no template, from the template above it or the default template. Null
            // for the default template.
            'fallbackRecords' => $reseller === null ? null : count(Templates::fallback($reseller)?->records ?? []),
            'updatedAt' => $template?->updated_at?->toIso8601String(),
        ];
    }
}
