<?php

namespace App\Services;

use App\Enums\AgentAction;
use App\Enums\DomainKind;
use App\Models\AgentJob;
use App\Models\Website;
use App\Models\WordPressSite;

/**
 * The static copy of a WordPress site (docs/edge.md#static-copy). The plugin Staatic crawls the
 * website in its container and writes the pages and the files to /app/static-copy. When the copy
 * is on, the edge proxy gives the copy to each visitor, with no PHP and from the page cache. A
 * user of the panel opens the website from the panel and gets WordPress, for example the
 * administration, with the access cookie of the panel-only mode (WebsiteAccess).
 *
 * The panel keeps the value in the column "edge" of the website (WebsiteEdge). A publication
 * (PublishStaticCopy) makes the copy again. The copy does not change when the content of
 * WordPress changes: publish it again after each change.
 */
final class WebsiteStatic
{
    /**
     * The stored value of a website, with all keys.
     *
     * @return array{serving: bool, publishedAt: ?string, files: ?int}
     */
    public static function of(Website $website): array
    {
        $s = is_array($website->edge['static'] ?? null) ? $website->edge['static'] : [];

        return [
            'serving' => (bool) ($s['serving'] ?? false),
            'publishedAt' => is_string($s['publishedAt'] ?? null) ? $s['publishedAt'] : null,
            'files' => isset($s['files']) ? (int) $s['files'] : null,
        ];
    }

    /** True when the visitors get the static copy. The panel-only mode comes first. */
    public static function on(Website $website): bool
    {
        $s = self::of($website);

        return $s['serving'] && $s['publishedAt'] !== null && $website->isPublic() && ! WebsiteAccess::of($website)['panelOnly'];
    }

    /**
     * The value for the API.
     *
     * @return array{serving: bool, publishedAt: ?string, files: ?int, destinationUrl: string}
     */
    public static function forApi(Website $website): array
    {
        return [...self::of($website), 'destinationUrl' => self::destinationUrl($website)];
    }

    /** True when the website has a WordPress site that is ready. */
    public static function hasWordPress(Website $website): bool
    {
        return $website->wordpress?->status === WordPressSite::READY;
    }

    /** The address of the copy: the primary domain with https. The links of the copy go to it. */
    public static function destinationUrl(Website $website): string
    {
        $website->loadMissing('domains');
        $primary = $website->domains->firstWhere('kind', DomainKind::Primary)?->name ?? $website->name;

        return 'https://'.strtolower((string) $primary).'/';
    }

    /**
     * The new stored value: the visitors get the copy, or WordPress.
     *
     * @return array{serving: bool, publishedAt: ?string, files: ?int}
     */
    public static function change(Website $website, bool $serving): array
    {
        return [...self::of($website), 'serving' => $serving];
    }

    /** Sends the job that makes the copy again. */
    public static function publish(Website $website, JobDispatcher $jobs): AgentJob
    {
        return $jobs->dispatch($website->server, AgentAction::PublishStaticCopy, [
            'websiteId' => $website->id,
            'unixUser' => $website->unix_user,
            'destinationUrl' => self::destinationUrl($website),
        ], 'Publish static copy', $website);
    }

    /**
     * A publication is complete: the panel keeps the time and the number of files of the copy.
     *
     * @param  array<string, mixed>  $result
     */
    public static function jobFinished(AgentJob $job, bool $succeeded, array $result): void
    {
        if ($job->action !== AgentAction::PublishStaticCopy || ! $succeeded || ! $job->website_id) {
            return;
        }
        $website = Website::find($job->website_id);
        if (! $website) {
            return;
        }
        $edge = WebsiteEdge::of($website);
        $edge['static'] = [
            ...$edge['static'],
            'publishedAt' => now()->toIso8601String(),
            'files' => (int) ($result['staticCopy']['files'] ?? 0),
        ];
        $website->update(['edge' => $edge]);
    }
}
