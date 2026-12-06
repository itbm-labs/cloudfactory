<?php

namespace App\Services;

use App\Enums\AgentAction;
use App\Models\AgentJob;
use App\Models\LogForwarder;
use App\Models\Website;
use App\Plans\PlanFeatures;
use App\Services\Notifications\SmtpHost;
use App\Validation\InputRules;

/**
 * The log forwarding of the websites (docs/log-forwarding.md). After each change, the panel
 * sends all forwarders of the website to the agent of its server (SetLogForwarding). The agent
 * keeps them in a file and sends the new entries of the logs to each forwarder that is on.
 */
class LogForwarding
{
    /** The time limit of a read of the state of the forwarders, in seconds. */
    public const STATE_TIMEOUT = 5;

    /** The time limit of a test entry, in seconds. The agent itself waits 15 seconds. */
    public const TEST_TIMEOUT = 20;

    /**
     * IPv6 ranges that the agent refuses (validate.PublicAddress) and SmtpHost::isPublic
     * accepts. NAT64 (64:ff9b::/96 and 64:ff9b:1::/48) can reach a private IPv4 network through
     * a gateway, and 2001:db8::/32 is for documentation.
     */
    private const NOT_PUBLIC_V6 = [['64:ff9b::', 96], ['64:ff9b:1::', 48], ['2001:db8::', 32]];

    public function __construct(private JobDispatcher $jobs, private AgentClient $agent) {}

    /** @return list<LogForwarder> */
    public static function of(Website $website): array
    {
        return LogForwarder::where('website_id', $website->id)->orderBy('created_at')->orderBy('id')->get()->all();
    }

    /**
     * The number of forwarders that the website can have: the smallest limit of its plans
     * (PlanFeatures::plansOf). A website with no plan has the limit of the agent.
     */
    public static function limit(Website $website): int
    {
        $limits = array_map(fn ($plan) => $plan->limit('log_forwarders'), PlanFeatures::plansOf($website));

        return min([InputRules::MAX_LOG_FORWARDERS, ...$limits]);
    }

    /** Sends all forwarders of the website to the agent of its server. */
    public function dispatch(Website $website, string $title): AgentJob
    {
        return $this->jobs->dispatch($website->server, AgentAction::SetLogForwarding, [
            'websiteId' => $website->id,
            'unixUser' => $website->unix_user,
            'websiteName' => $website->name,
            'forwarders' => array_map(self::forAgent(...), self::of($website)),
        ], $title, $website);
    }

    /** The new server of a website that moved gets its forwarders. */
    public function websiteMoved(Website $website): void
    {
        if (LogForwarder::where('website_id', $website->id)->exists()) {
            $this->dispatch($website, "Forward the logs of {$website->name}");
        }
    }

    /**
     * The agent writes the name of the website in each entry. After a change of the name, the
     * agent gets the forwarders again with the new name.
     */
    public function websiteRenamed(Website $website): void
    {
        if ($website->server !== null && LogForwarder::where('website_id', $website->id)->exists()) {
            $this->dispatch($website, "Forward the logs of {$website->name}");
        }
    }

    /**
     * The state of each forwarder that is on, by ID, from the agent. Null when the agent does
     * not answer in time: the list of the forwarders loads with no state.
     *
     * @return array<string, array<string, mixed>>|null
     */
    public function states(Website $website): ?array
    {
        if ($website->server === null) {
            return null;
        }
        try {
            $result = $this->agent->call($website->server, 'GetLogForwarding', ['websiteId' => $website->id], self::STATE_TIMEOUT);
        } catch (AgentCallException) {
            return null;
        }
        $out = [];
        foreach ((array) ($result['forwarders'] ?? []) as $s) {
            // The agent gives each 64-bit number as text.
            $out[(string) ($s['id'] ?? '')] = [
                'sent' => (int) ($s['sent'] ?? 0),
                'dropped' => (int) ($s['dropped'] ?? 0),
                'lastError' => ($s['lastError'] ?? '') !== '' ? (string) $s['lastError'] : null,
                'lastSentAt' => ($s['lastSentAt'] ?? '') !== '' ? (string) $s['lastSentAt'] : null,
            ];
        }

        return $out;
    }

    /**
     * Asks the agent to send one test entry to the forwarder now. Gives the error of the
     * destination, or null when the destination accepted the entry.
     *
     * @throws AgentCallException
     */
    public function test(Website $website, LogForwarder $forwarder): ?string
    {
        $result = $this->agent->call($website->server, 'TestLogForwarder', [
            'websiteId' => $website->id,
            'websiteName' => $website->name,
            'forwarder' => self::forAgent($forwarder),
        ], self::TEST_TIMEOUT);
        $error = (string) ($result['error'] ?? '');

        return $error === '' ? null : $error;
    }

    /**
     * A forwarder for the agent, with its credentials. Only the payload of the job has them,
     * and the panel keeps the payload encrypted. A forwarder with no credentials has no field
     * `credentials`: the payload of a job is an array again when the panel reads it, so empty
     * credentials become `[]`, and the agent does not accept a list for a message.
     *
     * @return array<string, mixed>
     */
    public static function forAgent(LogForwarder $f): array
    {
        $credentials = array_filter((array) ($f->credentials ?? []), fn ($v) => is_string($v) && $v !== '');

        return [
            'id' => $f->id,
            'kind' => $f->kind,
            'url' => $f->url,
            'sources' => array_values($f->sources ?? []),
            'enabled' => $f->enabled,
            ...($credentials === [] ? [] : ['credentials' => $credentials]),
        ];
    }

    /** True for an address that the agent connects to (validate.PublicAddress in the agent). */
    public static function isPublic(string $ip): bool
    {
        if (! SmtpHost::isPublic($ip)) {
            return false;
        }
        $bin = (string) @inet_pton($ip);
        foreach (self::NOT_PUBLIC_V6 as [$net, $bits]) {
            $prefix = (string) inet_pton($net);
            if (strlen($bin) === 16 && substr($bin, 0, intdiv($bits, 8)) === substr($prefix, 0, intdiv($bits, 8))) {
                return false;
            }
        }

        return true;
    }
}
