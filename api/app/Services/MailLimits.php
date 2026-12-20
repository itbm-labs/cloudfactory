<?php

namespace App\Services;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Models\AgentJob;
use App\Models\Customer;
use App\Models\Mailbox;
use App\Models\MailCluster;
use App\Models\MailDomain;
use App\Models\MailSendCount;
use App\Models\Plan;
use App\Models\Server;
use App\Models\UsageAlert;
use App\Plans\Features\MailDomainSendsPerHour;
use App\Plans\Features\MailSendsPerHour;
use App\Plans\PlanFeatures;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The sending limits of the outgoing mail (docs/architecture.md, "Sending limits").
 *
 * A limit is a number of emails in one UTC hour. Each recipient counts as one email, and 0 is no
 * limit. The plan of the customer gives the limit of each mailbox (mail_sends_per_hour) and of
 * each mail domain (mail_domain_sends_per_hour). The plan of each reseller above the customer
 * can make the limit smaller. The mail settings of a server give the limit of all the mailboxes
 * of the server together (sendsPerHour). All the mailboxes of a mail domain belong to one
 * customer, so the panel sends the limits for each mail domain.
 *
 * The panel sends all the limits of the mail server in one SetMailLimits job (sync). The server,
 * or the mail cluster for the members of a cluster, keeps the state of the limits of the mail
 * server in "mail_limits_hash": null when the panel did not apply limits (the same as no
 * limits), the hash of the limits of the last job that succeeded, or UNKNOWN after a failed job.
 * A job goes out only when the limits are not the limits of that state. After a failed job, the
 * panel waits before it sends the same limits again (RETRY_MINUTES).
 *
 * The agent accepts at most MAX_TIERS different values of each kind of limit on one mail server.
 * The panel sends a smaller value for the other values (capTiers).
 *
 * The agent reports the emails that each mailbox sent in the current and the previous UTC hour
 * (record). The panel shows the counts with the mailboxes and the mail domains (forMailboxes and
 * forMailDomains), and opens an alert at 80% of a limit (checkAlerts).
 */
final class MailLimits
{
    /**
     * The time in minutes after a failed job before the panel sends the same limits again. The
     * time doubles with each failed job, up to one day.
     */
    public const RETRY_MINUTES = 15;

    /** The percent of a limit at which an alert opens. At 100%, the alert is critical. */
    public const WARNING_PERCENT = 80;

    /** The time that the panel keeps the counts, in days. */
    public const KEEP_DAYS = 2;

    /** The resource of the alerts of the sending limits. */
    public const RESOURCE = 'sends';

    /**
     * The largest number of different values of the limit of a mailbox, and of the limit of a
     * mail domain, on one mail server. The agent has the same limit.
     */
    public const MAX_TIERS = 100;

    /**
     * The value of "mail_limits_hash" when the panel does not know the limits of the mail server,
     * for example after a failed job. It is not equal to a hash, so the panel sends the limits
     * again.
     */
    public const UNKNOWN = '';

    /** The number of rows or IDs in one statement. */
    private const CHUNK = 1000;

    public function __construct(private JobDispatcher $jobs, private UsageRecorder $usage) {}

    /**
     * The smallest limit of the plans that is more than 0, or 0. A plan that does not have the
     * key gives the default 0.
     *
     * @param  iterable<Plan|null>  $plans
     */
    public static function smallest(iterable $plans, string $key): int
    {
        $limit = 0;
        foreach ($plans as $plan) {
            $value = (int) (PlanFeatures::values($plan?->features)[$key] ?? 0);
            if ($value > 0 && ($limit === 0 || $value < $limit)) {
                $limit = $value;
            }
        }

        return $limit;
    }

    /**
     * The limits of each customer, in few queries: the plan of the customer and the plans of the
     * resellers above it (PlanFeatures::plansOf).
     *
     * @param  iterable<string|null>  $customerIds
     * @return array<string, array{mailbox: int, domain: int}>
     */
    public static function customerLimits(iterable $customerIds): array
    {
        $ids = collect($customerIds)->filter()->unique()->values()->all();
        $known = [];
        $todo = $ids;
        while ($todo !== []) {
            foreach (array_chunk($todo, self::CHUNK) as $chunk) {
                foreach (Customer::with('plan')->whereIn('id', $chunk)->get(['id', 'reseller_id', 'plan_id']) as $customer) {
                    $known[$customer->id] = $customer;
                }
            }
            foreach ($todo as $id) {
                $known[$id] ??= null;
            }
            $todo = collect($known)->filter()->pluck('reseller_id')->filter(fn ($id) => $id !== null && ! array_key_exists($id, $known))->unique()->values()->all();
        }
        $limits = [];
        foreach ($ids as $id) {
            $plans = [];
            $seen = [];
            // A loop of resellers in bad data stops at a customer that the walk found before.
            for ($customer = $known[$id] ?? null; $customer !== null && ! isset($seen[$customer->id]); $customer = $known[$customer->reseller_id ?? ''] ?? null) {
                $seen[$customer->id] = true;
                $plans[] = $customer->plan;
            }
            $limits[$id] = ['mailbox' => self::smallest($plans, MailSendsPerHour::KEY), 'domain' => self::smallest($plans, MailDomainSendsPerHour::KEY)];
        }

        return $limits;
    }

    /**
     * The limits that the mail server of the server must have: the limit of the server, and the
     * limits of each active mail domain of the server, or of all the members of its mail cluster,
     * with a limit. A member of a cluster has no mail settings, so it has no limit of the server.
     * The domains are in the order of their names, so that the same limits give the same hash.
     * The values of the limits are the values for the agent (capTiers).
     *
     * @param  Collection<int, Server>|null  $servers  the servers of the mail domains (MailLogs::servers)
     * @return array{serverPerHour: int, domains: list<array{domain: string, mailboxPerHour: int, domainPerHour: int}>}
     */
    public static function desired(Server $server, ?Collection $servers = null): array
    {
        $servers ??= MailLogs::servers($server);
        $domains = MailDomain::whereIn('server_id', $servers->pluck('id'))->where('status', MailDomain::ACTIVE)->get(['id', 'name', 'customer_id']);
        $limits = self::customerLimits($domains->pluck('customer_id'));
        $list = [];
        foreach ($domains as $domain) {
            $name = strtolower($domain->name);
            $limit = $limits[$domain->customer_id] ?? ['mailbox' => 0, 'domain' => 0];
            if (isset($list[$name]) || ($limit['mailbox'] === 0 && $limit['domain'] === 0)) {
                continue;
            }
            $list[$name] = ['domain' => $name, 'mailboxPerHour' => $limit['mailbox'], 'domainPerHour' => $limit['domain']];
        }
        ksort($list, SORT_STRING);

        return [
            'serverPerHour' => $server->mail_cluster_id === null ? MailSettings::of($server)['sendsPerHour'] : 0,
            'domains' => self::capTiers(array_values($list)),
        ];
    }

    /**
     * Gives the limits of the domains with at most MAX_TIERS different values of each kind of
     * limit. The smallest value stays, and the values that the most domains use stay. Of two
     * values that the same number of domains use, the smaller value stays. Each other value
     * becomes the largest value below it that stays, so that a limit never becomes larger. The
     * API shows the value of the plan.
     *
     * @param  list<array{domain: string, mailboxPerHour: int, domainPerHour: int}>  $domains
     * @return list<array{domain: string, mailboxPerHour: int, domainPerHour: int}>
     */
    public static function capTiers(array $domains): array
    {
        foreach (['mailboxPerHour', 'domainPerHour'] as $kind) {
            $counts = array_count_values(array_filter(array_column($domains, $kind), fn (int $value) => $value > 0));
            if (count($counts) <= self::MAX_TIERS) {
                continue;
            }
            $values = array_keys($counts);
            $smallest = min($values);
            $others = array_values(array_diff($values, [$smallest]));
            usort($others, fn (int $a, int $b) => [$counts[$b], $a] <=> [$counts[$a], $b]);
            $kept = [$smallest, ...array_slice($others, 0, self::MAX_TIERS - 1)];
            sort($kept);
            $lower = [];
            foreach ($values as $value) {
                $down = $smallest;
                foreach ($kept as $tier) {
                    if ($tier > $value) {
                        break;
                    }
                    $down = $tier;
                }
                $lower[$value] = $down;
            }
            foreach ($domains as $i => $domain) {
                if ($domain[$kind] > 0) {
                    $domains[$i][$kind] = $lower[$domain[$kind]];
                }
            }
        }

        return $domains;
    }

    /**
     * The hash of the limits, also of a mail server with no limits.
     *
     * @param  array{serverPerHour: int, domains: list<array<string, mixed>>}  $desired
     */
    public static function hash(array $desired): string
    {
        return hash('sha256', (string) json_encode($desired));
    }

    /**
     * Sends the limits to the mail server of the server when they changed. Gives the job, or null
     * when the panel sends no job:
     *
     * - The server has no mail server that runs, or its mail cluster is not ready.
     * - The mail server has the limits already: the same hash, or no limits when the panel did
     *   not apply limits to it.
     * - A SetMailLimits job of the server or of its mail cluster is open. The panel calls sync
     *   again when it ends.
     * - The same limits failed a short time ago (RETRY_MINUTES).
     *
     * The check and the job are in one transaction with a lock on the row of the server or of the
     * mail cluster, so that two reports at the same time do not both send a job.
     */
    public function sync(Server $server, ?Carbon $now = null): ?AgentJob
    {
        if (! $server->hasMail() || $server->mail_status !== 'running') {
            return null;
        }
        $now ??= Carbon::now();

        return DB::transaction(function () use ($server, $now) {
            $cluster = null;
            if ($server->mail_cluster_id !== null) {
                $cluster = MailCluster::whereKey($server->mail_cluster_id)->lockForUpdate()->first();
                if ($cluster === null || $cluster->status !== MailCluster::RUNNING) {
                    return null;
                }
                $stored = $cluster->mail_limits_hash;
            } else {
                $stored = Server::whereKey($server->id)->lockForUpdate()->value('mail_limits_hash');
            }
            $servers = MailLogs::servers($server);
            $desired = self::desired($server, $servers);
            $hash = self::hash($desired);
            if ($hash === $stored || ($stored === null && $desired['serverPerHour'] === 0 && $desired['domains'] === [])) {
                return null;
            }
            $jobs = AgentJob::whereIn('server_id', $servers->pluck('id'))->where('action', AgentAction::SetMailLimits->value);
            if ((clone $jobs)->whereIn('state', [JobState::Queued->value, JobState::Running->value])->exists()) {
                return null;
            }
            $failures = $jobs->orderByDesc('created_at')->orderByDesc('id')->limit(16)->get(['id', 'state', 'payload', 'finished_at', 'created_at'])
                ->takeWhile(fn (AgentJob $job) => $job->state !== JobState::Succeeded)
                ->filter(fn (AgentJob $job) => $job->state === JobState::Failed && ($job->payload['limitsHash'] ?? null) === $hash)
                ->values();
            if ($failures->isNotEmpty()) {
                $wait = min(self::RETRY_MINUTES * 2 ** ($failures->count() - 1), 24 * 60);
                if ($failures->first()->finished_at?->gt($now->copy()->subMinutes($wait))) {
                    return null;
                }
            }
            $title = $cluster !== null ? "Set the sending limits of mail cluster {$cluster->name}" : "Set the sending limits of {$server->name}";

            // The job is not a part of an import, also when an import made the change.
            return JobDispatcher::forImport(null, fn () => $this->jobs->dispatch($server, AgentAction::SetMailLimits, $desired + ['limitsHash' => $hash], $title));
        });
    }

    /**
     * A job ended that changes the limits that the mail server must have, or that it has:
     *
     * - A mail domain became active, or the mail server removed a mail domain.
     * - A removal of a mail domain failed. The agent removes the limits of the domain before it
     *   removes the domain, so the panel does not know the limits now.
     * - A mail server started. A new mail server has no limits. A mail server that the panel
     *   set up again keeps the limits that it had, so the panel does not know them. The members
     *   of a mail cluster keep the limits in the store of the cluster, so a member that starts
     *   does not change them.
     * - A SetMailLimits job ended. When it succeeded, the mail server has the limits of the job.
     *   When it failed, the agent possibly applied a part of them.
     *
     * JobOutcome calls it in the transaction of the result of the job.
     */
    public static function jobFinished(AgentJob $job, bool $succeeded): void
    {
        $changes = match ($job->action) {
            AgentAction::SetMailDomain, AgentAction::SetMailServer => $succeeded,
            AgentAction::DeleteMailDomain, AgentAction::SetMailLimits => true,
            default => false,
        };
        if (! $changes || ($server = $job->server) === null) {
            return;
        }
        if ($job->action === AgentAction::SetMailLimits && $succeeded) {
            $limitsHash = $job->payload['limitsHash'] ?? null;
            self::store($server, is_string($limitsHash) ? $limitsHash : self::UNKNOWN);
        } elseif ($job->action === AgentAction::SetMailLimits || ($job->action === AgentAction::DeleteMailDomain && ! $succeeded)) {
            self::store($server, self::UNKNOWN);
        } elseif ($job->action === AgentAction::SetMailServer && $server->mail_cluster_id === null) {
            // The first mail server of the server has no limits. A mail server that existed
            // keeps its limits, also when the panel set it up again.
            self::store($server, ($job->payload['previous']['status'] ?? null) === null ? null : self::UNKNOWN);
        }
        try {
            app(self::class)->sync($server->fresh());
        } catch (Throwable $e) {
            // A later report of the agent sends the limits.
            Log::warning('mail limits: the panel could not send the limits', ['server' => $server->id, 'error' => $e->getMessage()]);
        }
    }

    /** Records the state of the limits of the mail server: null, a hash or UNKNOWN. */
    private static function store(Server $server, ?string $hash): void
    {
        if ($server->mail_cluster_id !== null) {
            MailCluster::whereKey($server->mail_cluster_id)->update(['mail_limits_hash' => $hash]);
        } else {
            Server::whereKey($server->id)->update(['mail_limits_hash' => $hash]);
        }
    }

    /**
     * Sends the limits to the mail servers of the customers, for example after a change of their
     * plan: one sync for each server, and one for each mail cluster.
     *
     * @param  iterable<string>  $customerIds
     */
    public function syncCustomers(iterable $customerIds): void
    {
        $serverIds = [];
        foreach (array_chunk(collect($customerIds)->unique()->values()->all(), self::CHUNK) as $chunk) {
            foreach (MailDomain::whereIn('customer_id', $chunk)->distinct()->pluck('server_id') as $id) {
                $serverIds[$id] = true;
            }
        }
        $done = [];
        foreach (Server::whereIn('id', array_keys($serverIds))->where('mail_status', 'running')->orderBy('name')->get() as $server) {
            $key = $server->mail_cluster_id ?? $server->id;
            if (isset($done[$key])) {
                continue;
            }
            $done[$key] = true;
            $this->sync($server);
        }
    }

    /**
     * Records the counts of a report of the agent. The panel keeps only the addresses of the
     * mailboxes of the mail domains of the server, or of all the members of its mail cluster: a
     * member also sends the mail of the domains of the other members. It keeps only the current
     * and the previous UTC hour. The counts of an hour only grow, so the panel keeps the larger
     * value of each count: a report after a start of the agent can have only a part of the hour.
     *
     * @param  list<array{address: string, hour: string, sent: int, refusedMailbox: int, refusedDomain: int}>  $senders
     */
    public static function record(Server $server, array $senders, ?Carbon $now = null): void
    {
        $now ??= Carbon::now();
        $current = $now->copy()->utc()->startOfHour();
        $hours = [$current->format('Y-m-d H:i:s') => true, $current->copy()->subHour()->format('Y-m-d H:i:s') => true];
        $rows = [];
        foreach ($senders as $sender) {
            $address = strtolower((string) $sender['address']);
            $hour = Carbon::parse($sender['hour'])->utc()->startOfHour()->format('Y-m-d H:i:s');
            if (! isset($hours[$hour]) || ! str_contains($address, '@')) {
                continue;
            }
            $key = "{$address}|{$hour}";
            $rows[$key] = [
                'address' => $address,
                'hour_at' => $hour,
                'sent' => max((int) $sender['sent'], $rows[$key]['sent'] ?? 0),
                'refused_mailbox' => max((int) $sender['refusedMailbox'], $rows[$key]['refused_mailbox'] ?? 0),
                'refused_domain' => max((int) $sender['refusedDomain'], $rows[$key]['refused_domain'] ?? 0),
            ];
        }
        if ($rows === []) {
            return;
        }
        $mailboxes = self::mailboxAddresses(MailLogs::servers($server)->pluck('id')->all(), array_unique(array_column($rows, 'address')));
        $stamp = $now->copy()->utc()->format('Y-m-d H:i:s');
        $rows = array_values(array_map(fn (array $row) => ['server_id' => $server->id, ...$row, 'created_at' => $stamp, 'updated_at' => $stamp], array_filter($rows, fn (array $row) => isset($mailboxes[$row['address']]))));
        $driver = DB::connection()->getDriverName();
        $mysql = $driver === 'mysql' || $driver === 'mariadb';
        $larger = fn (string $column) => DB::raw(match (true) {
            $mysql => "GREATEST({$column}, VALUES({$column}))",
            $driver === 'sqlite' => "MAX(mail_send_counts.{$column}, excluded.{$column})",
            default => "GREATEST(mail_send_counts.{$column}, excluded.{$column})",
        });
        $update = [
            'refused_domain' => $larger('refused_domain'),
            'refused_mailbox' => $larger('refused_mailbox'),
            'sent' => $larger('sent'),
            'updated_at' => DB::raw($mysql ? 'VALUES(updated_at)' : 'excluded.updated_at'),
        ];
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            DB::table('mail_send_counts')->upsert($chunk, ['server_id', 'address', 'hour_at'], $update);
        }
    }

    /**
     * The addresses of the list that are mailboxes of the mail domains of the servers.
     *
     * @param  list<string>  $serverIds
     * @param  list<string>  $addresses  in lower case
     * @return array<string, true>
     */
    private static function mailboxAddresses(array $serverIds, array $addresses): array
    {
        $found = [];
        foreach (array_chunk($addresses, self::CHUNK) as $chunk) {
            $split = array_map(fn (string $a) => explode('@', $a, 2), $chunk);
            $rows = Mailbox::query()->join('mail_domains', 'mail_domains.id', '=', 'mailboxes.mail_domain_id')
                ->whereIn('mail_domains.server_id', $serverIds)
                ->whereIn('mail_domains.name', array_unique(array_column($split, 1)))
                ->whereIn('mailboxes.local_part', array_unique(array_column($split, 0)))
                ->toBase()->get(['mailboxes.local_part', 'mail_domains.name']);
            foreach ($rows as $row) {
                $found[strtolower($row->local_part.'@'.$row->name)] = true;
            }
        }

        return array_intersect_key($found, array_flip($addresses));
    }

    /**
     * The limit of each mailbox, and the emails that it sent in the current and in the previous
     * UTC hour through all the servers of its mail domain (MailLogs::servers). The refusals are
     * the refusals of the limit of the mailbox. The mailboxes need their domain. A few queries
     * for all the mailboxes.
     *
     * @param  iterable<Mailbox>  $mailboxes
     * @return array<string, array{limitPerHour: int, sentThisHour: int, refusedThisHour: int, sentLastHour: int, refusedLastHour: int}>
     */
    public static function forMailboxes(iterable $mailboxes, ?Carbon $now = null): array
    {
        $mailboxes = collect($mailboxes);
        $limits = self::customerLimits($mailboxes->pluck('customer_id'));
        $sums = self::sums(self::groupServerIds($mailboxes->map(fn (Mailbox $m) => $m->domain?->server_id)), $mailboxes->map(fn (Mailbox $m) => strtolower($m->address()))->all(), $now);
        $use = [];
        foreach ($mailboxes as $mailbox) {
            $use[$mailbox->id] = self::use($limits[$mailbox->customer_id]['mailbox'] ?? 0, $sums[strtolower($mailbox->address())] ?? [], 'refusedMailbox');
        }

        return $use;
    }

    /**
     * The limit of each mail domain, and the emails that all its mailboxes sent in the current
     * and in the previous UTC hour. The refusals are the refusals of the limit of the domain. A
     * few queries for all the domains.
     *
     * @param  iterable<MailDomain>  $domains
     * @return array<string, array{limitPerHour: int, sentThisHour: int, refusedThisHour: int, sentLastHour: int, refusedLastHour: int}>
     */
    public static function forMailDomains(iterable $domains, ?Carbon $now = null): array
    {
        $domains = collect($domains);
        $limits = self::customerLimits($domains->pluck('customer_id'));
        $addresses = self::domainAddresses($domains);
        $sums = self::sums(self::groupServerIds($domains->pluck('server_id')), array_merge(...array_values($addresses)), $now);
        $use = [];
        foreach ($domains as $domain) {
            $use[$domain->id] = self::use($limits[$domain->customer_id]['domain'] ?? 0, self::domainSum($addresses[$domain->id] ?? [], $sums), 'refusedDomain');
        }

        return $use;
    }

    /**
     * The sending limit and the count of the current hour of a mailbox or a mail domain, for the
     * API. 0 is no limit.
     *
     * @param  array{limitPerHour: int, sentThisHour: int}  $use
     * @return array{sentThisHour: int, limitPerHour: int}
     */
    public static function present(array $use): array
    {
        return ['sentThisHour' => $use['sentThisHour'], 'limitPerHour' => $use['limitPerHour']];
    }

    /**
     * @param  array<string, array{sent: int, refusedMailbox: int, refusedDomain: int}>  $hours  "current" and "previous"
     * @param  string  $refused  the refusals of the subject: "refusedMailbox" or "refusedDomain"
     * @return array{limitPerHour: int, sentThisHour: int, refusedThisHour: int, sentLastHour: int, refusedLastHour: int}
     */
    private static function use(int $limit, array $hours, string $refused): array
    {
        return [
            'limitPerHour' => $limit,
            'sentThisHour' => $hours['current']['sent'] ?? 0,
            'refusedThisHour' => $hours['current'][$refused] ?? 0,
            'sentLastHour' => $hours['previous']['sent'] ?? 0,
            'refusedLastHour' => $hours['previous'][$refused] ?? 0,
        ];
    }

    /**
     * The addresses of the mailboxes of each mail domain, in lower case.
     *
     * @param  Collection<int, MailDomain>  $domains
     * @return array<string, list<string>>
     */
    private static function domainAddresses(Collection $domains): array
    {
        $names = $domains->mapWithKeys(fn (MailDomain $d) => [$d->id => strtolower($d->name)])->all();
        $addresses = [];
        foreach (array_chunk(array_keys($names), self::CHUNK) as $chunk) {
            foreach (Mailbox::whereIn('mail_domain_id', $chunk)->toBase()->get(['mail_domain_id', 'local_part']) as $row) {
                $addresses[$row->mail_domain_id][] = strtolower($row->local_part).'@'.$names[$row->mail_domain_id];
            }
        }

        return $addresses;
    }

    /**
     * The sums of the counts of the mailboxes of a mail domain.
     *
     * @param  list<string>  $addresses
     * @param  array<string, array<string, array{sent: int, refusedMailbox: int, refusedDomain: int}>>  $sums
     * @return array<string, array{sent: int, refusedMailbox: int, refusedDomain: int}>
     */
    private static function domainSum(array $addresses, array $sums): array
    {
        $total = [];
        foreach ($addresses as $address) {
            foreach ($sums[$address] ?? [] as $hour => $counts) {
                foreach ($counts as $name => $value) {
                    $total[$hour][$name] = ($total[$hour][$name] ?? 0) + $value;
                }
            }
        }

        return $total;
    }

    /**
     * The servers and all the members of their mail clusters.
     *
     * @param  Collection<int, string|null>  $serverIds
     * @return list<string>
     */
    private static function groupServerIds(Collection $serverIds): array
    {
        $ids = $serverIds->filter()->unique()->values()->all();
        if ($ids === []) {
            return [];
        }
        $clusters = Server::whereIn('id', $ids)->whereNotNull('mail_cluster_id')->distinct()->pluck('mail_cluster_id')->all();
        $members = $clusters === [] ? [] : Server::whereIn('mail_cluster_id', $clusters)->pluck('id')->all();

        return array_values(array_unique([...$ids, ...$members]));
    }

    /**
     * The sums of the counts of the current and the previous UTC hour of each address over the
     * servers. One grouped query for each 1000 addresses. The servers must be the servers of the
     * mail domains of the addresses and the other members of their mail clusters: the panel
     * keeps the counts of an address only from these servers (record).
     *
     * @param  list<string>  $serverIds
     * @param  list<string>  $addresses  in lower case
     * @return array<string, array<string, array{sent: int, refusedMailbox: int, refusedDomain: int}>> address => "current" or "previous" => sums
     */
    private static function sums(array $serverIds, array $addresses, ?Carbon $now): array
    {
        $current = ($now ?? Carbon::now())->copy()->utc()->startOfHour();
        $hours = [$current->format('Y-m-d H:i:s') => 'current', $current->copy()->subHour()->format('Y-m-d H:i:s') => 'previous'];
        $sums = [];
        if ($serverIds === []) {
            return $sums;
        }
        foreach (array_chunk(array_values(array_unique($addresses)), self::CHUNK) as $chunk) {
            $rows = MailSendCount::query()->toBase()
                ->selectRaw('address, hour_at, SUM(sent) AS sent, SUM(refused_mailbox) AS refused_mailbox, SUM(refused_domain) AS refused_domain')
                ->whereIn('server_id', $serverIds)->whereIn('hour_at', array_keys($hours))->whereIn('address', $chunk)
                ->groupBy('address', 'hour_at')->get();
            foreach ($rows as $row) {
                $hour = $hours[Carbon::parse((string) $row->hour_at, 'UTC')->format('Y-m-d H:i:s')] ?? null;
                if ($hour !== null) {
                    $sums[$row->address][$hour] = ['sent' => (int) $row->sent, 'refusedMailbox' => (int) $row->refused_mailbox, 'refusedDomain' => (int) $row->refused_domain];
                }
            }
        }

        return $sums;
    }

    /**
     * Opens, changes or closes the alerts of the sending limits after a mail report of the
     * server. A report checks only the mail domains of the server and their mailboxes, so that
     * each alert has one server, also in a mail cluster. The counts are the sums over the
     * members of the cluster.
     *
     * - An alert opens at 80% of the limit in the current or the previous hour. It is critical
     *   at 100%, or when the limit of its subject refused a recipient in the current hour: the
     *   limit of the mailbox for a mailbox alert, and the limit of the domain for a domain alert.
     * - An open alert shows the larger value of the two hours.
     * - An alert closes when the two hours are below 80% and the limit of its subject refused no
     *   recipient in them, when its mailbox or its domain is removed, or when the limit is 0 now.
     * - The users get the email of a mailbox alert only when the domain of the mailbox has no
     *   open alert. The email of the domain alert is for all its mailboxes.
     */
    public function checkAlerts(Server $server, ?Carbon $now = null): void
    {
        $now ??= Carbon::now();
        $domains = $server->mailDomains()->get(['id', 'name', 'customer_id', 'server_id'])->keyBy('id');
        $limits = self::customerLimits($domains->pluck('customer_id'));
        $limitOf = fn (?string $customerId, string $kind) => $limits[$customerId ?? ''][$kind] ?? 0;
        $domains = $domains->filter(fn (MailDomain $d) => $limitOf($d->customer_id, 'mailbox') > 0 || $limitOf($d->customer_id, 'domain') > 0);
        $open = UsageAlert::whereNull('resolved_at')->where('server_id', $server->id)->where('resource', self::RESOURCE)
            ->whereIn('subject_type', [UsageAlert::MAIL_DOMAIN, UsageAlert::MAILBOX])->get()
            ->keyBy(fn (UsageAlert $a) => "{$a->subject_type}|{$a->subject_id}");
        $seen = [];
        if ($domains->isNotEmpty()) {
            $mailboxes = collect();
            foreach (array_chunk($domains->keys()->all(), self::CHUNK) as $chunk) {
                $mailboxes = $mailboxes->concat(Mailbox::whereIn('mail_domain_id', $chunk)->get(['id', 'customer_id', 'mail_domain_id', 'local_part']));
            }
            $addresses = [];
            foreach ($mailboxes as $mailbox) {
                $mailbox->setRelation('domain', $domains->get($mailbox->mail_domain_id));
                $addresses[$mailbox->mail_domain_id][$mailbox->id] = strtolower($mailbox->address());
            }
            $sums = self::sums(MailLogs::servers($server)->pluck('id')->all(), array_merge(...array_values(array_map('array_values', $addresses))), $now);
            $domainAlerts = [];
            foreach ($domains as $id => $domain) {
                $key = UsageAlert::MAIL_DOMAIN."|{$id}";
                $seen[$key] = true;
                $use = self::use($limitOf($domain->customer_id, 'domain'), self::domainSum(array_values($addresses[$id] ?? []), $sums), 'refusedDomain');
                $alert = $this->check($server, UsageAlert::MAIL_DOMAIN, $id, $domain->customer_id, $use, $open->get($key), $now, true);
                if ($alert?->isOpen()) {
                    $domainAlerts[$id] = true;
                }
            }
            foreach ($mailboxes as $mailbox) {
                $key = UsageAlert::MAILBOX."|{$mailbox->id}";
                $seen[$key] = true;
                // The mail server applies the limit of the customer of the domain.
                $use = self::use($limitOf($mailbox->domain->customer_id, 'mailbox'), $sums[$addresses[$mailbox->mail_domain_id][$mailbox->id]] ?? [], 'refusedMailbox');
                $this->check($server, UsageAlert::MAILBOX, $mailbox->id, $mailbox->customer_id, $use, $open->get($key), $now, ! isset($domainAlerts[$mailbox->mail_domain_id]));
            }
        }
        // The alert of a mailbox or a domain that was removed, that moved to a different server,
        // or that has no limit now.
        foreach ($open as $key => $alert) {
            if (! isset($seen[$key])) {
                $this->usage->resolve($alert, $now);
            }
        }
    }

    /**
     * Opens, changes or closes the alert of one mailbox or mail domain. Gives the alert, or null
     * when it has none.
     *
     * @param  array{limitPerHour: int, sentThisHour: int, refusedThisHour: int, sentLastHour: int, refusedLastHour: int}  $use
     */
    private function check(Server $server, string $type, string $id, ?string $customerId, array $use, ?UsageAlert $alert, Carbon $now, bool $notify): ?UsageAlert
    {
        $limit = $use['limitPerHour'];
        $used = max($use['sentThisHour'], $use['sentLastHour']);
        $percent = $limit > 0 ? round($used / $limit * 100, 1) : 0.0;
        $refused = $use['refusedThisHour'] > 0;
        // The alert opens in the current hour or the previous hour, and stays open until the two
        // hours are below the threshold with no refused recipient.
        $opens = $limit > 0 && ($percent >= self::WARNING_PERCENT || $refused);
        $stays = $opens || ($limit > 0 && $use['refusedLastHour'] > 0);
        if ($alert && ! $stays) {
            $this->usage->resolve($alert, $now);

            return $alert;
        }
        if (! $alert && ! $opens) {
            return null;
        }
        $level = $percent >= 100 || $refused ? UsageAlert::CRITICAL : UsageAlert::WARNING;
        if (! $alert) {
            $alert = UsageAlert::create([
                'subject_type' => $type, 'subject_id' => $id, 'customer_id' => $customerId, 'server_id' => $server->id,
                'resource' => self::RESOURCE, 'level' => $level, 'used' => $used, 'limit' => $limit, 'percent' => $percent, 'opened_at' => $now,
            ]);
            $this->usage->raised($alert, true, $notify);

            return $alert;
        }
        $escalated = $level === UsageAlert::CRITICAL && $alert->level !== UsageAlert::CRITICAL;
        $alert->update(['used' => $used, 'limit' => $limit, 'percent' => $percent, 'level' => $level]);
        if ($escalated) {
            $this->usage->raised($alert, false, $notify);
        }

        return $alert;
    }
}
