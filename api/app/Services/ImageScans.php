<?php

namespace App\Services;

use App\Enums\AgentAction;
use App\Enums\WebsiteStatus;
use App\Http\Resources\JobResource;
use App\Models\AgentJob;
use App\Models\Image;
use App\Models\ImageScan;
use App\Models\Release;
use App\Models\Server;
use App\Models\Setting;
use App\Models\Website;
use App\Services\Deploys\ImageBuilds;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * The vulnerability scans of the images (docs/image-scans.md). The agent scans an image with
 * Grype, as the Unix user of a website that runs the image, in the gVisor sandbox with no
 * network. A scan changes no image and no website.
 *
 * The panel scans the images that the official images do not include: the custom images of
 * the administrators, the container images of the customers, and the images that the deploys
 * build from a Dockerfile. It scans each version that a website runs one time, and again after
 * RESCAN_DAYS, because the database gets new vulnerabilities each day.
 */
final class ImageScans
{
    /** The key of the settings (Setting). */
    public const SETTING = 'image_scans';

    /** The severities of Grype, from the most severe (actions.imageScanSeverities). */
    public const SEVERITIES = ['critical', 'high', 'medium', 'low', 'negligible', 'unknown'];

    /** The largest number of vulnerabilities in the result of a scan (actions.maxImageScanFindings). */
    public const MAX_FINDINGS = 500;

    /** The schedule scans a version again after this number of days. */
    public const RESCAN_DAYS = 7;

    /** The schedule starts a failed scan again after this number of hours. */
    public const RETRY_HOURS = 24;

    /** The largest number of scans that wait or run on one server. */
    public const PER_SERVER = 3;

    /** The panel removes the scan of a version that no website runs after this number of days. */
    public const KEEP_DAYS = 30;

    /** The states of a website in which a scan can start: the website has its image. */
    private const SCANNABLE = [WebsiteStatus::Running, WebsiteStatus::Stopped];

    public function __construct(private JobDispatcher $jobs) {}

    /** True when the panel scans the images. An administrator can turn the scans off. */
    public static function enabled(): bool
    {
        return (bool) (((array) Setting::get(self::SETTING, []))['enabled'] ?? true);
    }

    /**
     * The version of the image that a website runs, for a scan: the image that a deploy built,
     * or the digest of a custom image. Null when the panel does not scan the image of the
     * website: an official image, an image of a pack, or an image with no known digest.
     *
     * @return array{image_id: ?string, release_id: ?string, digest: string, customer_id: ?string, image: string, imageDigest: string}|null
     */
    public static function subject(Website $website): ?array
    {
        $built = $website->built_image;
        if (is_array($built) && is_string($built['release'] ?? null)) {
            $release = Release::where('website_id', $website->id)->whereKey($built['release'])->first();

            return $release ? self::releaseSubject($website, $release) : null;
        }
        $image = $website->image;
        if (! $image?->custom) {
            return null;
        }
        $digest = (string) ContainerImages::pinned($website, 'digest', $image->digest);
        if (! preg_match('/^sha256:[0-9a-f]{64}$/', $digest)) {
            return null;
        }

        return [
            'image_id' => $image->id,
            'release_id' => null,
            'digest' => $digest,
            // Only the administrators see the scans of their images.
            'customer_id' => $image->customer_id,
            'image' => $image->reference.':'.$website->currentTag(),
            'imageDigest' => $digest,
        ];
    }

    /**
     * The image that a deploy built for a release of a website, for a scan, or null when the
     * release has no built image on the server.
     *
     * @return array{image_id: null, release_id: string, digest: string, customer_id: string, image: string, imageDigest: string}|null
     */
    public static function releaseSubject(Website $website, Release $release): ?array
    {
        $id = $release->built_image['id'] ?? null;
        if ($release->state !== Release::READY || ! is_string($id) || $id === '' || strlen($id) > 80) {
            return null;
        }

        return [
            'image_id' => null,
            'release_id' => $release->id,
            'digest' => $id,
            'customer_id' => $website->customer_id,
            'image' => ImageBuilds::reference($release->id),
            'imageDigest' => '',
        ];
    }

    /** The record of the scans of a version, or null when the version has no scan. */
    public static function find(array $subject): ?ImageScan
    {
        return self::query($subject)->first();
    }

    /**
     * The record of the scans of the current version of an image, or null. A list gives the
     * records of all its images from ofImages, so that it does not read each record.
     *
     * @param  array<string, ImageScan>|null  $scans
     */
    public static function ofImage(Image $image, ?array $scans = null): ?ImageScan
    {
        if (! $image->custom || ! $image->digest) {
            return null;
        }

        return $scans === null
            ? ImageScan::where('image_id', $image->id)->where('digest', $image->digest)->first()
            : $scans[$image->id.'@'.$image->digest] ?? null;
    }

    /**
     * The records of the scans of a list of images, in one query, for ofImage.
     *
     * @param  iterable<Image>  $images
     * @return array<string, ImageScan>
     */
    public static function ofImages(iterable $images): array
    {
        $ids = collect($images)->filter(fn (Image $i) => $i->custom && $i->digest)->pluck('id')->all();

        return $ids === [] ? [] : ImageScan::whereIn('image_id', $ids)->get()->keyBy(fn (ImageScan $s) => $s->image_id.'@'.$s->digest)->all();
    }

    /** @param  array{image_id: ?string, release_id: ?string, digest: string}  $subject */
    private static function query(array $subject)
    {
        return $subject['release_id'] !== null
            ? ImageScan::where('release_id', $subject['release_id'])
            : ImageScan::where('image_id', $subject['image_id'])->where('digest', $subject['digest']);
    }

    /**
     * A website that runs the current version of an image, for a scan now: the oldest website
     * that is running or stopped, on a server that answers, or null.
     */
    public static function websiteFor(Image $image): ?Website
    {
        return Website::with(['server', 'customer', 'image'])->where('image_id', $image->id)->whereNull('built_image')
            ->whereIn('status', array_map(fn (WebsiteStatus $s) => $s->value, self::SCANNABLE))
            ->orderBy('created_at')->orderBy('id')->get()
            ->first(fn (Website $w) => self::serverUp($w) && self::scannable($w) && (self::subject($w)['digest'] ?? null) === $image->digest);
    }

    public static function scannable(Website $website): bool
    {
        return in_array($website->status, self::SCANNABLE, true) && ! ($website->customer?->isSuspended() ?? false);
    }

    /** True when the server of the website answers. A job for a server that is down waits. */
    public static function serverUp(Website $website): bool
    {
        return $website->server !== null && ! in_array($website->server->state, Server::DOWN, true);
    }

    /** The number of scans that wait or run on a server. */
    public static function openOn(string $serverId): int
    {
        return AgentJob::where('server_id', $serverId)->where('action', AgentAction::ScanImage->value)->whereNull('finished_at')->count();
    }

    /**
     * Starts a scan of a version that the website runs. The record of the scan is first, so that
     * the result of the job always finds it. A failed scan keeps the result of the scan before it.
     *
     * @param  array{image_id: ?string, release_id: ?string, digest: string, customer_id: ?string, image: string, imageDigest: string}  $subject
     * @return array{ImageScan, AgentJob}
     */
    public function start(Website $website, array $subject, string $trigger): array
    {
        $values = [
            'customer_id' => $subject['customer_id'],
            'website_id' => $website->id,
            'agent_job_id' => null,
            'trigger' => $trigger,
            'state' => ImageScan::RUNNING,
            'started_at' => now(),
        ];
        $scan = self::find($subject);
        if ($scan === null) {
            try {
                $scan = ImageScan::create(['image_id' => $subject['image_id'], 'release_id' => $subject['release_id'], 'digest' => $subject['digest']] + $values);
            } catch (UniqueConstraintViolationException) {
                // A different request made the record at the same time.
                $scan = self::find($subject) ?? throw new RuntimeException('The panel cannot find the record of the image scan.');
            }
        }
        $scan->fill($values)->save();
        $job = $this->jobs->dispatch($website->server, AgentAction::ScanImage, [
            'websiteId' => $website->id,
            'unixUser' => $website->unix_user,
            'image' => $subject['image'],
            'imageDigest' => $subject['imageDigest'],
            'imageScanId' => $scan->id,
        ], 'Scan image for vulnerabilities', $website);
        // With the queue "sync" (the demonstration), the job is complete already.
        ImageScan::whereKey($scan->id)->whereNull('agent_job_id')->update(['agent_job_id' => $job->id]);

        return [$scan->refresh(), $job];
    }

    /**
     * True when the schedule must scan the version: it has no scan, its last scan is older than
     * RESCAN_DAYS, its last scan failed more than RETRY_HOURS ago, or its scan did not end (the
     * job is gone).
     */
    public static function due(?ImageScan $scan, Carbon $now): bool
    {
        if ($scan === null) {
            return true;
        }

        return match ($scan->state) {
            ImageScan::DONE => $scan->scanned_at === null || $scan->scanned_at->lte($now->copy()->subDays(self::RESCAN_DAYS)),
            ImageScan::FAILED => $scan->updated_at->lte($now->copy()->subHours(self::RETRY_HOURS)),
            default => $scan->updated_at->lte($now->copy()->subHour()) && ! self::jobOpen($scan),
        };
    }

    /** True when the job of a running scan waits or runs. */
    public static function jobOpen(ImageScan $scan): bool
    {
        return $scan->agent_job_id !== null && AgentJob::whereKey($scan->agent_job_id)->whereNull('finished_at')->exists();
    }

    /**
     * The scheduled scans (the command cloudfactory:image-scans): a scan of each version that a
     * website runs and that is due. A version that more websites run gets one scan. A server gets
     * no more than PER_SERVER scans at a time. A server that is down gets no scan: a different
     * website that runs the same version can get it.
     */
    public function scheduled(Carbon $now): int
    {
        $count = 0;
        $seen = [];
        $open = AgentJob::where('action', AgentAction::ScanImage->value)->whereNull('finished_at')
            ->selectRaw('server_id, count(*) as open')->groupBy('server_id')->pluck('open', 'server_id')->all();
        Website::with(['server', 'customer', 'image'])->whereIn('status', array_map(fn (WebsiteStatus $s) => $s->value, self::SCANNABLE))
            ->where(fn ($q) => $q->whereNotNull('built_image')->orWhereHas('image', fn ($i) => $i->where('custom', true)))
            ->orderBy('created_at')->orderBy('id')
            ->each(function (Website $website) use ($now, &$count, &$seen, &$open) {
                $subject = self::scannable($website) && self::serverUp($website) ? self::subject($website) : null;
                if ($subject === null) {
                    return;
                }
                $key = $subject['release_id'] ?? $subject['image_id'].'@'.$subject['digest'];
                if (isset($seen[$key]) || ($open[$website->server_id] ?? 0) >= self::PER_SERVER) {
                    return;
                }
                $seen[$key] = true;
                if (! self::due(self::find($subject), $now)) {
                    return;
                }
                try {
                    $this->start($website, $subject, ImageScan::SCHEDULED);
                } catch (Throwable $e) {
                    // One scan that cannot start does not stop the other scans.
                    report($e);

                    return;
                }
                $open[$website->server_id] = ($open[$website->server_id] ?? 0) + 1;
                $count++;
            });

        return $count;
    }

    /**
     * Removes the scans of the versions that no website runs, KEEP_DAYS after the last change.
     * The scan of a release goes with the release.
     */
    public static function prune(Carbon $now): int
    {
        $inUse = [];
        Website::with('image')->where(fn ($q) => $q->whereNotNull('built_image')->orWhereHas('image', fn ($i) => $i->where('custom', true)))
            ->each(function (Website $website) use (&$inUse) {
                $subject = self::subject($website);
                if ($subject !== null && $subject['image_id'] !== null) {
                    $inUse[$subject['image_id'].'@'.$subject['digest']] = true;
                }
            });
        $removed = 0;
        ImageScan::whereNull('release_id')->where('state', '!=', ImageScan::RUNNING)->where('updated_at', '<', $now->copy()->subDays(self::KEEP_DAYS))
            ->each(function (ImageScan $scan) use ($inUse, &$removed) {
                if (! isset($inUse[$scan->image_id.'@'.$scan->digest])) {
                    $scan->delete();
                    $removed++;
                }
            });

        return $removed;
    }

    /**
     * The agent completed a scan job. The result has the counts of each severity and the most
     * severe vulnerabilities. A failed scan keeps the result of the scan before it.
     *
     * @param  array<string, mixed>  $result
     */
    public static function jobFinished(AgentJob $job, bool $succeeded, array $result): void
    {
        if ($job->action !== AgentAction::ScanImage) {
            return;
        }
        $scan = ImageScan::whereKey($job->payload['imageScanId'] ?? '')->where('website_id', $job->website_id)
            ->where('state', ImageScan::RUNNING)
            ->where(fn ($q) => $q->whereNull('agent_job_id')->orWhere('agent_job_id', $job->id))
            ->first();
        if (! $scan) {
            return;
        }
        if (! $succeeded) {
            // The error for a person who is not an administrator, for when the job is gone.
            $scan->update(['state' => ImageScan::FAILED, 'agent_job_id' => $job->id, 'error' => JobResource::publicError($job)]);

            return;
        }
        $scan->update([...self::columns($result), 'agent_job_id' => $job->id, 'scanned_at' => now()]);
    }

    /**
     * The columns of a complete scan from the result of the agent (actions.ScanImage).
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    public static function columns(array $result): array
    {
        $findings = self::findings($result['findings'] ?? null);
        $counts = [];
        foreach (self::SEVERITIES as $severity) {
            $counts[$severity] = self::count($result['counts'][$severity] ?? 0);
        }
        $total = max(array_sum($counts), self::count($result['total'] ?? 0), count($findings));
        $built = is_string($result['databaseBuilt'] ?? null) ? strtotime($result['databaseBuilt']) : false;

        return [
            'state' => ImageScan::DONE,
            'counts' => $counts,
            'total' => $total,
            'fixable' => min($total, self::count($result['fixable'] ?? 0)),
            'exploited' => min($total, self::count($result['exploited'] ?? 0)),
            'findings' => $findings,
            'truncated' => (bool) ($result['truncated'] ?? false) || $total > count($findings),
            'distro' => self::text($result['distro'] ?? null, 100),
            'scanner' => self::text($result['scanner'] ?? null, 60),
            'database_built_at' => $built !== false ? Carbon::createFromTimestamp($built) : null,
            'error' => null,
        ];
    }

    /**
     * The vulnerabilities of the result of the agent, in the order of the agent: the most
     * severe first.
     *
     * @return list<array<string, mixed>>
     */
    private static function findings(mixed $list): array
    {
        $out = [];
        foreach (is_array($list) ? $list : [] as $f) {
            if (! is_array($f) || ! is_string($f['id'] ?? null) || ! preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$/', $f['id'])) {
                continue;
            }
            $severity = is_string($f['severity'] ?? null) ? strtolower($f['severity']) : '';
            $url = is_string($f['url'] ?? null) && str_starts_with($f['url'], 'https://') && strlen($f['url']) <= 500 ? $f['url'] : null;
            $out[] = [
                'id' => $f['id'],
                'severity' => in_array($severity, self::SEVERITIES, true) ? $severity : 'unknown',
                'package' => self::text($f['package'] ?? null, 200) ?? '',
                'version' => self::text($f['version'] ?? null, 100) ?? '',
                'type' => self::text($f['type'] ?? null, 40) ?? '',
                'fixedIn' => self::text($f['fixedIn'] ?? null, 200),
                'path' => self::text($f['path'] ?? null, 500),
                'exploited' => ($f['exploited'] ?? false) === true,
                'url' => $url,
                'title' => self::text($f['title'] ?? null, 300),
            ];
            if (count($out) >= self::MAX_FINDINGS) {
                break;
            }
        }

        return $out;
    }

    /** A text of the result with no control characters, or null when it is empty. */
    private static function text(mixed $value, int $max): ?string
    {
        $text = is_string($value) ? trim((string) preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $value)) : '';

        return $text === '' ? null : Str::limit($text, $max, '');
    }

    private static function count(mixed $value): int
    {
        return is_numeric($value) ? max(0, min((int) $value, 1_000_000)) : 0;
    }

    /**
     * The short result of the last scan of a version, for a list, or null when the version has
     * no scan.
     *
     * @return array<string, mixed>|null
     */
    public static function summary(?ImageScan $scan): ?array
    {
        if ($scan === null) {
            return null;
        }

        return [
            'id' => $scan->id,
            'state' => $scan->state,
            // The result of the last scan that was complete, also when a later scan failed.
            'counts' => $scan->counts,
            'total' => $scan->total,
            'fixable' => $scan->fixable,
            'exploited' => $scan->exploited,
            'scannedAt' => $scan->scanned_at?->toIso8601String(),
            'startedAt' => $scan->started_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public static function forApi(Request $request, ImageScan $scan): array
    {
        $job = $scan->agent_job_id ? AgentJob::find($scan->agent_job_id) : null;

        return [
            ...self::summary($scan),
            'trigger' => $scan->trigger,
            'digest' => $scan->digest,
            'distro' => $scan->distro,
            'scanner' => $scan->scanner,
            'databaseBuiltAt' => $scan->database_built_at?->toIso8601String(),
            'findings' => $scan->findings ?? [],
            'truncated' => $scan->truncated,
            'error' => $scan->state === ImageScan::FAILED ? ($job ? JobResource::errorFor($request, $job) : $scan->error) : null,
            'jobId' => $scan->agent_job_id,
        ];
    }
}
