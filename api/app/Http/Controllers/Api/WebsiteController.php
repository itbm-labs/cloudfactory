<?php

namespace App\Http\Controllers\Api;

use App\Enums\AgentAction;
use App\Enums\DomainKind;
use App\Enums\JobState;
use App\Enums\Role;
use App\Enums\WebsiteStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Http\Resources\WebsiteResource;
use App\Models\AgentJob;
use App\Models\CronJob;
use App\Models\Customer;
use App\Models\Database;
use App\Models\DatabaseServer;
use App\Models\DatabaseTool;
use App\Models\Image;
use App\Models\Import;
use App\Models\Plan;
use App\Models\Plugin;
use App\Models\Server;
use App\Models\User;
use App\Models\Website;
use App\Plans\Features\PhpWorkers;
use App\Plans\PlanAccess;
use App\Plans\PlanFeatures;
use App\Plans\WebsiteLimits;
use App\Services\Apps\Apps;
use App\Services\Audit;
use App\Services\BandwidthBlocks;
use App\Services\ContainerImages;
use App\Services\DatabaseEngines;
use App\Services\DatabaseNames;
use App\Services\DatabaseServers;
use App\Services\Dns\Zones;
use App\Services\DomainPolicy;
use App\Services\JobDispatcher;
use App\Services\Mesh;
use App\Services\Networks;
use App\Services\Placement;
use App\Services\Plugins\Hooks;
use App\Services\Previews;
use App\Services\Projects\Projects;
use App\Services\Secrets\Secrets;
use App\Services\WebsiteRemoval;
use App\Services\WebsiteTransfer;
use App\Services\WordPress;
use App\Validation\Input;
use App\Validation\InputRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** FR-201 to FR-205: websites. */
class WebsiteController extends Controller
{
    use Concerns;

    /**
     * A lower-case domain name. Audit finding R5: the agent has the same rule
     * (agent/internal/validate): the two have it from schema/input-rules.json. Each label
     * starts and ends with a letter or a digit, and the last label is not a number, so that an
     * IP address is not a domain name.
     */
    public const DOMAIN = InputRules::DOMAIN;

    /**
     * The short name that a user types for a private website or a worker: lower-case letters,
     * digits and "-". The panel makes the Unix user and the network name from it.
     */
    public const SHORT_NAME = '/^[a-z]([a-z0-9-]{0,38}[a-z0-9])?$/';

    /** The PHP extensions of a new website, when the plan has them. The owner can change them. */
    public const DEFAULT_EXTENSIONS = ['opcache', 'intl', 'gd', 'zip', 'mysqli', 'pdo_mysql', 'pdo_pgsql'];

    public function __construct(private JobDispatcher $jobs, private DomainPolicy $domains) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate(['status' => ['nullable', Rule::enum(WebsiteStatus::class)], 'q' => ['nullable', 'string', 'max:200']]);
        $websites = $this->visibleWebsites($request)
            ->with(['app', 'image', 'domains', 'server', 'previewOf', 'plan', 'projectEnvironment.project'])
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            // whereLike ignores the case of the letters in each database engine.
            ->when($request->query('q'), fn ($q, $s) => $q->whereLike('name', '%'.$s.'%'))
            ->orderBy('name')
            ->paginate(self::perPage($request));

        return WebsiteResource::collection($websites);
    }

    public function show(Request $request, string $id): WebsiteResource
    {
        return new WebsiteResource($this->findWebsite($request, $id));
    }

    public function store(Request $request): JsonResponse
    {
        $kind = $request->input('kind', Website::PUBLIC);
        // A Node.js or Python website runs a start command, as a worker does.
        $app = is_string($request->input('imageId')) && Image::find($request->input('imageId'))?->isApp();
        $data = $request->validate([
            'kind' => ['sometimes', Rule::in(Website::KINDS)],
            // A website has the name of its first domain. A private website and a worker have
            // no domain: the user types a short name, and the panel makes the network name.
            'name' => ['required', 'string', 'lowercase', 'regex:'.($kind === Website::PUBLIC ? self::DOMAIN : self::SHORT_NAME)],
            'command' => [Rule::requiredIf($kind === Website::WORKER), Rule::prohibitedIf($kind !== Website::WORKER && ! $app), 'string', Input::rule('commandLine')],
            // The install command of a Node.js or Python website. Empty: no install step.
            'installCommand' => [Rule::prohibitedIf(! $app), 'nullable', 'string', Input::rule('commandLine')],
            'application' => ['nullable', 'string', 'max:100'],
            'imageId' => ['required', 'exists:images,id'],
            'planId' => ['nullable', 'exists:plans,id'],
            'serverId' => ['nullable', 'exists:servers,id'],
            'customerId' => ['nullable', 'exists:customers,id'],
            // FR-206: install WordPress when the website runs. The answer has the password of
            // the administrator, one time.
            'wordpress' => ['sometimes', 'nullable', 'array'],
            ...($request->filled('wordpress') ? WordPress::installRules('wordpress.') : []),
            // Install an app from an app pack (App\Services\Apps\Apps). The app gives the runtime
            // settings, and the answer has the password of the administrator, one time.
            'app' => ['sometimes', 'nullable', 'array:'.implode(',', Apps::INPUT), 'prohibits:wordpress,command,installCommand,documentRoot'],
            ...($request->filled('app') ? Apps::rules($request->input('app')) : []),
            // The directory in /app that the web server serves, for example "web". "." is /app
            // itself, for the files of a different panel (docs/imports.md).
            'documentRoot' => ['sometimes', 'string', Input::rule('documentRoot')],
        ]);
        $user = $request->user();
        $customerId = $data['customerId'] ?? $user->customer_id;
        if (! $customerId || ! $user->canSeeCustomer($customerId)) {
            throw ValidationException::withMessages(['customerId' => 'Select a customer that you control.']);
        }
        $customer = Customer::with('plan')->findOrFail($customerId);
        $this->refuseSuspended($customer);
        // CF-07: only an administrator, or the reseller of the customer, selects a different plan.
        $planId = $data['planId'] ?? $customer->plan_id;
        if ($planId !== $customer->plan_id && ! self::canChoosePlan($user, $customer, $planId)) {
            throw ValidationException::withMessages(['planId' => 'Only an administrator or your reseller can select the plan.']);
        }
        PlanAccess::refuseOutside($planId, $customer->reseller_id, 'planId');

        $image = Image::findOrFail($data['imageId']);
        self::refuseImage($image, $customer, $user, 'imageId');
        if (! $user->isAdministrator() && isset($data['serverId'])) {
            throw ValidationException::withMessages(['serverId' => 'Only an administrator can select the server.']);
        }
        $plan = Plan::findOrFail($planId);
        // An administrator can select each server with the web role, also a server that does
        // not accept new websites. Placement uses the server group of the plan, and prefers a
        // server that can install the app.
        $server = isset($data['serverId']) ? Server::findOrFail($data['serverId'])
            : Placement::forWebsite($plan, $image, $user->isAdministrator(), prefer: isset($data['app']) ? Apps::placement($data['app']) : null);
        if (! $server) {
            throw ValidationException::withMessages(['serverId' => 'No server can get a new website now. An administrator must add a server with the web role, or turn on "Accept new websites" for a server.']);
        }
        if (! in_array('web', $server->roles, true)) {
            throw ValidationException::withMessages(['serverId' => 'Select a server with the web role.']);
        }
        self::refuseImageOnServer($image, $server, isset($data['serverId']) ? 'serverId' : 'imageId');
        $wordpress = $data['wordpress'] ?? null;
        if ($wordpress !== null) {
            WordPressController::requireDatabaseScope($request);
            PlanFeatures::requireFor($customer, 'wordpress', $plan);
            if ($kind !== Website::PUBLIC || ! $image->isPhp()) {
                throw ValidationException::withMessages(['wordpress' => 'WordPress needs a public website with a PHP runtime.']);
            }
            if (! $server->hasAgentFeature(WordPress::FEATURE)) {
                throw ValidationException::withMessages(['wordpress' => "The agent on the server {$server->name} cannot install WordPress. Update the agent of the server, or select a different server."]);
            }
        }
        $appInput = $data['app'] ?? null;
        if ($appInput !== null) {
            Apps::check($request, $appInput, $kind, $image, $plan, $server);
        }
        $unixUser = self::unixUser($data['name']);
        $domain = null;
        if ($kind === Website::PUBLIC) {
            $proved = DomainController::checkName($this->domains, $data['name'], $customer->id, $request);
            $domain = DomainController::newDomain($this->domains, $request, $customer->id, $data['name'], DomainKind::Primary, $proved);
        } else {
            // Only the websites of its networks connect to a private website, and a worker
            // needs the start command: the two need an agent with these functions.
            if (! Networks::supportsWebsites($server)) {
                throw ValidationException::withMessages(['kind' => "The agent on the server {$server->name} did not report that it can operate a ".Website::KIND_NAMES[$kind].'. Update the agent of the server, then try again.']);
            }
            // The name of the website is its network name, for example "queue-a1b2.internal".
            // It is not a domain name of the internet, and no two websites have the same one.
            $data['name'] = Networks::websiteName($unixUser).Networks::DOMAIN;
        }
        if (Website::where('name', $data['name'])->exists()) {
            throw ValidationException::withMessages(['name' => 'The name has already been taken.']);
        }
        // The plugins with the before hook can refuse the new website.
        app(Hooks::class)->check('website.creating', [
            'name' => $data['name'], 'kind' => $kind, 'customerId' => $customer->id, 'customerName' => $customer->name,
            'planId' => $plan->id, 'imageId' => $image->id, 'serverId' => $server->id,
        ], $user);

        $admin = $appAdmin = null;
        $website = DB::transaction(function () use ($data, $kind, $unixUser, $customer, $image, $plan, $server, $domain, $wordpress, $appInput, $user, &$admin, &$appAdmin) {
            self::checkWebsiteLimit($customer);
            $website = self::newWebsite($customer, $plan, $image, $server, $kind, $data['name'], $unixUser, [
                ...array_intersect_key($data, array_flip(['command', 'installCommand', 'documentRoot', 'application'])),
                'domain' => $domain,
            ]);
            // The database and the install request. The install starts when the website runs.
            if ($wordpress !== null) {
                [$site, $password] = WordPress::prepare($website, $wordpress, $user);
                $admin = WordPressController::admin($website, $site, $password);
            }
            if ($appInput !== null) {
                $appAdmin = Apps::prepare($website, $appInput, $user);
            }

            return $website;
        });

        $job = $this->jobs->dispatch($server, AgentAction::CreateWebsite, JobDispatcher::websitePayload($website), 'Create '.Website::KIND_NAMES[$kind]." {$website->name}", $website);
        // A DNS zone of the customer with the name in it gets the address records of the website.
        if ($website->isPublic()) {
            app(Zones::class)->websiteDomainAdded($website, $website->name);
        }
        Audit::record($request, 'Created website', $website->name, $customer->id);

        return response()->json([
            'website' => new WebsiteResource($website->fresh(['image', 'domains'])),
            'job' => new JobResource($job),
            ...($admin ? ['wordpress' => ['admin' => $admin]] : []),
            ...($appInput !== null ? ['app' => ['admin' => $appAdmin]] : []),
        ], 202);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $website = $this->findWebsite($request, $id);
        $data = $request->validate([
            'application' => ['sometimes', 'string', 'max:100'],
            'planId' => ['sometimes', 'exists:plans,id'],
            // FR-202: only administrators set limits directly.
            'limits' => ['sometimes', 'array'],
            'limits.vcpus' => ['required_with:limits', 'numeric', 'gt:0'],
            'limits.memoryBytes' => ['required_with:limits', 'integer', 'gt:0'],
            'limits.diskBytes' => ['required_with:limits', 'integer', 'gt:0'],
            'limits.diskIoBytesPerSecond' => ['required_with:limits', 'integer', 'gt:0'],
            ...WebsiteLimits::rules(),
            'limits.processes' => ['required_with:limits', 'integer', 'gt:0'],
            // The traffic of each website in a calendar month. 0 or none is no limit. The panel
            // shows the traffic and alerts near the limit. At the limit, the edge proxy blocks
            // the visitors of the website until the next month (BandwidthBlocks).
            'limits.bandwidthBytes' => ['sometimes', 'integer', 'min:0'],
            'managedByTerraform' => ['sometimes', 'boolean'],
        ]);
        if (isset($data['limits']) && ! $request->user()->isAdministrator()) {
            return response()->json(['message' => 'Only administrators can set resource limits.'], 403);
        }
        // CF-07: a website owner cannot move their website to a different plan.
        if (isset($data['planId']) && $data['planId'] !== $website->plan_id && ! self::canChoosePlan($request->user(), $website->customer, $data['planId'])) {
            return response()->json(['message' => 'Only an administrator or your reseller can change the plan.'], 403);
        }

        $changes = array_filter([
            'application' => $data['application'] ?? null,
            'managed_by_terraform' => $data['managedByTerraform'] ?? null,
        ], fn ($v) => $v !== null);
        $plan = null;
        if (isset($data['planId']) && $data['planId'] !== $website->plan_id) {
            // The plan of a website does not limit its databases: the plan of each database
            // server gives the number of the databases in it.
            PlanAccess::refuseOutside($data['planId'], $website->customer->reseller_id, 'planId');
            $plan = Plan::findOrFail($data['planId']);
            $changes['plan_id'] = $plan->id;
        }
        if (isset($data['limits'])) {
            $changes['limits'] = $data['limits'];
        }
        $oldWorkers = PhpWorkers::limitOf($website->plan);
        $oldMemory = (int) ($website->limits['memoryBytes'] ?? 0);
        $website->update($changes);

        $job = null;
        if ($plan) {
            // Batch 1, finding 8: the limits, the extensions and the PHP workers of the new plan
            // reach the server.
            PlanController::applyPlan($this->jobs, $website, $plan, ! isset($data['limits']), $oldWorkers);
            $job = $website->jobs()->first();
        }
        if (isset($data['limits'])) {
            $job = $this->jobs->dispatch($website->server, AgentAction::SetLimits, ['websiteId' => $website->id, 'unixUser' => $website->unix_user, 'limits' => $website->limits], 'Apply resource limits', $website);
            PlanController::applyMemoryToPhpIni($this->jobs, $website, $oldMemory);
            // A new bandwidth limit can start or end the bandwidth block.
            app(BandwidthBlocks::class)->sync($website);
        }
        Audit::record($request, 'Changed website', $website->name, $website->customer_id);

        return response()->json(['website' => new WebsiteResource($website->fresh(['image', 'domains'])), 'job' => $job ? new JobResource($job) : null]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $website = $this->findWebsite($request, $id);
        app(Hooks::class)->check('website.removing', ['id' => $website->id, 'name' => $website->name, 'customerId' => $website->customer_id], $request->user());
        // The previews of the pull requests go with the website.
        app(Previews::class)->removeAll($website, $request);
        // A website with a database on a different server gets a job for that server first
        // (WebsiteRemoval).
        $job = app(WebsiteRemoval::class)->start($website);
        Audit::record($request, 'Removed website', $website->name, $website->customer_id);

        return response()->json(['job' => new JobResource($job)], 202);
    }

    /**
     * Makes a website again after its first job failed, for example because the server could
     * not pull the image. Before, the only way was to delete the website and to make it again.
     * The job of the agent can run again: each step keeps what a previous run made.
     */
    public function retry(Request $request, string $id): JsonResponse
    {
        $website = $this->findWebsite($request, $id);
        $this->refuseSuspended($website->customer);
        $job = self::createAgain($this->jobs, $website);
        Audit::record($request, 'Created website again', $website->name, $website->customer_id);

        return response()->json(['website' => new WebsiteResource($website->fresh(['image', 'domains'])), 'job' => new JobResource($job)], 202);
    }

    /**
     * Starts the job that makes a failed website again.
     *
     * @throws ValidationException
     */
    public static function createAgain(JobDispatcher $jobs, Website $website): AgentJob
    {
        if ($website->status !== WebsiteStatus::Failed) {
            throw ValidationException::withMessages(['website' => 'The panel made this website. Only a website that the panel could not make can be made again.']);
        }
        if ($website->staging_of) {
            // The job of a staging copy also copies the databases, with passwords that the panel
            // does not keep.
            throw ValidationException::withMessages(['website' => 'The panel could not make this staging copy. Delete it, and make the staging copy again.']);
        }
        // The website gets the current version of its own container image (docs/container-images.md).
        // The new website runs its own image: the server does not have an image that a deploy
        // built (ImageBuilds).
        $website->update(['status' => WebsiteStatus::Starting, 'image_pin' => null, 'built_image' => null]);
        // The install of an app continues when the website is made.
        Apps::madeAgain($website);

        return $jobs->dispatch($website->server, AgentAction::CreateWebsite, JobDispatcher::websitePayload($website->fresh(['image', 'domains'])), "Create website {$website->name}", $website);
    }

    /** A website that the panel could not make has no container on the server. */
    public static function refuseFailed(Website $website): void
    {
        if ($website->status === WebsiteStatus::Failed) {
            throw ValidationException::withMessages(['website' => 'The panel could not make this website. Use "Try again" on the website first, or delete the website.']);
        }
    }

    /** FR-204: start, stop and restart. */
    public function power(Request $request, string $id): JsonResponse
    {
        $website = $this->findWebsite($request, $id);
        $data = $request->validate(['action' => ['required', Rule::in(['start', 'stop', 'restart'])]]);
        self::refuseFailed($website);
        if ($data['action'] !== 'stop') {
            $this->refuseSuspended($website->customer);
        }
        $website->update(['status' => match ($data['action']) {
            'start' => WebsiteStatus::Starting,
            'stop' => WebsiteStatus::Stopping,
            'restart' => $website->status,
        }]);
        $job = $this->jobs->dispatch($website->server, AgentAction::SetWebsitePower, ['websiteId' => $website->id, 'unixUser' => $website->unix_user, 'power' => $data['action']], ucfirst($data['action'])." {$website->name}", $website);
        Audit::record($request, ucfirst($data['action']).' website', $website->name, $website->customer_id);

        return response()->json(['job' => new JobResource($job)], 202);
    }

    /**
     * Moves a website to a different server. Only an administrator can do this. The website
     * keeps its ID, its Unix user, its domains, its databases and its network name.
     *
     * 1. The new server makes the Unix user of the website, and waits for the files.
     * 2. The old server stops the website, turns off SFTP, and sends the files through the
     *    tunnel between the two servers.
     * 3. The new server starts the website with its SFTP keys and its cron jobs. Then the panel
     *    records the new server and changes the DNS records in its zones, and the old server
     *    removes its copy (JobOutcome).
     *
     * The website does not operate while its files go to the new server. Its databases stay
     * on their database servers: the website connects to a database server on a different
     * server through a network.
     */
    public function move(Request $request, string $id): JsonResponse
    {
        abort_unless($request->user()->isAdministrator(), 403, 'Only an administrator can move a website.');
        $data = $request->validate(['serverId' => ['required', 'string', 'exists:servers,id']]);
        $website = $this->findWebsite($request, $id);
        $to = Server::findOrFail($data['serverId']);
        $from = $website->server;
        if (! in_array($website->status, [WebsiteStatus::Running, WebsiteStatus::Stopped], true)) {
            throw ValidationException::withMessages(['website' => 'Only a website that runs or that is stopped can move. Wait until its current change is complete.']);
        }
        if ($to->id === $from->id) {
            throw ValidationException::withMessages(['serverId' => "The website is on the server {$to->name}. Select a different server."]);
        }
        if (! in_array('web', $to->roles, true)) {
            throw ValidationException::withMessages(['serverId' => 'Select a server with the web role.']);
        }
        if ($to->state !== 'healthy' || $from->state !== 'healthy') {
            throw ValidationException::withMessages(['serverId' => 'The two servers must be healthy. Wait until the agents report again.']);
        }
        foreach ([$from, $to] as $server) {
            if (! Networks::supports($server) || ! $server->mesh_moves || Mesh::tunnelAddress($server) === null) {
                throw ValidationException::withMessages(['serverId' => "The agent on the server {$server->name} cannot move websites. Update the agent of the server, then try again."]);
            }
        }
        // Only the websites of its networks connect to a private website, and a worker needs
        // the start command (store).
        if (! $website->isPublic() && ! Networks::supportsWebsites($to)) {
            throw ValidationException::withMessages(['serverId' => "The agent on the server {$to->name} did not report that it can operate a ".Website::KIND_NAMES[$website->kind].'. Update the agent of the server, then try again.']);
        }
        self::refuseImageOnServer($website->image, $to, 'serverId');
        Networks::checkWebsiteMove($website, $to);
        if ($moving = BackupController::movingServerOf($website)) {
            DatabaseServers::refuseMoving($moving, 'website');
        }
        // A job of the website that is not complete goes to the old server. The job that makes
        // a staging copy reads the files of the website on the old server.
        $copies = Website::where('staging_of', $website->id)->select('id');
        if (AgentJob::where(fn ($q) => $q->where('website_id', $website->id)->orWhereIn('website_id', $copies))->whereIn('state', [JobState::Queued->value, JobState::Running->value])->exists()) {
            throw ValidationException::withMessages(['website' => 'A change of this website is in progress. Wait until it is complete.']);
        }
        // An import sends the next parts of its websites to the server of the import.
        if (Import::where(['customer_id' => $website->customer_id, 'server_id' => $website->server_id])->whereIn('status', [Import::STARTING, Import::RUNNING])->exists()) {
            throw ValidationException::withMessages(['website' => 'An import of this customer is in progress on this server. Wait until it is complete.']);
        }

        // The secret of this move. Only the two agents get it.
        $token = bin2hex(random_bytes(32));
        $stopped = $website->status === WebsiteStatus::Stopped;
        // A transfer can give the website to a different customer at the same time. The jobs
        // of the move have the customer of the website.
        DB::transaction(function () use ($website, $to) {
            WebsiteTransfer::refuseNewCustomer($website);
            $website->update(['status' => WebsiteStatus::Moving, 'moving_to_server_id' => $to->id]);
        });
        // The tunnel between the two servers. A refresh starts the jobs that make it.
        $fromAddress = Mesh::addressFor($from);
        $toAddress = Mesh::addressFor($to);
        Mesh::refreshLater();
        $receive = $this->jobs->dispatch($to, AgentAction::ReceiveWebsite, JobDispatcher::websitePayload($website) + [
            'from' => $fromAddress,
            'token' => $token,
            'timeoutSeconds' => self::MOVE_TIMEOUT,
            // A website that is stopped stays stopped on the new server.
            'stopped' => $stopped,
            'sftpEnabled' => (bool) $website->sftp_enabled,
            'sftpKeys' => $website->sftp_keys ?? [],
            'sftpShell' => (bool) $website->sftp_shell,
            'cronJobs' => $website->cronJobs()->get()->map(fn (CronJob $c) => CronJobController::payload($c))->all(),
            // A blocked website stays blocked on the new server from its first route.
            'bandwidthBlocked' => (bool) $website->bandwidth_blocked,
        ], "Receive website {$website->name} from {$from->name}", $website);
        $send = $this->jobs->dispatch($from, AgentAction::SendWebsite, [
            'websiteId' => $website->id,
            'unixUser' => $website->unix_user,
            'to' => $toAddress,
            'token' => $token,
            'stopped' => $stopped,
        ], "Send website {$website->name} to {$to->name}", $website);
        Audit::record($request, 'Moved website', "{$website->name} from {$from->name} to {$to->name}", $website->customer_id);

        return response()->json([
            'website' => new WebsiteResource($website->fresh(['image', 'domains', 'server'])),
            'jobs' => [new JobResource($receive), new JobResource($send)],
        ], 202);
    }

    /** The time in seconds in which the old server must connect to the new server. */
    public const MOVE_TIMEOUT = 900;

    /** FR-205: make a staging copy in one action. */
    public function staging(Request $request, string $id): JsonResponse
    {
        $source = $this->findWebsite($request, $id);
        $this->refuseSuspended($source->customer);
        PlanFeatures::requireFor($source, 'staging');
        Apps::refuseStaging($source);
        if (! $source->isPublic()) {
            throw ValidationException::withMessages(['website' => 'The panel makes a staging copy only of a website with a domain.']);
        }
        // Adversarial review, finding X1-03: the copy has new databases, and the answer has
        // their passwords.
        abort_if($source->databases()->exists() && ! $request->user()->tokenCan('databases:write'), 403,
            'This website has databases. A staging copy needs a token with the scope databases:write.');
        if ($source->status === WebsiteStatus::Failed) {
            throw ValidationException::withMessages(['website' => 'This website failed. Repair the website before you make a staging copy.']);
        }
        $name = 'staging.'.preg_replace('/^www\./', '', $source->name);
        if (! preg_match(self::DOMAIN, $name)) {
            throw ValidationException::withMessages(['name' => "The name {$name} of the staging copy is not a valid domain."]);
        }
        if (Website::where('name', $name)->exists()) {
            throw ValidationException::withMessages(['name' => "{$name} exists."]);
        }
        // The agent of the server of the website makes the copy. It cannot copy a database
        // that is in a database server on a different server.
        if ($source->databases()->whereHas('databaseServer', fn ($q) => $q->where('server_id', '!=', $source->server_id))->exists()) {
            throw ValidationException::withMessages(['website' => 'This website has a database in a database server on a different server. The panel cannot make a staging copy of such a website yet.']);
        }
        $proved = DomainController::checkName($this->domains, $name, $source->customer_id, $request);
        $domain = DomainController::newDomain($this->domains, $request, $source->customer_id, $name, DomainKind::Primary, $proved);
        // The copy and its databases are one transaction: when a database server has no space
        // for the copies, the panel makes nothing.
        [$copy, $copies, $users, $credentials, $servers, $wordpress] = DB::transaction(function () use ($source, $name, $domain) {
            // A transfer can give the website to a different customer at the same time.
            WebsiteTransfer::lockCustomerOf($source);
            // CF-09: a staging copy is a website, so the plan limit applies.
            self::checkWebsiteLimit($source->customer);
            // Audit finding R7: the copy has no SFTP account on the server, so it does not get
            // the SFTP settings of the source. The owner turns SFTP on for the copy.
            // replicate() also gives the copy the loaded relations of the source. With the domains
            // of the source, the agent got the copy with the names of the live website: the edge
            // proxy made a route for the live names to the copy, and it refused the certificate
            // rule of a copy with a local name. Thus the copy starts with no relations.
            // Adversarial review, finding A2-11: the copy does not get the counters and the
            // flags of the source, for example the bandwidth block, and the limits that the
            // server does not apply to the source: the agent reports the copy. The member
            // address of the source is unique: the copy gets its own address when it joins a
            // network.
            $copy = $source->replicate(['usage', 'managed_by_terraform', 'sftp_enabled', 'sftp_keys', 'sftp_shell', 'bandwidth_month', 'bandwidth_bytes', 'bandwidth_blocked', 'limits_not_applied',
                'stopped_by_suspension', 'sftp_closed_by_suspension', 'previous_image_id', 'previous_image_tag', 'mesh_address'])->withoutRelations();
            $copy->fill([
                'name' => $name,
                'application' => "Staging copy of {$source->name}",
                'unix_user' => self::unixUser($name),
                'status' => WebsiteStatus::Starting,
                'staging_of' => $source->id,
                // The agent has no visitor statistics for the copy.
                'visitor_stats' => false,
                'managed_by_terraform' => false,
                // The environment "staging" of the project of the website (docs/projects.md).
                'project_environment_id' => Projects::environmentForStaging($source),
            ])->save();
            $copy->domains()->create($domain);
            // The copy gets the variables of the source, also its references to secret managers.
            Secrets::copyRefs($source, $copy);
            [$copies, $users, $credentials, $servers] = $this->copyDatabases($source, $copy);

            // FR-206: a WordPress site of the source connects to its database copy in the copy.
            return [$copy, $copies, $users, $credentials, $servers, WordPress::prepareCopy($source, $copy, $users)];
        });
        $payload = JobDispatcher::websitePayload($copy) + [
            'copyFrom' => $source->id,
            'copyFromUnixUser' => $source->unix_user,
            // FR-205: the copy has its own databases and its own user. It never uses the
            // databases of the live website.
            'copyDatabases' => $copies,
            'copyUsers' => $users,
            // The database servers of the copies.
            'databaseServers' => array_map(fn (DatabaseServer $s) => $s->forAgent(), $servers),
            ...($wordpress ? ['copyWordpress' => $wordpress] : []),
        ];
        $job = $this->jobs->dispatch($copy->server, AgentAction::CreateWebsite, $payload, "Make staging copy of {$source->name}", $copy);
        // The passwords are in the payload for the agent only. The panel removes them when the job ends.
        Audit::record($request, 'Made staging copy', "{$source->name} → {$name}", $source->customer_id);

        return response()->json([
            'website' => new WebsiteResource($copy->fresh(['image', 'domains', 'server'])),
            // Shown once. The application of the copy needs these values in place of the live ones.
            'databaseCredentials' => $credentials,
            // The database and the user that the agent sets in wp-config.php of the copy.
            ...($wordpress ? ['wordpress' => $wordpress] : []),
            'job' => new JobResource($job),
        ], 202);
    }

    /**
     * FR-205: each database of the source gets a copy with the prefix of the copy. Each copy is
     * in the database server of its source database, and each database server gets one new
     * user with read-write access to the copies in it.
     *
     * The caller runs this in a transaction.
     *
     * @return array{0: list<array>, 1: list<array>, 2: list<array>, 3: list<DatabaseServer>}
     */
    private function copyDatabases(Website $source, Website $copy): array
    {
        $copies = $users = $credentials = $servers = [];
        $from = DatabaseNames::prefix($source);
        $to = DatabaseNames::prefix($copy);
        // A website connects to a database server of a pack engine by its member name.
        $connection = fn (string $engine, DatabaseServer $server) => [
            ...(DatabaseEngines::isPack($engine) ? DatabaseServers::connection($copy, $server) : ['host' => DatabaseServer::HOSTS[$engine], 'port' => $server->port]),
            'databaseServerId' => $server->id,
        ];
        $all = $source->databases()->with('databaseServer')->orderBy('name')->get();
        // The plan of each database server gives the number of its databases.
        foreach ($all->groupBy('database_server_id') as $databases) {
            $servers[] = $databases[0]->databaseServer;
            DatabaseServers::checkSpace($databases[0]->databaseServer, $databases->count());
        }
        foreach ($all->whereIn('engine', DatabaseEngines::withUsers())->groupBy('engine') as $engine => $ofEngine) {
            $number = 0;
            // The database servers in the sequence of their ports: the first database server of
            // an engine has the user "app". The next ones have "app2", "app3", and so on.
            foreach ($ofEngine->groupBy('database_server_id')->sortBy(fn ($databases) => $databases[0]->databaseServer->port) as $databases) {
                $server = $databases[0]->databaseServer;
                $number++;
                $user = $copy->databaseUsers()->create(['engine' => $engine, 'name' => $to.'app'.($number > 1 ? $number : ''), 'access' => 'website', 'database_server_id' => $server->id]);
                $password = Input::databasePassword();
                $names = [];
                foreach ($databases as $database) {
                    $name = $to.substr($database->name, strlen($from));
                    // The agent makes the extensions of the source in the copy.
                    $new = $copy->databases()->create(['engine' => $engine, 'name' => $name, 'database_server_id' => $server->id, 'extensions' => $database->extensions]);
                    $user->databases()->attach($new->id, ['privileges' => 'readwrite']);
                    $copies[] = ['engine' => $engine, 'from' => $database->name, 'to' => $name, 'fromServer' => $server->id, 'toServer' => $server->id];
                    $names[] = $name;
                }
                $users[] = ['engine' => $engine, 'name' => $user->name, 'password' => $password, 'databaseServer' => $server->id];
                $credentials[] = ['engine' => $engine, 'user' => $user->name, 'password' => $password, 'databases' => $names] + $connection($engine, $server);
            }
        }
        // Valkey: the data of a cache is for one website. The copy gets a new, empty Valkey
        // database for each Valkey database of the source, in the same database server, with
        // its own user and password. For the agent, a copy user of the engine Valkey is that
        // database.
        foreach ($all->where('engine', Database::VALKEY) as $database) {
            $server = $database->databaseServer;
            $name = $to.substr($database->name, strlen($from));
            $new = $copy->databases()->create(['engine' => Database::VALKEY, 'name' => $name, 'database_server_id' => $server->id]);
            $user = $copy->databaseUsers()->create(['engine' => Database::VALKEY, 'name' => $name, 'access' => 'website', 'database_server_id' => $server->id]);
            $user->databases()->attach($new->id, ['privileges' => 'readwrite']);
            $password = Input::databasePassword();
            $users[] = ['engine' => Database::VALKEY, 'name' => $name, 'password' => $password, 'databaseServer' => $server->id];
            $credentials[] = ['engine' => Database::VALKEY, 'user' => $name, 'password' => $password, 'databases' => [$name]] + $connection(Database::VALKEY, $server);
        }

        return [$copies, $users, $credentials, collect($servers)->unique('id')->sortBy([['engine', 'asc'], ['port', 'asc']])->values()->all()];
    }

    /**
     * CF-09: the plan limits the number of websites of a customer. The caller runs this in a
     * transaction. The locks on the rows of the customer and of the resellers above it stop two
     * requests from passing at the same time. A staging copy and a preview are websites of the
     * plan too. $new is the number of the new websites, for example of a stack file.
     *
     * @throws ValidationException
     */
    public static function checkWebsiteLimit(Customer $customer, int $new = 1, string $field = 'name'): void
    {
        $customer = Customer::lockForLimits($customer->id);
        if ($customer->websites()->count() + $new > $customer->plan->websites) {
            throw ValidationException::withMessages([$field => "The {$customer->plan->name} plan allows {$customer->plan->websites} websites."]);
        }
        // Audit finding R6: the total of a reseller applies when the reseller makes a website for itself.
        if ($customer->role === 'reseller' && Website::whereIn('customer_id', $customer->treeIds())->count() + $new > $customer->plan->websites) {
            throw ValidationException::withMessages([$field => "The {$customer->plan->name} plan allows {$customer->plan->websites} websites in total, for you and your customers."]);
        }
        // R-07: the websites of the customers below a reseller count against the plan of the reseller.
        // Only the direct reseller is the provider of the customer. The message does not show the
        // plan of a reseller above it.
        foreach ($customer->ancestors()->load('plan') as $reseller) {
            if (Website::whereIn('customer_id', $reseller->treeIds())->count() + $new > $reseller->plan->websites) {
                throw ValidationException::withMessages([$field => $reseller->id === $customer->reseller_id
                    ? "The {$reseller->plan->name} plan of your provider allows {$reseller->plan->websites} websites in total."
                    : 'Your provider has no space for more websites.']);
            }
        }
    }

    /**
     * Refuses an image that is not for a new website of the customer: an image of the panel
     * itself, a container image of a different customer, or a custom image of an administrator
     * for a user who is not an administrator.
     *
     * @throws ValidationException
     */
    public static function refuseImage(Image $image, Customer $customer, User $user, string $field): void
    {
        // Adversarial review, finding X1-12: the images of the panel itself are not for websites.
        if ($image->family === 'edge') {
            throw ValidationException::withMessages([$field => 'Select an image for websites.']);
        }
        ContainerImages::refuseUse($image, $customer, $user, $field);
        if (! $user->isAdministrator() && $image->custom && ! $image->ofCustomer()) {
            throw ValidationException::withMessages([$field => 'Select an official image.']);
        }
    }

    /**
     * Makes the record of a new website with the defaults of its image and its plan. The caller
     * runs this in a transaction, checks the plan limit, and sends the job CreateWebsite.
     *
     * With the key "installCommand", the website gets the install command of the user ("" for
     * none). Without the key, it gets the default of the image.
     *
     * @param  array{command?: ?string, installCommand?: ?string, documentRoot?: string, application?: ?string, environment?: array<string, string>, projectEnvironmentId?: ?string, domain?: ?array}  $options
     */
    public static function newWebsite(Customer $customer, Plan $plan, Image $image, Server $server, string $kind, string $name, string $unixUser, array $options): Website
    {
        // The usual commands of the family, when the user gave none.
        $defaults = $image->appDefaults();
        $install = array_key_exists('installCommand', $options) ? trim((string) $options['installCommand']) : ($defaults['install'] ?? '');
        $website = Website::create([
            'name' => $name,
            'kind' => $kind,
            'command' => isset($options['command']) ? trim($options['command']) : ($defaults['command'] ?? null),
            'install_command' => $defaults && $install !== '' ? $install : null,
            // A Node.js or Python website runs from its application directory: /app.
            ...($defaults ? ['document_root' => '.'] : []),
            ...(isset($options['documentRoot']) && ! $defaults ? ['document_root' => $options['documentRoot']] : []),
            'application' => $options['application'] ?? '',
            'customer_id' => $customer->id,
            'server_id' => $server->id,
            'plan_id' => $plan->id,
            'image_id' => $image->id,
            'unix_user' => $unixUser,
            'status' => WebsiteStatus::Starting,
            // The database drivers are on from the start: most PHP applications need one.
            'extensions' => $image->isPhp() ? array_values(array_intersect(self::DEFAULT_EXTENSIONS, $plan->php_extensions)) : [],
            'php_ini' => $image->isPhp() ? ['memory_limit' => '256M', 'upload_max_filesize' => '64M', 'max_execution_time' => '60'] : [],
            'limits' => $plan->limits,
            ...(isset($options['environment']) ? ['environment' => $options['environment'] ?: null] : []),
            ...(isset($options['projectEnvironmentId']) ? ['project_environment_id' => $options['projectEnvironmentId']] : []),
        ]);
        if (! empty($options['domain'])) {
            $website->domains()->create($options['domain']);
        }

        return $website;
    }

    /**
     * The image of a pack operates only on a server whose agent loaded the pack.
     *
     * @throws ValidationException
     */
    public static function refuseImageOnServer(Image $image, Server $server, string $field): void
    {
        if ($server->canRun($image)) {
            return;
        }
        $what = $image->isPhp() ? "the pack {$image->pack?->name}" : "the runtime {$image->family}";
        throw ValidationException::withMessages([$field => "The agent on the server {$server->name} does not have {$what} yet. The panel sends the packs to each web server: wait for the server to load the pack, or select a different server."]);
    }

    /**
     * CF-07: an administrator, or the reseller of the customer, can select the plan. R-07: a
     * reseller can select only the plans that the administrator set for it, and the plans that
     * it made.
     */
    public static function canChoosePlan(User $user, Customer $customer, string $planId): bool
    {
        return $user->isAdministrator() || ($user->role === Role::Reseller && $customer->reseller_id !== null && $customer->reseller_id === $user->customer_id
            && in_array($planId, $user->customer->givablePlanIds(), true));
    }

    /** A Unix user name: up to 8 letters from the domain, then 4 random characters. */
    public static function unixUser(string $domain): string
    {
        $base = substr(preg_replace('/[^a-z0-9]/', '', explode('.', $domain)[0]), 0, 8) ?: 'site';
        if (ctype_digit($base[0])) {
            $base = 's'.$base;
        }
        // Adversarial review, finding X2-03: the names that start with "adminer_" and
        // "plugin_" are for the containers of the panel. No two containers have one Unix user.
        if (in_array($base, ['adminer', 'plugin', 'cf', 'db', 'root'], true)) {
            $base = 's'.substr($base, 0, 7);
        }
        do {
            $name = $base.'_'.strtolower(Str::random(4));
        } while (Website::where('unix_user', $name)->exists() || DatabaseTool::where('unix_user', $name)->exists() || Plugin::where('unix_user', $name)->exists());

        return $name;
    }
}
