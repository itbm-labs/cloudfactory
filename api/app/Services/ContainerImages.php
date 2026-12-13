<?php

namespace App\Services;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\WebsiteStatus;
use App\Models\AgentJob;
use App\Models\Customer;
use App\Models\Image;
use App\Models\User;
use App\Models\Website;
use App\Plans\PlanFeatures;
use App\Services\Deploys\ImageBuilds;
use Illuminate\Validation\ValidationException;

/**
 * The container images of the customers (docs/container-images.md).
 *
 * A customer adds an image from a registry. The panel asks the registry for the digest of the
 * tag (Registry\ContainerRegistry), and the agent pulls that digest only, as the Unix user of
 * the website. Only the websites of that customer can use the image. The plan switch
 * "container_images" (Plans\Features\ContainerImages) permits it.
 *
 * The image is an image of the family "custom", so the website runs it as each custom image:
 * in the gVisor sandbox, with the port and the start command of the image.
 */
final class ContainerImages
{
    /** The plan switch that permits the images of the customers. */
    public const FEATURE = 'container_images';

    /** The largest number of images of one customer. */
    public const MAX_PER_CUSTOMER = 50;

    /**
     * Refuses an image of a customer for a website of a different customer. A user who is not
     * an administrator can use the image only when the plan of the customer, and the plan of
     * each reseller above the customer, permit it.
     */
    public static function refuseUse(Image $image, Customer $customer, User $user, string $field): void
    {
        if (! $image->ofCustomer()) {
            return;
        }
        if ($image->customer_id !== $customer->id) {
            throw ValidationException::withMessages([$field => 'Select an image of the customer of the website.']);
        }
        if (! $user->isAdministrator()) {
            PlanFeatures::requireFor($customer, self::FEATURE);
        }
    }

    /**
     * The version of an image that its websites get: the digest, the HTTP port and the start
     * command. A website keeps its version in "image_pin" when it does not run the current
     * version of the image.
     *
     * @return array{digest: string, containerPort: int, command: list<string>}
     */
    public static function version(Image $image): array
    {
        return ['digest' => (string) $image->digest, 'containerPort' => (int) $image->container_port, 'command' => $image->command ?? []];
    }

    /**
     * True when two versions are the same. The check is strict: the start command "--workers 01"
     * is not "--workers 1". The order of the keys is not important.
     *
     * @param  array<string, mixed>|null  $a
     * @param  array<string, mixed>|null  $b
     */
    public static function sameVersion(?array $a, ?array $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }
        $command = fn (array $v) => array_map('strval', array_values((array) ($v['command'] ?? [])));

        return (string) ($a['digest'] ?? '') === (string) ($b['digest'] ?? '')
            && (int) ($a['containerPort'] ?? 0) === (int) ($b['containerPort'] ?? 0)
            && $command($a) === $command($b);
    }

    /** A value of the version that a website runs: the value of its pin, or else the value of its image. */
    public static function pinned(Website $website, string $key, mixed $default): mixed
    {
        return $website->image_pin[$key] ?? $default;
    }

    /**
     * True when a website runs an older version of its image: the last update of the website
     * failed, or the website moved to a different server during the update.
     */
    public static function behind(Website $website): bool
    {
        return $website->image_pin !== null && $website->built_image === null && $website->image->ofCustomer() && ! self::sameVersion($website->image_pin, self::version($website->image));
    }

    /**
     * The website part of a job for an image of a customer: the agent pulls the image as the
     * website user, with the signature policy of the images of the customers. The job has the
     * ID of the image only. The panel adds the sign-in when it sends the job (withLogin).
     *
     * @return array<string, mixed>
     */
    public static function forJob(Website $website): array
    {
        return $website->image->ofCustomer() ? ['containerImage' => ['imageId' => $website->image->id]] : [];
    }

    /**
     * Adds the sign-in to the registry when the panel sends the job. The sign-in is not in the
     * job, and the agent does not keep it.
     *
     * The sign-in is the sign-in of the image in the job, not of the current image of the
     * website: a job that waited in the queue can have a different image. The panel adds it only
     * when the image is an image of the customer of the website, and the image in the job has
     * the reference of that image. Thus the agent never sends a sign-in to a different registry.
     *
     * @param  array<string, mixed>  $site  the website part of the job
     * @return array<string, mixed>
     */
    public static function withLogin(?Website $website, array $site): array
    {
        if (! array_key_exists('containerImage', $site)) {
            return $site;
        }
        $id = is_array($site['containerImage']) ? ($site['containerImage']['imageId'] ?? null) : null;
        $image = is_string($id) ? Image::find($id) : null;
        $login = $image !== null && $website !== null && $image->ofCustomer() && $image->customer_id === $website->customer_id
            && $image->registry_username !== null && str_starts_with((string) ($site['image'] ?? ''), $image->reference.':');
        // An object: the agent refuses an array in place of a message.
        $site['containerImage'] = (object) ($login ? ['username' => $image->registry_username, 'password' => (string) $image->registry_password] : []);

        return $site;
    }

    /**
     * Sends the current version of an image to each website that runs a different version. A
     * website that the panel could not make gets the current version when the panel makes it
     * again. A website that moves to a different server keeps its version: it gets the current
     * version with the next update of the image.
     *
     * When the job of a website fails, the website keeps the version that it had. A website that
     * runs an older version gets the current version again with the next update of the image,
     * also when the image did not change.
     *
     * @param  array{digest: string, containerPort: int, command: list<string>}  $old  the version of the image before the change
     * @return list<AgentJob>
     */
    public static function roll(Image $image, array $old, JobDispatcher $jobs): array
    {
        $new = self::version($image);
        $out = [];
        foreach ($image->websites()->with(['server', 'domains'])->get() as $website) {
            // The version that the website runs now.
            $current = $website->image_pin ?? $old;
            if ($website->status === WebsiteStatus::Failed) {
                $website->update(['image_pin' => null]);

                continue;
            }
            // The website runs an image that a deploy built from a Dockerfile (ImageBuilds), and
            // no deploy or go back that runs its own image is in progress. It gets the current
            // version when it runs its own image again.
            if ($website->built_image !== null && ! ImageBuilds::runsOwnImage($website)) {
                if ($website->image_pin !== null) {
                    $website->update(['image_pin' => null]);
                }

                continue;
            }
            if (self::sameVersion($current, $new)) {
                continue;
            }
            // A website that moves keeps its version. So does a website whose deploy or go back
            // runs a built image, or runs its own image after a built image. The job of the
            // update would wait behind the job of the move or of the deploy. When that job fails
            // and the website still runs a built image, the panel removes the pin (JobOutcome).
            if ($website->status === WebsiteStatus::Moving || ImageBuilds::busy($website)) {
                $website->update(['image_pin' => $current]);

                continue;
            }
            $website->update(['image_pin' => $new]);
            $website->setRelation('image', $image);
            $payload = JobDispatcher::websitePayload($website) + [
                'revert' => ['image_pin' => $current],
                // A job that fails after a later change of the website does not undo that change.
                'revertIf' => ['image_id' => $image->id, 'image_pin' => $new],
            ];
            $out[] = $jobs->dispatch($website->server, AgentAction::SetRuntime, $payload, "Update {$image->name}", $website);
        }

        return $out;
    }

    /**
     * True when a failed update job must not put back the version of before the job: the
     * website changed after the job (revertIf). For example, a later update of the image, or a
     * different runtime.
     *
     * Then a later open job of the website can go back to the version of this job, which the
     * website never ran. That job goes back to the version of before this job instead.
     */
    public static function changedSince(AgentJob $job, ?Website $website): bool
    {
        $p = $job->payload;
        if ($website === null || ! is_array($p['revertIf'] ?? null)) {
            return false;
        }
        $if = $p['revertIf'];
        if ($website->image_id === ($if['image_id'] ?? null) && self::sameVersion($website->image_pin, $if['image_pin'] ?? null)) {
            return false;
        }
        $later = AgentJob::where('website_id', $website->id)->whereKeyNot($job->id)
            ->whereIn('state', [JobState::Queued, JobState::Running])
            ->whereIn('action', [AgentAction::SetRuntime, AgentAction::InstallDependencies])
            ->get();
        foreach ($later as $other) {
            $revert = $other->payload['revert'] ?? null;
            if (is_array($revert) && array_key_exists('image_pin', $revert) && ($revert['image_id'] ?? $if['image_id'] ?? null) === ($if['image_id'] ?? null)
                && self::sameVersion($revert['image_pin'], $if['image_pin'] ?? null)) {
                $payload = $other->payload;
                $payload['revert']['image_pin'] = $p['revert']['image_pin'] ?? null;
                $other->update(['payload' => $payload]);
            }
        }

        return true;
    }
}
