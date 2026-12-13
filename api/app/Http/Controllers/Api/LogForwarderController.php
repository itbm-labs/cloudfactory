<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Models\LogForwarder;
use App\Models\Website;
use App\Services\AgentCallException;
use App\Services\Audit;
use App\Services\LogForwarding;
use App\Services\WebsiteTransfer;
use App\Validation\Input;
use App\Validation\InputRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The log forwarders of a website (docs/log-forwarding.md). The agent of the server of the
 * website sends the access log, the output and the errors of the website to each forwarder
 * that is on. After each change, the panel sends all forwarders of the website to the agent
 * (LogForwarding::dispatch). The API never gives the credentials of a forwarder.
 */
class LogForwarderController extends Controller
{
    use Concerns;

    /** The input rule of the address of each kind. */
    private const URL_RULES = [
        LogForwarder::SYSLOG => 'logForwardSyslogUrl',
        LogForwarder::LOKI => 'logForwardLokiUrl',
        LogForwarder::HTTP => 'logForwardHttpUrl',
    ];

    /** The fields of the credentials of each kind. */
    private const CREDENTIALS = [
        LogForwarder::SYSLOG => [],
        LogForwarder::LOKI => ['username', 'password', 'token', 'tenant'],
        LogForwarder::HTTP => ['headerName', 'headerValue'],
    ];

    public function __construct(private LogForwarding $forwarding) {}

    public function index(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->findWebsite($request, $websiteId);
        $forwarders = LogForwarding::of($website);
        $states = $forwarders === [] ? [] : $this->forwarding->states($website);

        return response()->json([
            'data' => array_map(fn (LogForwarder $f) => self::resource($f, $states), $forwarders),
            'limit' => LogForwarding::limit($website),
        ]);
    }

    public function store(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->changeable($request, $websiteId);
        $data = $request->validate([
            'kind' => ['required', 'string', 'in:'.implode(',', LogForwarder::KINDS)],
            ...self::rules('required'),
        ]);
        $limit = LogForwarding::limit($website);
        if ($limit === 0) {
            throw ValidationException::withMessages(['plan' => 'The plan of this website does not include log forwarding. Ask your provider for a different plan.']);
        }
        if (LogForwarder::where('website_id', $website->id)->count() >= $limit) {
            $noun = $limit === 1 ? 'log forwarder' : 'log forwarders';
            throw ValidationException::withMessages(['plan' => "The plan of this website permits {$limit} {$noun}. Remove one first, or ask your provider for a different plan."]);
        }
        $values = self::checked([
            'kind' => $data['kind'],
            'name' => trim($data['name']),
            'url' => $data['url'],
            'sources' => array_values($data['sources']),
            'credentials' => self::credentials($data['credentials'] ?? []),
            'enabled' => $data['enabled'] ?? true,
        ]);
        [$forwarder, $job] = DB::transaction(function () use ($website, $values) {
            // The destination is for the customer of the website. A transfer of the website can
            // give it a different customer at the same time (WebsiteTransfer).
            WebsiteTransfer::refuseNewCustomer($website);
            $forwarder = LogForwarder::create(['website_id' => $website->id, ...$values]);

            return [$forwarder, $this->forwarding->dispatch($website, 'Add a log forwarder')];
        });
        Audit::record($request, 'Added log forwarder', "{$website->name}: {$forwarder->name} ({$forwarder->kind})", $website->customer_id);

        return response()->json(['logForwarder' => self::resource($forwarder, []), 'job' => new JobResource($job)], 202);
    }

    public function update(Request $request, string $websiteId, string $forwarderId): JsonResponse
    {
        $website = $this->changeable($request, $websiteId);
        $forwarder = LogForwarder::where('website_id', $website->id)->findOrFail($forwarderId);
        $data = $request->validate([
            'kind' => ['sometimes', 'string', 'in:'.implode(',', LogForwarder::KINDS)],
            ...self::rules('sometimes'),
        ]);
        $kind = $data['kind'] ?? $forwarder->kind;
        $url = $data['url'] ?? $forwarder->url;
        $keep = (array) ($forwarder->credentials ?? []);
        // A request without credentials keeps the credentials of the forwarder. A different
        // destination would get them, so a change of the kind, the host or the port needs the
        // credentials again: a user who cannot read them must not send them to a host of their own.
        if (! array_key_exists('credentials', $data) && $keep !== [] && ($kind !== $forwarder->kind || self::origin($url) !== self::origin($forwarder->url))) {
            throw ValidationException::withMessages(['credentials' => 'Enter the credentials again for the new destination, or remove them.']);
        }
        $values = self::checked([
            'kind' => $kind,
            'name' => isset($data['name']) ? trim($data['name']) : $forwarder->name,
            'url' => $url,
            'sources' => isset($data['sources']) ? array_values($data['sources']) : $forwarder->sources,
            'credentials' => array_key_exists('credentials', $data) ? self::credentials($data['credentials'] ?? []) : $keep,
            'enabled' => $data['enabled'] ?? $forwarder->enabled,
        ]);
        $job = DB::transaction(function () use ($website, $forwarder, $values) {
            // As store().
            WebsiteTransfer::refuseNewCustomer($website);
            $forwarder->update($values);

            return $this->forwarding->dispatch($website, 'Change a log forwarder');
        });
        Audit::record($request, 'Changed log forwarder', "{$website->name}: {$forwarder->name} ({$forwarder->kind})", $website->customer_id);

        return response()->json(['logForwarder' => self::resource($forwarder, []), 'job' => new JobResource($job)], 202);
    }

    public function destroy(Request $request, string $websiteId, string $forwarderId): JsonResponse
    {
        $website = $this->changeable($request, $websiteId);
        $forwarder = LogForwarder::where('website_id', $website->id)->findOrFail($forwarderId);
        $forwarder->delete();
        $job = $this->forwarding->dispatch($website, 'Remove a log forwarder');
        Audit::record($request, 'Removed log forwarder', "{$website->name}: {$forwarder->name} ({$forwarder->kind})", $website->customer_id);

        return response()->json(['job' => new JobResource($job)], 202);
    }

    /** Sends one test entry to the forwarder now. The forwarder does not need to be on. */
    public function test(Request $request, string $websiteId, string $forwarderId): JsonResponse
    {
        $website = $this->changeable($request, $websiteId);
        $forwarder = LogForwarder::where('website_id', $website->id)->findOrFail($forwarderId);
        abort_if($website->server === null, 409, 'This website has no server.');
        try {
            $error = $this->forwarding->test($website, $forwarder);
        } catch (AgentCallException $e) {
            abort($e->status(), $e->userMessage());
        }
        if ($error !== null) {
            throw ValidationException::withMessages(['url' => "The destination did not accept the test entry: {$error}"]);
        }

        return response()->json(['ok' => true]);
    }

    /** A website that a user can change the log forwarders of. */
    private function changeable(Request $request, string $websiteId): Website
    {
        $website = $this->findWebsite($request, $websiteId);
        WebsiteController::refuseFailed($website);
        abort_if($website->customer?->isSuspended() ?? false, 409, 'This customer is suspended. Lift the suspension before you change the log forwarding.');

        return $website;
    }

    /** The scheme, the host and the port of an address, in lower case. */
    private static function origin(string $url): string
    {
        $u = parse_url($url) ?: [];

        return strtolower(($u['scheme'] ?? '').'://'.($u['host'] ?? '').':'.($u['port'] ?? ''));
    }

    /**
     * The rules of the fields of a request. The address and the credentials also have the rules
     * of their kind (checked).
     *
     * @return array<string, list<mixed>>
     */
    private static function rules(string $presence): array
    {
        return [
            'name' => [$presence, 'string', 'max:100', 'regex:/^[^\x00-\x1f\x7f]+$/u'],
            'url' => [$presence, 'string', 'max:500'],
            'sources' => [$presence, 'array', 'min:1', 'max:'.count(LogForwarder::SOURCES)],
            'sources.*' => ['string', 'distinct', 'in:'.implode(',', LogForwarder::SOURCES)],
            'credentials' => ['sometimes', 'nullable', 'array:username,password,token,tenant,headerName,headerValue'],
            'credentials.*' => ['nullable', 'string', 'max:4096'],
            'enabled' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * The credentials of a request, with no empty fields.
     *
     * @param  array<string, mixed>|null  $given
     * @return array<string, string>
     */
    private static function credentials(?array $given): array
    {
        return array_filter(array_map(fn ($v) => is_string($v) ? $v : '', $given ?? []), fn (string $v) => $v !== '');
    }

    /**
     * Checks a forwarder with the shared input rules of its kind, as the agent does
     * (logship.Forwarder.Check).
     *
     * @param  array<string, mixed>  $f
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private static function checked(array $f): array
    {
        $fail = fn (string $field, string $message) => throw ValidationException::withMessages([$field => $message]);
        $rule = self::URL_RULES[$f['kind']];
        if (! Input::valid($rule, $f['url'])) {
            $fail('url', InputRules::MESSAGES[$rule]);
        }
        // A host that is an IP address must be public. The agent checks each address of a host
        // name each time that it connects.
        $host = trim((string) parse_url(str_replace('syslog+tls://', 'https://', $f['url']), PHP_URL_HOST), '[]');
        if (filter_var($host, FILTER_VALIDATE_IP) && ! LogForwarding::isPublic($host)) {
            $fail('url', "The address {$host} is not a public address.");
        }
        $c = $f['credentials'];
        $other = array_diff(array_keys($c), self::CREDENTIALS[$f['kind']]);
        if ($other !== []) {
            $fail('credentials', match ($f['kind']) {
                LogForwarder::SYSLOG => 'A syslog forwarder has no credentials: the agent uses TLS with no client certificate.',
                LogForwarder::LOKI => 'A Loki forwarder has a user name and a password, or a token, and a tenant.',
                default => 'An HTTP forwarder has one header as its credential.',
            });
        }
        $given = fn (string $key) => isset($c[$key]);
        if ($f['kind'] === LogForwarder::LOKI) {
            if ($given('username') !== $given('password')) {
                $fail('credentials.password', 'Enter the user name and the password of the Loki server, or neither.');
            }
            if ($given('token') && $given('username')) {
                $fail('credentials.token', 'Enter a user name and a password, or a token, not both.');
            }
            if ($given('username') && ! Input::valid('logForwardUser', $c['username'])) {
                $fail('credentials.username', InputRules::MESSAGES['logForwardUser']);
            }
            if ($given('tenant') && ! Input::valid('logForwardTenant', $c['tenant'])) {
                $fail('credentials.tenant', InputRules::MESSAGES['logForwardTenant']);
            }
        }
        if ($f['kind'] === LogForwarder::HTTP) {
            if ($given('headerName') !== $given('headerValue')) {
                $fail('credentials.headerValue', 'Enter the name and the value of the header, or neither.');
            }
            if ($given('headerName') && ! Input::valid('logForwardHeader', $c['headerName'])) {
                $fail('credentials.headerName', InputRules::MESSAGES['logForwardHeader']);
            }
        }
        foreach (['password', 'token', 'headerValue'] as $secret) {
            if ($given($secret) && ! Input::valid('logForwardSecret', $c[$secret])) {
                $fail("credentials.{$secret}", InputRules::MESSAGES['logForwardSecret']);
            }
        }
        $f['credentials'] = $c === [] ? null : $c;

        return $f;
    }

    /**
     * A forwarder for the API, with no credentials. $states has the state of each forwarder
     * from the agent; null when the agent did not answer.
     *
     * @param  array<string, array<string, mixed>>|null  $states
     * @return array<string, mixed>
     */
    public static function resource(LogForwarder $f, ?array $states): array
    {
        return [
            'id' => $f->id,
            'kind' => $f->kind,
            'name' => $f->name,
            'url' => $f->url,
            'sources' => array_values($f->sources ?? []),
            'enabled' => $f->enabled,
            'hasCredentials' => ($f->credentials ?? []) !== [],
            'createdAt' => $f->created_at?->toIso8601String(),
            // A forwarder that is off, or that the agent does not have yet, has no state.
            'state' => $states[$f->id] ?? ($states === null || ! $f->enabled ? null : ['sent' => 0, 'dropped' => 0, 'lastError' => null, 'lastSentAt' => null]),
        ];
    }
}
