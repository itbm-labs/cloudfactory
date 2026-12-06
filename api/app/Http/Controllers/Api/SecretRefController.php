<?php

namespace App\Http\Controllers\Api;

use App\Enums\AgentAction;
use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Models\AgentJob;
use App\Models\Customer;
use App\Models\GitSource;
use App\Models\Project;
use App\Models\ProjectEnvironment;
use App\Models\SecretAccount;
use App\Models\SecretRef;
use App\Models\Website;
use App\Services\Audit;
use App\Services\JobDispatcher;
use App\Services\Previews;
use App\Services\Projects\Projects;
use App\Services\Projects\Variables;
use App\Services\Secrets\Secrets;
use App\Services\Storage\StorageWebsites;
use App\Services\WebsiteTransfer;
use App\Validation\Input;
use App\Validation\InputRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The environment variables whose values are in a secret manager (docs/secret-managers.md), of
 * a website, of a project and of an environment of a project. The API gives where each value
 * is: the account, the path and the key. It never gives a value.
 *
 * A member with a list of websites cannot change the references. A reference can read each
 * secret that the account can read, so the member could read the secrets of the other
 * websites of the account.
 */
class SecretRefController extends Controller
{
    use Concerns;

    /** The longest key of a secret. */
    private const KEY = '/^[^\p{C}\/]{1,255}$/u';

    public function __construct(private JobDispatcher $jobs, private Projects $projects) {}

    /** The references of a website. */
    public function index(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->findWebsite($request, $websiteId);

        return response()->json(['data' => Secrets::listOf($website)]);
    }

    /**
     * Sets and removes references of a website. A reference replaces the value with the same
     * name. The website gets a new container with no stop when its variables change.
     */
    public function website(Request $request, string $websiteId): JsonResponse
    {
        abort_if((bool) $request->user()->limited_websites, 403, Secrets::LIMITED);
        $website = $this->findWebsite($request, $websiteId);
        WebsiteController::refuseFailed($website);
        // A preview with the variables of its website gets its references too (docs/projects.md).
        Previews::refuseVariableChange($website);
        $jobs = $this->change($request, $website, $website->customer, collect([$website]), 'Changed secret references', $website->name);

        return response()->json(['data' => Secrets::listOf($website), 'job' => isset($jobs[0]) ? new JobResource($jobs[0]) : null], $jobs ? 202 : 200);
    }

    /** Sets and removes references of a project, as website() does. */
    public function project(Request $request, string $id): JsonResponse
    {
        $project = $this->findProject($request, $id);
        $websites = Website::whereIn('project_environment_id', $project->environments()->pluck('id'))->get();
        $jobs = $this->change($request, $project, $project->customer, $websites, 'Changed project secret references', $project->name);

        return response()->json(['project' => Projects::present($project->fresh()), 'jobs' => JobResource::collection($jobs)], $jobs ? 202 : 200);
    }

    /** Sets and removes references of an environment of a project, as website() does. */
    public function environment(Request $request, string $id): JsonResponse
    {
        $environment = ProjectEnvironment::with('project.customer')->findOrFail($id);
        abort_unless($request->user()->canSeeCustomer($environment->project->customer_id), 404, 'The environment does not exist.');
        $jobs = $this->change($request, $environment, $environment->project->customer, $environment->websites()->get(),
            'Changed project secret references', "{$environment->project->name} ({$environment->name})");

        return response()->json(['project' => Projects::present($environment->project->fresh()), 'jobs' => JobResource::collection($jobs)], $jobs ? 202 : 200);
    }

    /**
     * Sets and removes references of the secrets of the build commands of a website. A
     * reference replaces the secret with the same name. The next deploy reads the values.
     */
    public function deploy(Request $request, string $websiteId): JsonResponse
    {
        abort_if((bool) $request->user()->limited_websites, 403, Secrets::LIMITED);
        $website = $this->findWebsite($request, $websiteId);
        WebsiteController::refuseFailed($website);
        Previews::refuseChange($website);
        $source = GitSource::where('website_id', $website->id)->first();
        abort_unless($source !== null, 404, 'This website has no Git source.');
        $changes = $this->validated($request, $source, (string) $website->customer_id, 'secretName');
        DB::transaction(function () use ($website, $source, $changes) {
            // The account must be of the customer of the website. A transfer of the website can
            // give it a different customer at the same time (WebsiteTransfer).
            WebsiteTransfer::refuseNewCustomer($website, 'references');
            $column = Secrets::ownerColumn($source);
            foreach ($changes as $name => $ref) {
                if ($ref === null) {
                    SecretRef::where($column, $source->id)->where('name', $name)->delete();
                } else {
                    SecretRef::updateOrCreate([$column => $source->id, 'name' => $name], $ref);
                }
            }
            // A reference replaces the secret with the same name.
            $secrets = array_diff_key($source->secrets ?? [], array_filter($changes));
            if ($secrets !== ($source->secrets ?? [])) {
                $source->update(['secrets' => $secrets]);
            }
            $total = count($secrets + Secrets::refsOf($source));
            if ($total > InputRules::MAX_DEPLOY_SECRETS) {
                throw ValidationException::withMessages(['references' => 'A website can have '.InputRules::MAX_DEPLOY_SECRETS." secrets. It would have {$total}. Remove some first."]);
            }
        });
        Audit::record($request, 'Changed deploy secret references', $website->name.': '.implode(', ', array_keys($changes)), $website->customer_id);

        return response()->json(['data' => Secrets::listOf($source)]);
    }

    /**
     * Reads the secrets again: the website gets a new container with no stop and the current
     * values. Use it after a change in the secret manager.
     */
    public function apply(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->findWebsite($request, $websiteId);
        WebsiteController::refuseFailed($website);
        $this->refuseSuspended($website->customer);
        $job = $this->jobs->dispatch($website->server, AgentAction::SetRuntime, JobDispatcher::websitePayload($website), 'Apply secrets', $website);
        Audit::record($request, 'Applied secrets', $website->name, $website->customer_id);

        return response()->json(['job' => new JobResource($job)], 202);
    }

    private function findProject(Request $request, string $id): Project
    {
        $project = Project::with('customer')->findOrFail($id);
        abort_unless($request->user()->canSeeCustomer($project->customer_id), 404, 'The project does not exist.');

        return $project;
    }

    /**
     * Applies the changes in one transaction: the panel compares the variables of each website
     * before and after, checks the totals and sends the jobs.
     *
     * @param  iterable<Website>  $websites  the websites that get the variables of the owner
     * @return list<AgentJob>
     */
    private function change(Request $request, Website|Project|ProjectEnvironment $owner, ?Customer $customer, iterable $websites, string $action, string $target): array
    {
        $changes = $this->validated($request, $owner, (string) $customer?->id);
        $jobs = DB::transaction(function () use ($owner, $customer, $websites, $changes) {
            // As deploy(). A project stays with its customer.
            if ($owner instanceof Website) {
                WebsiteTransfer::refuseNewCustomer($owner, 'references');
            }
            $before = [];
            foreach ($websites as $website) {
                $before[$website->id] = Variables::forWebsite($website);
            }
            $this->save($owner, $changes);
            if ($owner instanceof Website) {
                // The storage of the website sets its own variables (docs/storage.md#the-variables).
                StorageWebsites::checkVariables($owner, array_filter($changes), 'references');
            }
            $rows = [];
            foreach (Website::with(['image', 'domains', 'server', 'projectEnvironment.project'])->whereIn('id', array_keys($before))->get() as $website) {
                $rows[] = [$website, $before[$website->id], Variables::forWebsite($website)];
            }
            Projects::checkCounts($rows, 'references');
            Projects::refuseMoving($rows);
            if ($customer) {
                Projects::refuseSuspended($customer, $rows);
            }

            return $this->projects->apply($rows, 'Apply secret references');
        });
        Audit::record($request, $action, $target.': '.implode(', ', array_keys($changes)), $customer?->id);

        return $jobs;
    }

    /**
     * The validated changes: a reference for each name, or null to remove the reference.
     *
     * @return array<string, array{secret_account_id: string, path: string, key: string}|null>
     *
     * @throws ValidationException
     */
    private function validated(Request $request, Website|Project|ProjectEnvironment|GitSource $owner, string $customerId, string $nameRule = 'envName'): array
    {
        $data = $request->validate([
            'references' => ['present', 'array', 'max:'.InputRules::MAX_ENVIRONMENT_VARIABLES],
            'references.*' => ['nullable', 'array'],
        ]);
        $accounts = [];
        $changes = [];
        foreach ($data['references'] as $name => $spec) {
            $name = (string) $name;
            if (! Input::valid($nameRule, $name)) {
                throw ValidationException::withMessages(["references.{$name}" => InputRules::MESSAGES[$nameRule]]);
            }
            if ($spec === null) {
                $changes[$name] = null;

                continue;
            }
            $accountId = $spec['accountId'] ?? null;
            $path = $spec['path'] ?? '';
            $key = $spec['key'] ?? null;
            if (! is_string($accountId) || ! is_string($path) || ! is_string($key)) {
                throw ValidationException::withMessages(["references.{$name}" => 'Enter the account, the path and the key of the secret.']);
            }
            // Only an account of the same customer: the reference reads with its credentials.
            $account = $accounts[$accountId] ??= SecretAccount::find($accountId);
            if (! $account || ! $account->usableBy($customerId) || ! $request->user()->canSeeCustomer($account->customer_id)) {
                throw ValidationException::withMessages(["references.{$name}.accountId" => 'Select a secret manager account of the customer of this '.self::ownerName($owner).'.']);
            }
            $path = trim($path);
            $refusal = Secrets::driver($account->kind)->refusePath($path);
            if ($refusal !== null) {
                throw ValidationException::withMessages(["references.{$name}.path" => $refusal]);
            }
            $key = trim($key);
            if (preg_match(self::KEY, $key) !== 1) {
                throw ValidationException::withMessages(["references.{$name}.key" => 'Enter the key of the secret on one line, with up to 255 characters and no "/".']);
            }
            $changes[$name] = ['secret_account_id' => $account->id, 'path' => $path, 'key' => $key];
        }

        return $changes;
    }

    /**
     * Keeps the changes. A reference replaces the value with the same name of the owner.
     *
     * @param  array<string, array{secret_account_id: string, path: string, key: string}|null>  $changes
     */
    private function save(Website|Project|ProjectEnvironment $owner, array $changes): void
    {
        $column = Secrets::ownerColumn($owner);
        foreach ($changes as $name => $ref) {
            if ($ref === null) {
                SecretRef::where($column, $owner->getKey())->where('name', $name)->delete();

                continue;
            }
            SecretRef::updateOrCreate([$column => $owner->getKey(), 'name' => $name], $ref);
        }
        $values = $owner->variables();
        $kept = array_diff_key($values, array_filter($changes));
        if ($kept !== $values) {
            $owner->update(['environment' => $kept ?: null]);
        }
    }

    private static function ownerName(Website|Project|ProjectEnvironment|GitSource $owner): string
    {
        return match (true) {
            $owner instanceof Website, $owner instanceof GitSource => 'website',
            $owner instanceof Project => 'project',
            default => 'environment',
        };
    }
}
