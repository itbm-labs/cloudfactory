<?php

namespace App\Http\Controllers\Api;

use App\Enums\AgentAction;
use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Jobs\SendJobToAgent;
use App\Models\AgentJob;
use App\Models\GitSource;
use App\Models\Release;
use App\Models\Website;
use App\Plans\PlanFeatures;
use App\Services\Audit;
use App\Services\ContainerImages;
use App\Services\Deploys\Deploys;
use App\Services\Deploys\ImageBuilds;
use App\Services\Deploys\PullRequest;
use App\Services\Deploys\Webhook;
use App\Services\Deploys\WebhookEvent;
use App\Services\Git\GitHubFeedback;
use App\Services\Git\GitHubSources;
use App\Services\ImageScans;
use App\Services\JobDispatcher;
use App\Services\Previews;
use App\Services\Secrets\Secrets;
use App\Services\SshKey;
use App\Services\WebsiteTransfer;
use App\Validation\Input;
use App\Validation\InputRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The deploys of a website from a Git repository.
 *
 * Each deploy makes a release: the agent gets the code into "releases/<id>" in the files of
 * the website, runs the build commands and the migration command in a build container of the
 * website, and starts the website from the release with no stop. Then the agent checks the
 * website for 5 minutes (FR-1008). If a step or this check fails, the website goes back to the
 * release that it had. After a migration, the website keeps the new release, and the owner
 * gets an alert (FR-1009). A user can go back to an earlier release that is on the server.
 *
 * A deploy starts by hand, from a signed webhook of the Git host, or from a check of the
 * branch on a schedule (FR-1004, BranchChecks).
 *
 * A website that runs a container image can build its image from a Dockerfile in place of the
 * build commands (ImageBuilds). Then each release has its own image, and the website runs the
 * image of its release.
 *
 * A source with a GitHub account deploys with a token of the GitHub App and no deploy key, and
 * gets its events from the webhook of the app (App\Services\Git, docs/github-app.md).
 */
class DeployController extends Controller
{
    use Concerns;

    /** The largest interval of the branch check: one day. */
    public const MAX_CHECK_MINUTES = 1440;

    public function __construct(private JobDispatcher $jobs) {}

    public function show(Request $request, string $websiteId): JsonResponse
    {
        return response()->json(self::resource($request, $this->findWebsite($request, $websiteId)));
    }

    /** Connects the website to a repository, or changes the settings of the deploys. */
    public function update(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->changeable($request, $websiteId);
        Previews::refuseChange($website);
        PlanFeatures::requireFor($website, 'git_deploys');
        $data = $request->validate([
            // GitHubSources::resolve checks the repository: an address, or "owner/name" with a GitHub account.
            'repository' => ['required', 'string', 'max:300'],
            // The ID of a GitHub account of the customer (github_installations), or null for no
            // account. Not in the request: the source keeps its account.
            'githubInstallationId' => ['sometimes', 'nullable', 'string', 'max:64'],
            'branch' => ['required', 'string', Input::rule('gitBranch')],
            // The directory in the repository that the web server serves. "." is the repository itself.
            'webDirectory' => ['sometimes', 'string', 'min:1', Input::rule('documentRoot')],
            'trigger' => ['sometimes', Rule::in(GitSource::TRIGGERS)],
            // FR-1004: the interval of the branch check, for the trigger "schedule".
            'checkMinutes' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_CHECK_MINUTES],
            'buildCommands' => ['sometimes', 'array', 'max:'.InputRules::MAX_BUILD_COMMANDS],
            'buildCommands.*' => ['string', Input::rule('commandLine')],
            // FR-1009: a command that changes the database. Empty removes it.
            'migrationCommand' => ['sometimes', 'nullable', 'string', Input::rule('commandLine')],
            // "commands", or "dockerfile": a deploy builds the image of the website (ImageBuilds).
            'buildMode' => ['sometimes', Rule::in(GitSource::BUILD_MODES)],
            'dockerfile' => ['sometimes', 'string', Input::rule('dockerfilePath')],
            'buildContext' => ['sometimes', 'string', Input::rule('buildContext')],
            // The HTTP port of the image that the build makes. null is the port of the image that
            // the website has now.
            'containerPort' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:65535'],
        ]);
        $source = $website->gitSource;
        self::saveSource($website, $data, $request);
        Audit::record($request, $source ? 'Changed deploy settings' : 'Connected Git repository', $website->name, $website->customer_id);

        return response()->json(self::resource($request, $website->refresh()));
    }

    /**
     * The values of the deploy settings after a change. A setting that $data does not have
     * keeps its current value, or gets its default. The keys of the errors are the keys of
     * $data. With no $request, the user is the user of the current request: a stack file
     * (docs/stacks.md) has no GitHub account, and a member with a list of websites cannot apply
     * a stack.
     *
     * @param  array<string, mixed>  $data  the checked settings (update)
     * @return array<string, mixed>
     *
     * @throws ValidationException|HttpException
     */
    public static function sourceValues(Website $website, array $data, ?Request $request = null): array
    {
        $source = $website->gitSource;
        $imagePort = (int) ContainerImages::pinned($website, 'containerPort', $website->image->container_port) ?: ImageBuilds::DEFAULT_PORT;
        $port = array_key_exists('containerPort', $data) ? (int) ($data['containerPort'] ?? $imagePort) : ($source?->container_port ?? $imagePort);
        $buildMode = $data['buildMode'] ?? $source?->build_mode ?? GitSource::BUILD_COMMANDS;
        if ($buildMode === GitSource::BUILD_DOCKERFILE && ($source?->build_mode !== $buildMode || self::changesBuild($data, $source, $port))) {
            ImageBuilds::refuse($website);
        }
        // A Node.js or Python application is usually at the top of its repository.
        $webDirectory = $data['webDirectory'] ?? $source?->web_directory ?? ($website->image->isApp() ? '.' : 'public');
        // The document root of a release has the directory of the release before this directory.
        if ($webDirectory !== '.' && ! Input::valid('documentRoot', 'releases/'.$website->id.'/'.$webDirectory)) {
            throw ValidationException::withMessages(['webDirectory' => 'Enter a directory with at most 6 parts, for example public.']);
        }
        $migration = array_key_exists('migrationCommand', $data) ? trim((string) $data['migrationCommand']) : $source?->migration_command;

        return app(GitHubSources::class)->resolve($request ?? request(), $website, $source, $data) + [
            'branch' => $data['branch'],
            'web_directory' => $webDirectory,
            'trigger' => $data['trigger'] ?? $source?->trigger ?? GitSource::MANUAL,
            'check_minutes' => (int) ($data['checkMinutes'] ?? $source?->check_minutes ?? GitSource::CHECK_MINUTES),
            'build_commands' => array_values(array_map('trim', $data['buildCommands'] ?? $source?->build_commands ?? [])),
            'migration_command' => $migration === '' ? null : $migration,
            'build_mode' => $buildMode,
            'dockerfile' => $data['dockerfile'] ?? $source?->dockerfile ?? 'Dockerfile',
            'build_context' => $data['buildContext'] ?? $source?->build_context ?? '.',
            // The port of the own image of the website is a good first value.
            'container_port' => $port,
        ];
    }

    /**
     * Connects the website to a repository, or changes the deploy settings. No deploy starts.
     *
     * @param  array<string, mixed>  $data  the checked settings (update)
     *
     * @throws ValidationException|HttpException
     */
    public static function saveSource(Website $website, array $data, ?Request $request = null): GitSource
    {
        $source = $website->gitSource;
        $values = self::sourceValues($website, $data, $request);
        // A new branch, repository or trigger gets a new check soon. The result of the last
        // check is not about the new settings.
        if ($source && ($source->repository !== $values['repository'] || $source->github_installation_id !== $values['github_installation_id']
            || $source->branch !== $values['branch'] || $source->trigger !== $values['trigger'])) {
            $values += ['checked_at' => null, 'check_error' => null, 'deploy_queued' => false, 'queued_commit' => null];
        }

        // The checks above used the customer of the website, for example for its GitHub
        // account. A transfer of the website can give it a different customer at the same time
        // (WebsiteTransfer).
        return DB::transaction(function () use ($website, $source, $values) {
            WebsiteTransfer::lockCustomerOf($website, 'repository');
            if ($source) {
                $source->update($values);

                return $source;
            }
            $key = SshKey::generate('cloudfactory-'.$website->unix_user);

            return $website->gitSource()->create($values + GitSource::newWebhook() + [
                'public_key' => $key['public'],
                'private_key' => $key['private'],
                'secrets' => [],
            ]);
        });
    }

    /**
     * Disconnects the repository. The website continues to serve the release that it has, and
     * its files stay on the server.
     */
    public function destroy(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->changeable($request, $websiteId);
        Previews::refuseChange($website);
        abort_if($website->releases()->where('state', Release::BUILDING)->exists(), 409, 'A deploy is in progress. Wait until it is complete.');
        // The previews of the pull requests go with the Git source.
        app(Previews::class)->removeAll($website, $request);
        $website->gitSource()->delete();
        $website->releases()->delete();
        Audit::record($request, 'Disconnected Git repository', $website->name, $website->customer_id);

        return response()->json(null, 204);
    }

    /**
     * Makes a new webhook address and a new webhook secret. The old address stops at once. Give
     * the new address and secret to the Git host.
     */
    public function newWebhook(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->changeable($request, $websiteId);
        Previews::refuseChange($website);
        if ($this->source($website)->usesGitHubApp()) {
            throw ValidationException::withMessages(['trigger' => 'This website gets the events of GitHub from the GitHub App. It has no webhook address of its own.']);
        }
        DB::transaction(function () use ($website) {
            // The reply has the new address and secret. A transfer of the website can give it a
            // different customer and a new webhook at the same time (WebsiteTransfer).
            WebsiteTransfer::refuseNewCustomer($website, 'trigger');
            GitSource::where('website_id', $website->id)->firstOrFail()->update(GitSource::newWebhook());
        });
        Audit::record($request, 'Changed webhook address', $website->name, $website->customer_id);

        return response()->json(self::resource($request, $website->refresh()));
    }

    /** Sets a secret: an environment variable of the build commands. The API never gives its value. */
    public function setSecret(Request $request, string $websiteId, string $name): JsonResponse
    {
        $website = $this->changeable($request, $websiteId);
        Previews::refuseChange($website);
        $source = $this->source($website);
        if (! Input::valid('secretName', $name)) {
            throw ValidationException::withMessages(['name' => InputRules::MESSAGES['secretName']]);
        }
        $data = $request->validate(['value' => ['required', 'string', Input::rule('secretValue')]]);
        Secrets::refuseLimitedDrop($request->user(), $source, [$name => $data['value']]);
        $secrets = $source->secrets ?? [];
        // The references to secret managers count in the total (docs/secret-managers.md). A
        // value replaces the reference with the same name, and does not add to the total.
        $all = $secrets + Secrets::refsOf($source);
        if (! isset($all[$name]) && count($all) >= InputRules::MAX_DEPLOY_SECRETS) {
            throw ValidationException::withMessages(['name' => 'A website can have '.InputRules::MAX_DEPLOY_SECRETS.' secrets. Remove one first.']);
        }
        $secrets[$name] = $data['value'];
        ksort($secrets);
        $source->update(['secrets' => $secrets]);
        // A value replaces the reference with the same name.
        Secrets::dropRefs($source, [$name => $data['value']]);
        Audit::record($request, 'Set deploy secret', "{$website->name}: {$name}", $website->customer_id);

        return response()->json(self::resource($request, $website->refresh()));
    }

    public function removeSecret(Request $request, string $websiteId, string $name): JsonResponse
    {
        $website = $this->changeable($request, $websiteId);
        Previews::refuseChange($website);
        $source = $this->source($website);
        $secrets = $source->secrets ?? [];
        abort_unless(isset($secrets[$name]), 404);
        unset($secrets[$name]);
        $source->update(['secrets' => $secrets]);
        Audit::record($request, 'Removed deploy secret', "{$website->name}: {$name}", $website->customer_id);

        return response()->json(self::resource($request, $website->refresh()));
    }

    /**
     * True when the request changes a setting of the image build.
     *
     * @param  array<string, mixed>  $data
     */
    private static function changesBuild(array $data, ?GitSource $source, int $port): bool
    {
        return isset($data['dockerfile']) && $data['dockerfile'] !== $source?->dockerfile
            || isset($data['buildContext']) && $data['buildContext'] !== $source?->build_context
            || $port !== $source?->container_port;
    }

    /** Starts a deploy of the branch. */
    public function start(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->changeable($request, $websiteId);
        $this->refuseSuspended($website->customer);
        PlanFeatures::requireFor($website, 'git_deploys');
        // The agent keeps the SSH host key of the Git server from the first deploy, and refuses
        // a different key. After a real change of the key, the user tells the agent to forget
        // the old key (adversarial review, finding A2-04).
        $data = $request->validate(['forgetHostKey' => ['sometimes', 'boolean']]);
        $forget = filter_var($data['forgetHostKey'] ?? false, FILTER_VALIDATE_BOOLEAN);
        [$release, $job] = self::deploy($this->jobs, $website, $this->source($website), GitSource::MANUAL, $forget);
        Audit::record($request, $forget ? 'Started deploy and removed the SSH host key of the Git server' : 'Started deploy', $website->name, $website->customer_id);

        return response()->json(['release' => self::release($request, $release), 'job' => new JobResource($job)], 202);
    }

    /** Goes back, or forward, to a release that is on the server. */
    public function activate(Request $request, string $websiteId, string $releaseId): JsonResponse
    {
        $website = $this->changeable($request, $websiteId);
        $this->refuseSuspended($website->customer);
        $release = $website->releases()->findOrFail($releaseId);
        if ($release->state !== Release::READY || $release->live || ! $release->document_root) {
            throw ValidationException::withMessages(['release' => $release->live ? 'The website serves this release already.' : 'This release is not on the server.']);
        }
        self::refuseBusy($website);
        // The website runs the image of the release: the image that its deploy built, or the
        // own image of the website.
        $payload = JobDispatcher::websitePayload($website, built: false);
        $payload['website']['documentRoot'] = $release->document_root;
        if ($image = ImageBuilds::ofRelease($release)) {
            $payload['website'] = ImageBuilds::apply($website, $payload['website'], $release->id, $image['containerPort']);
        }
        // As deploy().
        $job = DB::transaction(function () use ($website, $payload, $release) {
            WebsiteTransfer::refuseNewCustomer($website, 'release');

            return $this->jobs->dispatch($website->server, AgentAction::ActivateRelease, $payload + ['releaseId' => $release->id], 'Go back to release '.self::short($release), $website);
        });
        Audit::record($request, 'Activated release', "{$website->name}: ".self::short($release), $website->customer_id);

        return response()->json(['release' => self::release($request, $release), 'job' => new JobResource($job)], 202);
    }

    /**
     * The webhook of a website (FR-1004). The token in the address finds the Git source, and
     * the request must have a correct signature from the webhook secret (Webhook::verify). A
     * push to the branch of the website starts a deploy when the trigger is "webhook". A push
     * during a deploy starts a deploy when that deploy is complete (Deploys::jobFinished).
     *
     * A pull request event makes, deploys or removes the preview of the pull request
     * (App\Services\Previews). It does not need the trigger "webhook": a website can deploy
     * its branch by hand and get previews of its pull requests.
     */
    public function hook(Request $request, string $token): JsonResponse
    {
        $source = GitSource::where('webhook_token_hash', hash('sha256', $token))->first();
        abort_if(! $source, 404);
        if (! Webhook::verify($request, (string) $source->webhook_secret)) {
            return response()->json(['message' => 'The request has no correct signature. Give the webhook secret of the website to the Git host.'], 401);
        }
        // A repository with an old webhook does not start a second deploy.
        if ($source->usesGitHubApp()) {
            return response()->json(['status' => 'ignored', 'message' => 'This website gets the events of GitHub from the GitHub App. Remove this webhook from the repository.']);
        }
        $event = Webhook::read($request);

        return match ($event->kind) {
            WebhookEvent::PING => response()->json(['status' => 'ok', 'message' => 'The webhook operates.']),
            WebhookEvent::PUSH => $this->pushed($request, $source, $event),
            WebhookEvent::PULL_REQUEST => $this->pullRequest($request, $source),
            default => response()->json(['status' => 'ignored', 'message' => 'The panel does not use this event.']),
        };
    }

    /**
     * A pull request event from the Git host: the preview of the pull request changes. The
     * panel reads the event only when the website has previews.
     */
    private function pullRequest(Request $request, GitSource $source): JsonResponse
    {
        if (! $source->previews) {
            return response()->json(['status' => 'ignored', 'message' => 'The previews of this website are off.']);
        }
        if (! PlanFeatures::allows($source->website, 'git_deploys')) {
            return response()->json(['status' => 'ignored', 'message' => 'The plan of this website does not include Git deploys.']);
        }
        [$status, $answer] = app(Previews::class)->hook($source, PullRequest::from($request), $request);

        return response()->json($answer, $status);
    }

    /** A push from the Git host (Deploys::push). */
    private function pushed(Request $request, GitSource $source, WebhookEvent $event): JsonResponse
    {
        [$status, $answer] = Deploys::push($source, $event, $request, $this->jobs);

        return response()->json($answer, $status);
    }

    /**
     * Makes the release and sends the deploy job. The private key and the secrets are not in
     * the job: the panel adds them when it sends the job to the agent (AgentClient), and also
     * the token of a source with a GitHub account. $commit is the commit that the webhook or the
     * branch check gave. The agent gives the commit that it got, which can be newer.
     *
     * @return array{Release, AgentJob}
     */
    public static function deploy(JobDispatcher $jobs, Website $website, GitSource $source, string $trigger, bool $forgetHostKey = false, ?string $commit = null): array
    {
        // A transfer of the website can give it a different customer at the same time
        // (WebsiteTransfer). The job must have the customer of the website, so the deploy waits.
        return DB::transaction(function () use ($jobs, $website, $source, $trigger, $forgetHostKey, $commit) {
            WebsiteTransfer::refuseNewCustomer($website);

            return self::makeRelease($jobs, $website, $source, $trigger, $forgetHostKey, $commit);
        });
    }

    /**
     * The deploy() part in the transaction.
     *
     * @return array{Release, AgentJob}
     */
    private static function makeRelease(JobDispatcher $jobs, Website $website, GitSource $source, string $trigger, bool $forgetHostKey, ?string $commit): array
    {
        self::refuseBusy($website);
        if ($source->buildsImage()) {
            ImageBuilds::refuse($website);
        }
        $commands = $source->buildsImage() ? [] : self::buildCommands($website, $source);
        GitHubSources::requireActive($source);
        $release = new Release(['website_id' => $website->id, 'ref' => $source->branch, 'state' => Release::BUILDING, 'trigger' => $trigger,
            'commit' => $commit !== null && preg_match(Webhook::COMMIT, $commit) ? $commit : null]);
        $release->id = $release->newUniqueId();
        $release->document_root = $source->documentRootOf($release->id);
        $release->save();

        // The new release has its own image, or the website runs its own image with it.
        $payload = JobDispatcher::websitePayload($website, built: false);
        $payload['website']['documentRoot'] = $release->document_root;
        if ($source->buildsImage()) {
            $payload['website'] = ImageBuilds::apply($website, $payload['website'], $release->id, $source->container_port);
            $payload['imageBuild'] = ImageBuilds::forDeploy($source);
        }
        $job = $jobs->dispatch($website->server, AgentAction::Deploy, $payload + [
            'releaseId' => $release->id,
            'repository' => $source->repository,
            'branch' => $source->branch,
            // A Node.js or Python website installs its dependencies in the new release first.
            'buildCommands' => $commands,
            'migrationCommand' => (string) $source->migration_command,
            // FR-1008: the agent checks the website for 5 minutes after the switch, and goes
            // back to the previous release when the check fails.
            'healthCheck' => JobDispatcher::HEALTH_CHECK,
            // The earlier releases that stay on the server, for "Go back".
            'keepReleases' => $website->releases()->where('state', Release::READY)->limit(Release::KEEP)->pluck('id')->all(),
        ] + ($forgetHostKey ? ['forgetHostKey' => true] : []), "Deploy {$source->branch}", $website);
        $release->update(['agent_job_id' => $job->id]);
        // The commit status "pending" on GitHub, and the comment of a preview.
        GitHubFeedback::queued($release, $source);

        return [$release, $job];
    }

    /**
     * The build commands of a deploy. The install command of a Node.js or Python website comes
     * first, in the web directory of the release. The other commands run in the release.
     *
     * @return list<string>
     */
    public static function buildCommands(Website $website, GitSource $source): array
    {
        $commands = $source->build_commands ?? [];
        if ($website->image->isApp() && $website->install_command && ! in_array($website->install_command, $commands, true)) {
            $dir = $source->web_directory === '.' ? '' : 'cd '.escapeshellarg($source->web_directory).' && ';
            // In a subshell, so that the next commands run in the release.
            $install = '('.$dir.$website->install_command.')';
            // The agent takes at most MAX_BUILD_COMMANDS lines. "&&" keeps the order and stops
            // at the first error, as "set -e" of the build script does.
            if (count($commands) >= InputRules::MAX_BUILD_COMMANDS) {
                $commands[0] = $install.' && '.$commands[0];
            } else {
                array_unshift($commands, $install);
            }
        }
        // Adversarial review, finding X2-05: the panel made a command after the check of the
        // request. The agent refuses a command that is too long, so the panel checks it here.
        foreach ($commands as $command) {
            if (! Input::valid('commandLine', $command)) {
                throw ValidationException::withMessages(['buildCommands' => 'The install command and the first build command are too long together. Make one of them shorter.']);
            }
        }

        return $commands;
    }

    /** One deploy or one change of the release at a time. */
    private static function refuseBusy(Website $website): void
    {
        abort_if(Deploys::busy($website), 409, 'A deploy is in progress. Wait until it is complete.');
    }

    private function changeable(Request $request, string $websiteId): Website
    {
        $website = $this->findWebsite($request, $websiteId);
        WebsiteController::refuseFailed($website);
        abort_if($website->customer?->isSuspended() ?? false, 409, 'This customer is suspended. Lift the suspension before you change the deploys.');

        return $website;
    }

    private function source(Website $website): GitSource
    {
        return $website->gitSource ?? throw ValidationException::withMessages(['repository' => 'Connect a Git repository first.']);
    }

    private static function short(Release $release): string
    {
        return $release->commit ? substr($release->commit, 0, 7) : substr($release->id, -6);
    }

    /** @return array<string, mixed> */
    public static function resource(Request $request, Website $website): array
    {
        $source = $website->gitSource;
        $github = $source?->usesGitHubApp() ? $source->githubInstallation : null;

        $writer = self::canWrite($request);

        return [
            'source' => $source ? [
                'repository' => $source->repository,
                // The GitHub account and the repository, for a source with the GitHub App.
                'github' => $github ? [
                    'installationId' => $github->id,
                    'account' => $github->account_login,
                    'repository' => $source->github_repository,
                    'repositoryUrl' => 'https://github.com/'.$source->github_repository,
                    'state' => $github->state,
                ] : null,
                'branch' => $source->branch,
                'webDirectory' => $source->web_directory,
                'trigger' => $source->trigger,
                'checkMinutes' => $source->check_minutes,
                // The last check of the branch, for the trigger "schedule".
                'checkedAt' => $source->checked_at?->toIso8601String(),
                'checkError' => self::visibleError($request, $source->check_error),
                'buildCommands' => $source->build_commands ?? [],
                'migrationCommand' => $source->migration_command,
                // "commands", or "dockerfile": each deploy builds the image of the website.
                'buildMode' => $source->build_mode,
                'dockerfile' => $source->dockerfile,
                'buildContext' => $source->build_context,
                'containerPort' => $source->container_port,
                // The owner adds this key to the repository as a read-only deploy key. A source
                // with a GitHub account has no deploy key and no webhook of its own.
                'deployKey' => $github ? null : $source->public_key,
                // Adversarial review, finding A2-05: the address starts a deploy, so only a
                // token that can change websites gets it and the secret of its signatures.
                'webhookUrl' => $writer && ! $github ? url('/api/v1/hooks/deploy/'.$source->webhook_token) : null,
                'webhookSecret' => $writer && ! $github ? $source->webhook_secret : null,
                // True when a push came during a deploy: the panel deploys it next.
                'deployQueued' => $source->deploy_queued,
                // The names only. The API never gives the value of a secret.
                'secrets' => array_keys($source->secrets ?? []),
                // The secrets whose values are in a secret manager (docs/secret-managers.md).
                'secretReferences' => Secrets::listOf($source),
            ] : null,
            'releases' => $website->releases()->with('imageScan')->limit(20)->get()->map(fn (Release $r) => self::release($request, $r))->all(),
            // True when the website can build its image from a Dockerfile.
            'canBuildImage' => ImageBuilds::allowed($website),
            // True when the panel scans the images: the tab shows "Scan now" (ImageScans).
            'imageScansEnabled' => ImageScans::enabled(),
        ];
    }

    /** @return array<string, mixed> */
    public static function release(Request $request, Release $r): array
    {
        return [
            'id' => $r->id,
            'branch' => $r->ref,
            'commit' => $r->commit,
            'message' => $r->message,
            'state' => $r->state,
            'live' => $r->live,
            'trigger' => $r->trigger,
            // True when the deploy ran the migration command.
            'migration' => $r->migration,
            // FR-1009: the error of the health check after the switch of a deploy with a
            // migration. The website kept this release.
            'healthError' => self::visibleError($request, $r->health_error),
            'durationSeconds' => $r->duration_seconds,
            // The ID of the image that the deploy built from a Dockerfile, or null.
            'imageId' => $r->built_image['id'] ?? null,
            // The last vulnerability scan of that image (ImageScans), or null.
            'imageScan' => isset($r->built_image['id']) ? ImageScans::summary($r->imageScan) : null,
            'error' => self::visibleError($request, $r->error),
            'jobId' => $r->agent_job_id,
            'createdAt' => $r->created_at?->toIso8601String(),
        ];
    }

    /**
     * The error of a deploy or of a branch check. The output of Git, of a build command and of
     * the migration command is from the build container of the website, so its owner sees it.
     * A failed health check shows the number of failed checks to the owner. A different error
     * can show the server from the inside: only an administrator sees that one (JobResource).
     */
    private static function visibleError(Request $request, ?string $error): ?string
    {
        if ($error === null || $request->user()?->isAdministrator()) {
            return $error;
        }
        if (preg_match('/^(a build command failed|the image build failed|the migration command failed|the agent cannot get the code|the agent cannot read the branch): /', $error)) {
            return $error;
        }
        // The panel could not get a token of the GitHub App (SendJobToAgent). The text has no secret.
        if (str_starts_with($error, SendJobToAgent::GITHUB_ERROR)) {
            return Str::limit(trim((string) strtok($error, "\r\n")), 300);
        }
        if (preg_match('/^(the health check failed after the switch: \d+ of \d+ checks failed)/', $error, $m)) {
            // The last error of the check can have the internal address of the website.
            return $m[1].'.';
        }
        if (preg_match(JobResource::INTERNAL, $error)) {
            return 'A step failed on the server. Your provider can see the details.';
        }

        return Str::limit(trim((string) strtok($error, "\r\n")), 300);
    }

    /** True for a token with the scope to change websites. */
    private static function canWrite(Request $request): bool
    {
        $token = $request->user()?->currentAccessToken();

        return (bool) $token?->can('websites:write');
    }
}
