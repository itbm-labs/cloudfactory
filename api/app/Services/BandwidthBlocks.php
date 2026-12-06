<?php

namespace App\Services;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\WebsiteStatus;
use App\Models\AgentJob;
use App\Models\Website;
use App\Services\Notifications\Notifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The bandwidth block (docs/plans.md). When the traffic of a website in the current calendar
 * month (UTC) reaches its bandwidth limit, the edge proxy answers each request for the domains
 * of the website with status 503 and a page that says that the website is not available. The
 * page has the brand of the customer (EdgePages::bandwidthPage): the job has it in the edge
 * settings of the website (WebsiteEdge::forJob). The container of the website keeps running:
 * SFTP, the cron jobs, the terminal, the deploys and the panel still work. A stopped website
 * shows the page of a stopped website.
 *
 * The block ends when a new month starts (the first report of the agent in the new month), or
 * when the limit becomes 0 or larger than the traffic. "bandwidth_blocked" is the state that the
 * panel sent to the agent (SetBandwidthBlock). The agent keeps it, also after a restart. When
 * the job fails, the panel goes back to the state of the agent (failed), and a later report
 * sends the state again (sync).
 *
 * Each block and each end of a block has an audit entry and an email to the users of the
 * customer, of its reseller and to the administrators (website.bandwidth_blocked and
 * website.bandwidth_unblocked). A job that the panel sends again after a failed job has no new
 * audit entry and no new email.
 */
final class BandwidthBlocks
{
    /**
     * The time in minutes after a failed job before the panel sends the state again. The time
     * doubles with each failed job, up to one day.
     */
    public const RETRY_MINUTES = 15;

    public function __construct(private JobDispatcher $jobs, private Notifier $notifier) {}

    /** True when the traffic of the website in the month of $now reached its bandwidth limit. */
    public static function exceeded(Website $website, ?Carbon $now = null): bool
    {
        $limit = self::limit($website);

        return $limit > 0 && $website->bandwidth_month === self::month($now) && (int) $website->bandwidth_bytes >= $limit;
    }

    /** The start of the next month (UTC). A block of the month of $now ends then. */
    public static function endsAt(?Carbon $now = null): Carbon
    {
        return ($now ?? Carbon::now())->copy()->utc()->startOfMonth()->addMonth();
    }

    /**
     * Blocks or unblocks the website when its traffic and its limit need a different state.
     * A website that moves gets its state when the move ends (moved). $newMonth is true for
     * the first report of a new month. Gives the job, or null when the state does not change.
     *
     * After a failed job, the panel waits before it sends the same state again (RETRY_MINUTES).
     */
    public function sync(Website $website, ?Carbon $now = null, bool $newMonth = false): ?AgentJob
    {
        if ($website->status === WebsiteStatus::Moving) {
            return null;
        }
        $now ??= Carbon::now();
        $blocked = self::exceeded($website, $now);
        if ($blocked === (bool) $website->bandwidth_blocked) {
            return null;
        }
        $failures = self::failures($website, $blocked, $now);
        if ($failures->isNotEmpty()) {
            $wait = min(self::RETRY_MINUTES * 2 ** ($failures->count() - 1), 24 * 60);
            if ($failures->first()->finished_at?->gt($now->copy()->subMinutes($wait))) {
                return null;
            }
        }
        if (! $this->change($website, $blocked, $now, $newMonth, notify: $failures->isEmpty())) {
            return null;
        }

        return $this->send($website, $blocked);
    }

    /**
     * A SetBandwidthBlock job failed: the agent did not get the state of the job. The panel
     * goes back to the state of the agent, with no audit entry and no email, and a later report
     * sends the state again (sync). A job to the server that the website left, or a job that a
     * newer job replaced, changes nothing. True when the state changed.
     */
    public static function failed(AgentJob $job, Website $website): bool
    {
        $blocked = (bool) ($job->payload['blocked'] ?? false);
        if ($job->server_id !== $website->server_id || AgentJob::where('website_id', $website->id)->where('action', AgentAction::SetBandwidthBlock->value)->where('id', '>', $job->id)->exists()) {
            return false;
        }

        return Website::whereKey($website->id)->where('bandwidth_blocked', $blocked)->update(['bandwidth_blocked' => ! $blocked]) > 0;
    }

    /**
     * The jobs of this month that failed to give the state $blocked to the server of the
     * website, one after the other, the newest first.
     *
     * @return Collection<int, AgentJob>
     */
    private static function failures(Website $website, bool $blocked, Carbon $now): Collection
    {
        return AgentJob::where('website_id', $website->id)->where('server_id', $website->server_id)
            ->where('action', AgentAction::SetBandwidthBlock->value)->where('created_at', '>=', $now->copy()->utc()->startOfMonth())
            ->orderByDesc('id')->limit(8)->get()
            ->takeWhile(fn (AgentJob $job) => $job->state === JobState::Failed && (bool) ($job->payload['blocked'] ?? false) === $blocked)
            ->values();
    }

    /**
     * The website operates on a different server now. The new server got the state of the block
     * at the start of the move ($received, in ReceiveWebsite), so that a blocked website is never
     * open on it. The state can change while the website moves, for example at the start of a
     * new month. The new server gets the current state when the website is blocked, with the page
     * of the brand, and when the block ended while the website moved.
     */
    public function moved(Website $website, bool $received = false, ?Carbon $now = null): ?AgentJob
    {
        $blocked = self::exceeded($website, $now);
        if ($blocked !== (bool) $website->bandwidth_blocked) {
            $this->change($website, $blocked, $now);
        }

        return $blocked || $received ? $this->send($website, $blocked) : null;
    }

    private function send(Website $website, bool $blocked): AgentJob
    {
        return $this->jobs->dispatch($website->server, AgentAction::SetBandwidthBlock, [
            'websiteId' => $website->id,
            'unixUser' => $website->unix_user,
            'blocked' => $blocked,
        ], $blocked ? "Block the web traffic of {$website->name} (bandwidth limit)" : "Unblock the web traffic of {$website->name}", $website);
    }

    /**
     * Records the new state, with an audit entry and an email when $notify is true. False when a
     * different process changed the state first: then that process sends the job.
     */
    private function change(Website $website, bool $blocked, ?Carbon $now, bool $newMonth = false, bool $notify = true): bool
    {
        if (Website::whereKey($website->id)->where('bandwidth_blocked', ! $blocked)->update(['bandwidth_blocked' => $blocked]) === 0) {
            return false;
        }
        $website->bandwidth_blocked = $blocked;
        $website->syncOriginalAttribute('bandwidth_blocked');
        if (! $notify) {
            return true;
        }

        $used = (int) ($website->bandwidth_month === self::month($now) ? $website->bandwidth_bytes : 0);
        $limit = self::limit($website);
        $amount = UsageRecorder::bytes($used).' of '.($limit > 0 ? UsageRecorder::bytes($limit) : 'no limit').' this month';
        $reason = match (true) {
            $blocked => '',
            $limit <= 0 => 'The website has no bandwidth limit now.',
            $newMonth || $website->bandwidth_month !== self::month($now) || self::blockedBefore($website, $now) => 'A new month started.',
            default => 'The bandwidth limit is larger than the traffic of this month now.',
        };
        Audit::system($blocked ? 'Blocked website traffic' : 'Unblocked website traffic', $blocked ? "{$website->name}: {$amount}" : "{$website->name}: {$reason}", $website->customer_id);

        try {
            $this->notifier->bandwidthBlock($website, $blocked, $blocked ? [
                'month' => ($now ?? Carbon::now())->copy()->utc()->format('F Y'),
                'used' => UsageRecorder::bytes($used),
                'limit' => UsageRecorder::bytes($limit),
                'until' => self::endsAt($now)->format('j F Y'),
            ] : ['reason' => $reason], 'bandwidth:'.$website->id.':'.($blocked ? 'blocked' : 'unblocked').':'.($now ?? Carbon::now())->format('YmdHis'));
        } catch (Throwable $e) {
            // A failed email does not stop the block.
            Log::warning('bandwidth block: the notification failed', ['website' => $website->id, 'error' => $e->getMessage()]);
        }

        return true;
    }

    /**
     * True when the panel blocked the website in a month before the month of $now. The traffic
     * of that month blocked the website, so the block ends because a new month started. The
     * first report of the new month does not end the block of a website that moves: the block
     * ends at the end of the move (moved and sync), with no flag of the new month.
     */
    private static function blockedBefore(Website $website, ?Carbon $now): bool
    {
        $job = AgentJob::where('website_id', $website->id)->where('action', AgentAction::SetBandwidthBlock->value)
            ->orderByDesc('id')->cursor()->first(fn (AgentJob $job) => (bool) ($job->payload['blocked'] ?? false));

        return $job?->created_at !== null && $job->created_at->copy()->utc()->format('Y-m') < self::month($now);
    }

    private static function limit(Website $website): int
    {
        return (int) ($website->limits['bandwidthBytes'] ?? 0);
    }

    private static function month(?Carbon $now): string
    {
        return ($now ?? Carbon::now())->copy()->utc()->format('Y-m');
    }
}
