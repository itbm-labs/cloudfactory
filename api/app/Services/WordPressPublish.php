<?php

namespace App\Services;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\WebsiteStatus;
use App\Http\Resources\JobResource;
use App\Models\AgentJob;
use App\Models\Website;
use App\Models\WordPressSite;
use App\Validation\Input;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * FR-205: the publish of a staging copy to its live site. The agent saves a restore point of the
 * live site, then the files of the copy, its uploads and its database replace the files and the
 * database of the live site. wp-config.php of the live site stays. The agent replaces the
 * addresses of the copy with the address of the live site, and checks the live site. When a
 * step after the restore point fails, the agent puts back the restore point. The owner can roll
 * back the publish with the restore point, as after an update.
 *
 * Only a WordPress site can go to its live site: the agent knows its configuration file, and
 * keeps the database connection of the live site.
 */
final class WordPressPublish
{
    /** The agent feature of an agent that publishes a staging copy. */
    public const FEATURE = 'wordpress-publish';

    /** The start of the agent error when an earlier try changed the live site and the agent could not put back the restore point. */
    private const EARLIER_TRY = 'an earlier try of the publish changed the live site';

    /**
     * Refuses a publish that cannot start: the copy and the live site must run on one server,
     * with WordPress ready, and with no job that reads or changes them.
     *
     * @throws ValidationException
     */
    public static function check(Website $copy, Website $live, WordPressSite $copySite, WordPressSite $liveSite, bool $database): void
    {
        if ($copy->server_id !== $live->server_id) {
            throw ValidationException::withMessages(['website' => "The staging copy is on a different server than {$live->name}. Move the copy to the server of the live site first."]);
        }
        if ($copy->customer_id !== $live->customer_id) {
            throw ValidationException::withMessages(['website' => "The staging copy and {$live->name} are websites of different customers."]);
        }
        if ($copy->copy_pending || $copy->status === WebsiteStatus::Starting) {
            throw ValidationException::withMessages(['website' => 'The staging copy is not ready. Wait until it runs.']);
        }
        if (! $live->server->hasAgentFeature(self::FEATURE)) {
            throw ValidationException::withMessages(['website' => "The agent on the server {$live->server->name} cannot publish a staging copy. Update the agent of the server, then try again."]);
        }
        if ($database && (WordPress::databaseRef($copySite) === [] || WordPress::databaseRef($liveSite) === [])) {
            throw ValidationException::withMessages(['database' => 'The panel can publish the database only when the staging copy and the live site each have a MariaDB database on their server. Publish only the files.']);
        }
        foreach ([[$copy, 'the staging copy'], [$live, $live->name]] as [$website, $name]) {
            self::refuseBusy($website, $name);
        }
    }

    /**
     * Refuses a website with a job that reads or changes its files or its database.
     *
     * @throws ValidationException
     */
    private static function refuseBusy(Website $website, string $name): void
    {
        $wordpressJob = AgentJob::where('website_id', $website->id)->whereIn('state', [JobState::Queued->value, JobState::Running->value])
            ->whereIn('action', array_map(fn (AgentAction $a) => $a->value, WordPress::ACTIONS))->exists();
        if ($wordpressJob || self::running($website)) {
            throw ValidationException::withMessages(['website' => "WordPress has a job on {$name} now. Wait until it is complete."]);
        }
        if (WebsiteCopy::copyingFrom($website)) {
            throw ValidationException::withMessages(['website' => "The panel makes a staging copy or a clone of {$name} now. Wait until it is complete."]);
        }
        $restore = AgentJob::where('website_id', $website->id)->where('action', AgentAction::Restore->value)
            ->whereIn('state', [JobState::Queued->value, JobState::Running->value])->exists();
        if ($restore) {
            throw ValidationException::withMessages(['website' => "A restore of {$name} is in progress. Wait until it is complete."]);
        }
        if (WebsiteRemoval::running($website)) {
            throw ValidationException::withMessages(['website' => "The panel removes {$name} now."]);
        }
    }

    /**
     * Sends the publish job. The job is a job of the live site. The caller runs this in a
     * transaction, after the checks.
     */
    public static function start(Website $copy, Website $live, WordPressSite $copySite, WordPressSite $liveSite, bool $files, bool $uploads, bool $database): AgentJob
    {
        $from = array_filter([$copySite->site_url, "https://{$copy->name}"],
            fn (?string $url) => is_string($url) && preg_match('~^https?://([^/:?#]+)(/[^?#]*)?$~i', $url, $m) === 1 && Input::valid('domain', Str::lower($m[1])));
        $parts = array_filter(['files' => $files, 'uploads' => $files && $uploads, 'database' => $database]);

        return app(JobDispatcher::class)->dispatch($live->server, AgentAction::PublishStagingCopy, [
            'websiteId' => $live->id,
            'copyId' => $copy->id,
            'copyName' => $copy->name,
            'files' => $files,
            'uploads' => $files && $uploads,
            // The restore point has the database of the live site, also when only the files go.
            ...WordPress::databaseRef($liveSite),
            ...($database ? ['copyDatabase' => WordPress::databaseRef($copySite)['database']] : []),
            'url' => "https://{$live->name}",
            'fromUrls' => array_values(array_unique($from)),
            'healthCheck' => WordPress::HEALTH_CHECK,
        ], "Publish {$copy->name} to {$live->name}: ".implode(', ', array_keys($parts)), $live);
    }

    /**
     * Is a publish in progress from or to the website? The publish reads the files and the
     * database of the staging copy, and changes the live site.
     */
    public static function running(Website $website): bool
    {
        return self::job($website) !== null;
    }

    /** The open publish job from or to the website, if it has one. */
    public static function job(Website $website): ?AgentJob
    {
        return AgentJob::whereIn('website_id', array_filter([$website->id, $website->staging_of]))
            ->where('action', AgentAction::PublishStagingCopy->value)
            ->whereIn('state', [JobState::Queued->value, JobState::Running->value])->latest()->get()
            ->first(fn (AgentJob $job) => $job->website_id === $website->id || ($job->payload['copyId'] ?? null) === $website->id);
    }

    /**
     * Tells if a publish that failed changed the live site. Step 3 changes the live site. When
     * the agent runs the job again after a restart, it starts at step 0 and first puts back the
     * restore point of the earlier try. The agent error tells if that put-back failed.
     */
    public static function changedLive(AgentJob $job): bool
    {
        return $job->step >= 3 || str_contains((string) $job->error, self::EARLIER_TRY);
    }

    /**
     * The panel applies the result of a publish to the WordPress site of the live site. The
     * agent saves the restore point in step 2. A later step that fails puts it back.
     *
     * @param  array<string, mixed>  $result
     */
    public static function finished(AgentJob $job, ?WordPressSite $site, bool $succeeded, array $result): void
    {
        if (! $site) {
            return;
        }
        $p = $job->payload ?? [];
        $name = (string) ($p['copyName'] ?? 'the staging copy');
        $changed = ! $succeeded && self::changedLive($job);
        $restorePoint = $succeeded || $changed || $job->step >= 2 ? [
            'at' => $job->started_at?->toIso8601String() ?? now()->toIso8601String(),
            'version' => $succeeded ? ($result['before']['version'] ?? $site->version) : $site->version,
            'database' => isset($p['database']),
            'publishedFrom' => $name,
        ] : $site->restore_point;
        if ($succeeded) {
            WordPress::apply($site, $result['wordpress'] ?? [], ['restore_point' => $restorePoint, 'error' => null]);

            return;
        }
        // A failure before step 3 does not change the live site.
        $changes = ['restore_point' => $restorePoint];
        if ($changed) {
            $changes['error'] = "The panel did not publish {$name}: ".JobResource::publicError($job);
        }
        $site->update($changes);
    }
}
