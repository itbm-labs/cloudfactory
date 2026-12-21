<?php

namespace App\Http\Resources;

use App\Enums\WebsiteStatus;
use App\Models\Certificate;
use App\Models\Domain;
use App\Models\Server;
use App\Models\Website;
use App\Plans\Features\PhpWorkers;
use App\Services\Apps\Apps;
use App\Services\Certificates\Certificates;
use App\Services\ContainerImages;
use App\Services\Networks;
use App\Services\Projects\Projects;
use App\Services\UsageRecorder;
use App\Services\WebsiteCopy;
use App\Services\WebsiteEdge;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Website */
class WebsiteResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $image = $this->image;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'application' => $this->application,
            // The app of an app pack, with the state of its install, or null.
            'app' => Apps::forWebsite($this->resource),
            'customerId' => $this->customer_id,
            'serverId' => $this->server_id,
            // The server that receives the website, while the status is "moving".
            'movingToServerId' => $this->moving_to_server_id,
            'planId' => $this->plan_id,
            'unixUser' => $this->unix_user,
            // The name and the port for a different website in a network with this website.
            // A worker serves no HTTP: it has no name and no port.
            'networkHost' => $this->isWorker() ? null : Networks::hostOf($this->resource),
            'networkPort' => $this->isWorker() ? null : Networks::WEBSITE_PORT,
            // "public", "private" (no domain, only for the websites of its networks) or "worker".
            'kind' => $this->kind ?? Website::PUBLIC,
            // The start command of a worker, or of a Node.js or Python website.
            'command' => $this->hasStartCommand() ? $this->command : null,
            // The install command of a Node.js or Python website, or null.
            'installCommand' => $image->isApp() ? $this->install_command : null,
            // The names of the environment variables. The API never gives the values.
            'environment' => array_keys($this->variables()),
            // The project and the environment of the website (docs/projects.md), with the names
            // of the variables that the website gets from them. Null: the website is in no project.
            'project' => Projects::memberOf($this->resource),
            'status' => $this->status->value,
            // True when the edge proxy gives the maintenance page to the visitors (App\Services\WebsiteEdge).
            'maintenance' => WebsiteEdge::maintenanceOn($this->resource),
            'runtime' => [
                'imageId' => $this->image_id,
                'family' => $image->family,
                'image' => $image->reference.':'.$this->currentTag(),
                'digest' => ContainerImages::pinned($this->resource, 'digest', $image->digest),
                // A container image of the customer (docs/container-images.md).
                'ownImage' => $image->ofCustomer(),
                // The release whose image the website runs: a deploy built the image from a
                // Dockerfile (App\Services\Deploys\ImageBuilds). Null for the own image.
                'builtRelease' => $this->built_image['release'] ?? null,
                // The website runs an older version of its own image: its last update failed, or
                // the website moved to a different server during the update.
                'behind' => ContainerImages::behind($this->resource),
                'signatureVerified' => $image->signature_verified,
                'phpVersion' => $image->php_version,
                // The version of Node.js or Python, for example "24" or "3.14".
                'version' => $image->runtime_version,
                'workerMode' => $this->worker_mode,
                'extensions' => $this->extensions,
                'phpIni' => (object) $this->php_ini,
                // The number of PHP workers that the website sets. Null means the limit of the plan.
                'phpWorkers' => $this->php_workers,
                // The PHP worker limit of the plan of the website. Null for a website that is not
                // PHP and for a background worker. The panel cannot always read the plan: an owner
                // sees only the plan of the customer, and a website can have a different plan.
                'phpWorkersLimit' => $image->isPhp() && ! $this->isWorker() ? PhpWorkers::limitOf($this->plan) : null,
                'previousImageId' => $this->previous_image_id,
                'documentRoot' => $this->document_root ?? ($image->isApp() ? '.' : 'public'),
                'supportEndsAt' => $image->support_ends_at?->toDateString(),
            ],
            'updateReady' => $this->updateReady(),
            'limits' => $this->limits,
            // The limits that the server of the website does not apply now, from the last report
            // of the agent (UsageRecorder::NOT_APPLIED_LIMITS). Null when the agent did not report
            // the website yet.
            'limitsNotApplied' => $this->limits_not_applied === null ? null : UsageRecorder::limitsNotApplied($this->limits_not_applied),
            'usage' => $this->usage,
            // The traffic of the website in the current calendar month, in bytes in and out.
            'bandwidthBytes' => $this->bandwidth_month === now()->utc()->format('Y-m') ? (int) $this->bandwidth_bytes : 0,
            // True while the edge proxy blocks the visitors, because the traffic of the month
            // reached the bandwidth limit (App\Services\BandwidthBlocks).
            'bandwidthBlocked' => (bool) $this->bandwidth_blocked,
            'domains' => $this->whenLoaded('domains', function () {
                $certificates = Certificates::ofWebsite($this->resource);

                return $this->domains->map(fn (Domain $d) => self::domain($d, $certificates));
            }),
            // Spec section 10: the owner signs in as the Unix user of the website, with an SSH key, to
            // the SFTP container of the server.
            'sftp' => [
                'enabled' => (bool) $this->sftp_enabled,
                // The SSH shell in the container of the website (docs/security.md#the-ssh-shell).
                'shell' => (bool) $this->sftp_shell,
                'host' => $this->server ? self::sftpHost($this->server->agent_url) : null,
                // The port of the SFTP container of the server.
                'port' => $this->server?->sftp_port ?? Server::SFTP_PORT,
                'username' => $this->unix_user,
                'authorizedKeys' => $this->sftp_keys ?? [],
            ],
            'stagingOf' => $this->staging_of,
            // The source of a clone (App\Services\WebsiteCopy).
            'clonedFrom' => $this->cloned_from,
            // A staging copy or a clone that the panel could not make: it cannot be made again.
            'copyFailed' => $this->status === WebsiteStatus::Failed && WebsiteCopy::pending($this->resource),
            // A preview of a pull request (App\Services\Previews): the website of the Git source
            // and the pull request. The panel removes the preview when the pull request closes.
            'previewOf' => ($p = $this->previewOf) ? [
                'websiteId' => $p->website_id,
                'number' => $p->number,
                'branch' => $p->branch,
                'title' => $p->title,
                'url' => $p->url,
            ] : null,
            'managedByTerraform' => $this->managed_by_terraform,
            'createdAt' => $this->created_at?->toIso8601String(),
            'updatedAt' => $this->updated_at?->toIso8601String(),
        ];
    }

    /** The SSH host is the host of the agent address of the server. */
    private static function sftpHost(?string $agentUrl): ?string
    {
        $host = $agentUrl ? parse_url($agentUrl, PHP_URL_HOST) : null;

        // The panel server reaches its own agent through a link-local address. It is not for users.
        return $host && ! str_starts_with($host, '169.254.') && $host !== '127.0.0.1' ? $host : config('cloudfactory.panel_domain');
    }

    /**
     * CF-03: a domain that is not verified shows the TXT record that the customer must add. The
     * certificate of the domain is from the edge proxy ("automatic") or from the panel ("upload"
     * or "acme", docs/certificates.md).
     *
     * @param  array<string, Certificate>|null  $certificates  the certificates of the website (Certificates::ofWebsite)
     */
    public static function domain(Domain $d, ?array $certificates = null): array
    {
        $certificates ??= $d->website ? Certificates::ofWebsite($d->website) : [];
        $panel = $certificates[$d->name] ?? null;

        return [
            'name' => $d->name,
            'kind' => $d->kind->value,
            'verified' => $d->verified(),
            'verification' => $d->verified() ? null : ['type' => 'TXT', 'name' => $d->verificationRecord(), 'value' => $d->verification_token],
            'dnsPointsHere' => $d->dns_points_here,
            'certificate' => [
                'state' => $d->certificate_state,
                'expiresAt' => $d->certificate_expires_at?->toIso8601String(),
                'source' => $panel?->source ?? 'automatic',
                'certificateId' => $panel?->id,
            ],
        ];
    }
}
