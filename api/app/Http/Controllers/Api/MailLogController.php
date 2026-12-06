<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MailDomain;
use App\Models\Server;
use App\Services\MailLogs;
use App\Validation\Input;
use App\Validation\InputRules;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The delivery log of the mail server: one entry for each step of the delivery of a message.
 * One mail server has the mail of many customers, and it does not keep them apart. Thus the
 * panel always gives the agent the domains of the search: a user sees only the entries of a
 * mail domain that the user can see. An administrator can search a full mail server.
 */
class MailLogController extends Controller
{
    public function __construct(private MailLogs $logs) {}

    /**
     * The entries of one mail domain, from each member of its mail cluster. The search starts
     * when the panel added the domain: the entries before it can be of an earlier owner of the
     * domain name.
     */
    public function domain(Request $request, string $id): JsonResponse
    {
        $ids = $request->user()->visibleCustomerIds();
        $domain = MailDomain::with('server')->when($ids !== null, fn (Builder $q) => $q->whereIn('customer_id', $ids))->findOrFail($id);
        $data = self::validated($request, false);
        $added = $domain->created_at?->copy()->utc();
        if ($added !== null && (! isset($data['from']) || Carbon::parse($data['from'])->lt($added))) {
            $data['from'] = $added->format('Y-m-d\TH:i:s.u\Z');
        }
        if (isset($data['from'], $data['to']) && ! Carbon::parse($data['to'])->gt(Carbon::parse($data['from']))) {
            return response()->json(['entries' => [], 'next' => null, 'readBackTo' => null, 'partial' => false]);
        }

        return response()->json($this->logs->search(MailLogs::servers($domain->server), self::call($data, [$domain->name]), $data['cursor'] ?? null, 'The mail server of this domain is not ready.'));
    }

    /** The entries of the mail server of one server, for all domains or for one domain. Only this server. */
    public function server(Request $request, string $id): JsonResponse
    {
        $server = Server::findOrFail($id);
        abort_if(! $server->hasMail(), 409, 'Email is not turned on for this server.');
        $data = self::validated($request, true);
        $domain = (string) ($data['domain'] ?? '');

        return response()->json($this->logs->search(collect([$server]), self::call($data, $domain === '' ? [] : [$domain]), $data['cursor'] ?? null, 'The mail server of this server is not ready.'));
    }

    /**
     * Checks the search of a request.
     *
     * @return array<string, mixed>
     */
    private static function validated(Request $request, bool $domain): array
    {
        return $request->validate([
            'domain' => [$domain ? 'sometimes' : 'prohibited', 'nullable', 'string', Input::rule('domain')],
            'address' => ['sometimes', 'nullable', 'string', Input::rule('mailAddress')],
            'status' => ['sometimes', 'nullable', 'string', 'max:100', self::statuses()],
            'q' => ['sometimes', 'nullable', 'string', Input::rule('logSearch')],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after:from'],
            'cursor' => ['sometimes', 'string', Input::rule('logCursor')],
            'limit' => ['sometimes', 'integer', 'between:1,'.InputRules::MAX_LOG_ENTRIES],
        ]);
    }

    /**
     * The request for the agent, with an empty cursor. With no domains, the search covers all
     * the domains of the mail server. MailLogs leaves out each empty value.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $domains
     * @return array<string, mixed>
     */
    private static function call(array $data, array $domains): array
    {
        $time = fn (string $key) => isset($data[$key]) ? Carbon::parse($data[$key])->utc()->format('Y-m-d\TH:i:s.u\Z') : '';

        return [
            'domains' => $domains,
            'allDomains' => $domains === [],
            'address' => (string) ($data['address'] ?? ''),
            'statuses' => isset($data['status']) ? array_values(array_unique(array_map('trim', explode(',', $data['status'])))) : [],
            'text' => trim((string) ($data['q'] ?? '')),
            'from' => $time('from'),
            'to' => $time('to'),
            'cursor' => '',
            'limit' => (int) ($data['limit'] ?? 100),
        ];
    }

    /** A rule for the states of the entries, with commas between them. */
    private static function statuses(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $items = array_map('trim', explode(',', (string) $value));
            if (count($items) > count(InputRules::MAIL_LOG_STATUSES) || array_diff($items, InputRules::MAIL_LOG_STATUSES) !== []) {
                $fail('Use accepted, delivered, junk, deferred, bounced or refused.');
            }
        };
    }
}
