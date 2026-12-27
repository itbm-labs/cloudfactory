<?php

namespace App\Http\Controllers\Api;

use App\Enums\AgentAction;
use App\Enums\WebsiteStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Http\Resources\WebsiteResource;
use App\Models\AgentJob;
use App\Models\Image;
use App\Models\Website;
use App\Plans\Features\PhpWorkers;
use App\Services\Apps\Apps;
use App\Services\Audit;
use App\Services\ContainerImages;
use App\Services\Deploys\ImageBuilds;
use App\Services\JobDispatcher;
use App\Services\Previews;
use App\Services\Projects\Variables;
use App\Services\Secrets\Secrets;
use App\Services\SessionAccess;
use App\Services\Storage\StorageWebsites;
use App\Services\WebsiteTransfer;
use App\Validation\Input;
use App\Validation\InputRules;
use App\Validation\PhpIni;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * FR-303 to FR-305: PHP version, extensions, php.ini values and worker mode. The version,
 * the start command and the install command of a Node.js or Python website. The environment
 * variables of each website.
 */
class RuntimeController extends Controller
{
    use Concerns;

    public function __construct(private JobDispatcher $jobs) {}

    public function update(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->findWebsite($request, $websiteId);
        // Adversarial review, finding X1-04: a new runtime starts the container.
        $this->refuseSuspended($website->customer);
        self::refuseImageBuild($website);
        $data = $request->validate([
            'imageId' => ['sometimes', 'exists:images,id'],
            'workerMode' => ['sometimes', 'boolean'],
            'extensions' => ['sometimes', 'array'],
            'extensions.*' => ['string', Input::rule('phpExtension')],
            'phpIni' => ['sometimes', 'array'],
            // The number of PHP workers of the website. Null means the limit of the plan.
            'phpWorkers' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.InputRules::MAX_PHP_WORKERS],
            // Batch 1, finding 11: the directory in /app that the web server serves, for example
            // "web". "." is /app itself.
            'documentRoot' => ['sometimes', 'string', Input::rule('documentRoot')],
            // The start command of a worker, or of a Node.js or Python website.
            'command' => ['sometimes', 'string', Input::rule('commandLine')],
            // The install command of a Node.js or Python website. Empty: no install step.
            'installCommand' => ['sometimes', 'nullable', 'string', Input::rule('commandLine')],
        ]);
        if (isset($data['command']) && ! $website->hasStartCommand()) {
            throw ValidationException::withMessages(['command' => 'Only a worker, or a Node.js or Python website, has a start command.']);
        }
        if (array_key_exists('installCommand', $data) && ! $website->image->isApp()) {
            throw ValidationException::withMessages(['installCommand' => 'Only a Node.js or Python website has an install command.']);
        }
        $plan = $website->plan;
        $changes = [];
        // Batch 1, finding 3: on failure, the panel puts these values back.
        $revert = [
            'image_id' => $website->image_id, 'image_tag' => $website->image_tag, 'previous_image_id' => $website->previous_image_id,
            'previous_image_tag' => $website->previous_image_tag, 'worker_mode' => $website->worker_mode, 'extensions' => $website->extensions,
            'php_ini' => $website->php_ini, 'document_root' => $website->document_root, 'command' => $website->command,
            'install_command' => $website->install_command, 'php_workers' => $website->php_workers,
        ];
        // Batch 3, finding 6: worker mode is checked against the image after the change.
        $newImage = $website->image;

        if (isset($data['imageId']) && $data['imageId'] !== $website->image_id) {
            $image = Image::findOrFail($data['imageId']);
            if ($image->kind() !== $website->image->kind()) {
                throw ValidationException::withMessages(['imageId' => 'Select an image of the same kind.']);
            }
            // A website with an app changes only to a runtime and a version of the app.
            Apps::checkImage($website, $image);
            // R-02: as for a new website, only an administrator selects a custom image. The owner
            // can go back to the previous image, which only an administrator could select.
            ContainerImages::refuseUse($image, $website->customer, $request->user(), 'imageId');
            if ($image->custom && ! $image->ofCustomer() && ! $request->user()->isAdministrator() && $image->id !== $website->previous_image_id) {
                throw ValidationException::withMessages(['imageId' => 'Select an official image.']);
            }
            WebsiteController::refuseImageOnServer($image, $website->server, 'imageId');
            // FR-303: keep the previous image, so that the owner can go back in one action.
            $changes += ['previous_image_id' => $website->image_id, 'previous_image_tag' => $website->currentTag(), 'image_id' => $image->id, 'image_tag' => null];
            // The website runs the current version of the new image (docs/container-images.md).
            // Only a change of the image puts back the version: an update of the image can come
            // after a different change.
            $changes['image_pin'] = null;
            $revert['image_pin'] = $website->image_pin;
            // The website runs the new image, not an image that a deploy built (ImageBuilds).
            // The next deploy of a Dockerfile builds the image again.
            $changes['built_image'] = null;
            $revert['built_image'] = $website->built_image;
            $newImage = $image;
        }
        if (isset($data['command']) && $data['command'] !== $website->command) {
            $changes['command'] = trim($data['command']);
        }
        if (array_key_exists('installCommand', $data)) {
            $install = trim((string) $data['installCommand']);
            if (($install === '' ? null : $install) !== $website->install_command) {
                $changes['install_command'] = $install === '' ? null : $install;
            }
        }
        if (isset($data['workerMode'])) {
            if ($data['workerMode'] && $newImage->family !== 'frankenphp') {
                throw ValidationException::withMessages(['workerMode' => 'Worker mode is only for FrankenPHP.']);
            }
            $changes['worker_mode'] = $data['workerMode'];
        } elseif ($newImage->family !== 'frankenphp' && $website->worker_mode) {
            // A different runtime has no worker mode.
            $changes['worker_mode'] = false;
        }
        if (isset($data['documentRoot']) && $data['documentRoot'] !== $website->document_root) {
            // A website that deploys from Git serves the directory of its current release.
            if ($website->gitSource()->exists() && str_starts_with((string) $website->document_root, 'releases/')) {
                throw ValidationException::withMessages(['documentRoot' => 'This website deploys from Git. Change the web directory in the deploy settings, and deploy again.']);
            }
            $changes['document_root'] = $data['documentRoot'];
        }
        if (isset($data['extensions'])) {
            // FR-304: only the extensions of the plan.
            $extra = array_diff($data['extensions'], $plan->php_extensions);
            if ($extra) {
                throw ValidationException::withMessages(['extensions' => "The {$plan->name} plan does not include: ".implode(', ', $extra).'.']);
            }
            $changes['extensions'] = array_values($data['extensions']);
        }
        // The ionCube loader is only in the built-in Apache and PHP-FPM images (Image::hasIonCube).
        if (in_array('ioncube', $changes['extensions'] ?? $website->extensions, true) && ! $newImage->hasIonCube()) {
            throw ValidationException::withMessages(isset($changes['image_id'])
                ? ['imageId' => "{$newImage->name} does not have the ionCube loader. Turn off the extension ioncube first."]
                : ['extensions' => 'The ionCube loader works only with the built-in Apache + PHP-FPM images, not with FrankenPHP or the images of packs. Change the runtime first.']);
        }
        if (isset($data['phpIni'])) {
            // CF-15: the table phpIni of schema/input-rules.json gives the settings and the range
            // of each value. The agent checks each value with the same table. The answer has an
            // error for each value that is not valid, so that the web panel can show each line.
            $errors = [];
            foreach ($data['phpIni'] as $key => $value) {
                if ($error = PhpIni::check((string) $key, $value, $website->limits['memoryBytes'] ?? PHP_INT_MAX)) {
                    $errors["phpIni.{$key}"] = $error;
                }
            }
            if ($errors) {
                throw ValidationException::withMessages($errors);
            }
            $changes['php_ini'] = array_map(fn ($v) => (string) $v, $data['phpIni']);
        }
        if (array_key_exists('phpWorkers', $data) && $data['phpWorkers'] !== $website->php_workers) {
            if (! $newImage->isPhp() || $website->isWorker()) {
                throw ValidationException::withMessages(['phpWorkers' => $website->isWorker() ? 'A background worker answers no requests, so it has no PHP workers.' : 'Only a PHP website has PHP workers.']);
            }
            $limit = PhpWorkers::limitOf($plan);
            if ($data['phpWorkers'] !== null && $data['phpWorkers'] > $limit) {
                throw ValidationException::withMessages(['phpWorkers' => "The {$plan->name} plan permits at most {$limit} PHP workers."]);
            }
            $changes['php_workers'] = $data['phpWorkers'];
        }
        if (! $changes) {
            return response()->json(['website' => new WebsiteResource($website), 'job' => null]);
        }

        if ($website->status === WebsiteStatus::Failed) {
            // An image that never operated is not an image to go back to.
            unset($changes['previous_image_id'], $changes['previous_image_tag']);
        }
        $recreated = false;
        $job = DB::transaction(function () use ($website, $changes, $revert, &$recreated) {
            WebsiteTransfer::refuseNewCustomer($website, 'imageId');
            $website->update($changes);
            $website->refresh()->load(['image', 'domains']);
            if ($website->status === WebsiteStatus::Failed) {
                $recreated = true;

                // The panel could not make this website, so the server has no container to change.
                // The panel makes the website with the new settings: thus a user can select a
                // different image when the first image was the cause.
                return WebsiteController::createAgain($this->jobs, $website);
            }
            // The agent goes back to the image of before the change when the health check fails.
            $payload = JobDispatcher::websitePayload($website) + [
                'previousImageId' => $revert['image_id'],
                'previousTag' => $revert['image_tag'] ?? Image::find($revert['image_id'])?->tag,
                'revert' => $revert,
            ];
            // A new Node.js or Python version needs the dependencies again: a native module of
            // Node.js and a virtual environment of Python are for one version.
            if (isset($changes['image_id']) && $website->image->isApp() && $website->install_command) {
                $job = self::install($this->jobs, $website, $payload, "Change runtime to {$website->image->name}");
            } else {
                $job = $this->jobs->dispatch($website->server, AgentAction::SetRuntime, $payload, match (true) {
                    isset($changes['image_id']) => "Change runtime to {$website->image->name}",
                    isset($changes['command']) => 'Change start command',
                    $website->image->isApp() => 'Apply runtime settings',
                    default => 'Apply PHP settings',
                }, $website);
            }
            // Only a built-in image can have the SSH shell (SessionAccess::imageAllowsShell).
            if (isset($changes['image_id'])) {
                SessionAccess::revokeSsh($this->jobs, $website);
            }

            return $job;
        });
        if ($recreated) {
            Audit::record($request, 'Created website again', $website->name, $website->customer_id);

            return response()->json(['website' => new WebsiteResource($website->refresh()->load(['image', 'domains'])), 'job' => new JobResource($job)], 202);
        }
        Audit::record($request, 'Changed runtime', $website->name, $website->customer_id);

        return response()->json(['website' => new WebsiteResource($website), 'job' => new JobResource($job)], 202);
    }

    /** FR-303: go back to the previous image in one action. */
    public function revert(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->findWebsite($request, $websiteId);
        $this->refuseSuspended($website->customer);
        if (! $website->previous_image_id) {
            throw ValidationException::withMessages(['imageId' => 'There is no previous image.']);
        }
        $request->merge(['imageId' => $website->previous_image_id]);

        return $this->update($request, $websiteId);
    }

    /**
     * Installs the dependencies of a Node.js or Python website, and starts the website again
     * with no stop: the job InstallDependencies.
     */
    public function installDependencies(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->changeable($request, $websiteId);
        if (! $website->image->isApp()) {
            throw ValidationException::withMessages(['installCommand' => 'Only a Node.js or Python website has an install command.']);
        }
        if (! $website->install_command) {
            throw ValidationException::withMessages(['installCommand' => 'Enter an install command first.']);
        }
        $job = self::install($this->jobs, $website, JobDispatcher::websitePayload($website), 'Install dependencies');
        Audit::record($request, 'Installed dependencies', $website->name, $website->customer_id);

        return response()->json(['job' => new JobResource($job)], 202);
    }

    /**
     * Sets and removes environment variables of the website container, and starts the website
     * again with no stop. A value of null removes the variable. The API never gives the values.
     */
    public function environment(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->changeable($request, $websiteId);
        self::refuseImageBuild($website);
        // A preview can get the variables of its website. The panel then sets them again before
        // each deploy (docs/projects.md).
        Previews::refuseVariableChange($website);
        $data = $request->validate([
            'variables' => ['present', 'array', 'max:'.InputRules::MAX_ENVIRONMENT_VARIABLES],
            'variables.*' => ['nullable', 'string', Input::rule('envValue')],
        ]);
        Secrets::refuseLimitedDrop($request->user(), $website, $data['variables']);
        $env = $website->variables();
        foreach ($data['variables'] as $name => $value) {
            if (! Input::valid('envName', (string) $name)) {
                throw ValidationException::withMessages(["variables.{$name}" => InputRules::MESSAGES['envName']]);
            }
            if ($value === null) {
                unset($env[$name]);
            } else {
                $env[$name] = $value;
            }
        }
        StorageWebsites::checkVariables($website, $env);
        if (count($env) > InputRules::MAX_ENVIRONMENT_VARIABLES) {
            throw ValidationException::withMessages(['variables' => 'A website can have '.InputRules::MAX_ENVIRONMENT_VARIABLES.' environment variables. Remove one first.']);
        }
        // The website also gets the shared variables of its project (docs/projects.md).
        Variables::checkCount($website, Variables::merge(Variables::inherited($website), [], Variables::of($website, $env)));
        ksort($env);
        if ($env === $website->variables()) {
            return response()->json(['website' => new WebsiteResource($website), 'job' => null]);
        }
        $before = Variables::forWebsite($website);
        $website->update(['environment' => $env ?: null]);
        // A value replaces the reference to a secret manager with the same name.
        Secrets::dropRefs($website, $data['variables']);
        Audit::record($request, 'Changed environment variables', $website->name.': '.implode(', ', array_keys($data['variables'])), $website->customer_id);
        $website->refresh()->load(['image', 'domains']);
        // A variable of the website can have the value of a shared variable of its project. When
        // the container gets the same variables, it needs no new start.
        if (Variables::forWebsite($website) === $before) {
            return response()->json(['website' => new WebsiteResource($website), 'job' => null]);
        }
        // The new container gets the new values. If its health check fails, the old container
        // continues with the old values, and the panel keeps the new values for the next start.
        $job = $this->jobs->dispatch($website->server, AgentAction::SetRuntime, JobDispatcher::websitePayload($website), 'Apply environment variables', $website);

        return response()->json(['website' => new WebsiteResource($website), 'job' => new JobResource($job)], 202);
    }

    /** @param  array<string, mixed>  $payload */
    private static function install(JobDispatcher $jobs, Website $website, array $payload, string $title): AgentJob
    {
        return $jobs->dispatch($website->server, AgentAction::InstallDependencies, $payload + ['command' => $website->install_command], $title, $website);
    }

    /**
     * The job of a change waits behind a deploy or a go back that runs a built image, or that
     * changes from a built image, with the image of before that job. The website would then not
     * run the image that the panel records (ImageBuilds).
     */
    private static function refuseImageBuild(Website $website): void
    {
        abort_if(ImageBuilds::busy($website), 409, 'A deploy or a go back is in progress. Wait until it is complete.');
    }

    /** A website that can change: the panel made it, and its customer is not suspended. */
    private function changeable(Request $request, string $websiteId): Website
    {
        $website = $this->findWebsite($request, $websiteId);
        WebsiteController::refuseFailed($website);
        abort_if($website->customer?->isSuspended() ?? false, 409, 'This customer is suspended. Lift the suspension first.');

        return $website;
    }
}
