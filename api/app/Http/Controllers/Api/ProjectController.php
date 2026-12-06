<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Http\Resources\WebsiteResource;
use App\Models\AgentJob;
use App\Models\Customer;
use App\Models\DatabaseServer;
use App\Models\Preview;
use App\Models\Project;
use App\Models\ProjectEnvironment;
use App\Models\Website;
use App\Services\Audit;
use App\Services\Previews;
use App\Services\Projects\Projects;
use App\Services\Projects\Variables;
use App\Services\Secrets\Secrets;
use App\Services\WebsiteTransfer;
use App\Validation\Input;
use App\Validation\InputRules;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Projects (docs/projects.md). A project of a customer groups websites and database servers in
 * environments, for example "production", "staging" and "preview". The project and each
 * environment have shared environment variables. A website gets the variables of its project,
 * then of its environment, then its own. The API gives the names of the variables, never the
 * values.
 */
class ProjectController extends Controller
{
    use Concerns;

    public function __construct(private Projects $projects) {}

    /** The projects of the customers that the user can see. */
    private function visible(Request $request): Builder
    {
        $ids = $request->user()->visibleCustomerIds();

        return Project::query()->when($ids !== null, fn (Builder $q) => $q->whereIn('customer_id', $ids));
    }

    private function find(Request $request, string $id): Project
    {
        return $this->visible($request)->with('customer')->findOrFail($id);
    }

    private function findEnvironment(Request $request, string $id): ProjectEnvironment
    {
        $environment = ProjectEnvironment::with('project.customer')->findOrFail($id);
        // The same check as for the project: a user sees only the projects of its customers.
        abort_unless($request->user()->canSeeCustomer($environment->project->customer_id), 404, 'The environment does not exist.');

        return $environment;
    }

    public function index(Request $request): JsonResponse
    {
        $request->validate(['customerId' => ['nullable', 'string']]);
        $projects = $this->visible($request)
            ->when($request->query('customerId'), fn ($q, $id) => $q->where('customer_id', $id))
            ->with(['environments.websites', 'environments.databaseServers'])
            ->orderBy('name')->orderBy('id')->get();

        return response()->json(['data' => $projects->map(fn (Project $p) => Projects::present($p))->values()]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(Projects::present($this->find($request, $id)));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', 'regex:/^[^\p{C}]+$/u'],
            'description' => ['sometimes', 'nullable', 'string', 'max:200'],
            'customerId' => ['nullable', 'string'],
            // The names of the environments. With none, the project has the environment "production".
            'environments' => ['sometimes', 'array', 'min:1', 'max:'.Project::MAX_ENVIRONMENTS],
            'environments.*' => ['string', 'distinct', 'regex:'.ProjectEnvironment::NAME],
        ], ['name.regex' => 'Enter the name on one line.', 'environments.*.regex' => self::NAME_MESSAGE]);
        $user = $request->user();
        $customerId = $data['customerId'] ?? $user->customer_id;
        // An administrator can see each customer, also a customer that does not exist.
        $customer = $customerId && $user->canSeeCustomer($customerId) ? Customer::find($customerId) : null;
        if (! $customer) {
            throw ValidationException::withMessages(['customerId' => 'Select a customer that you control.']);
        }
        if (Project::where(['customer_id' => $customer->id, 'name' => $data['name']])->exists()) {
            throw ValidationException::withMessages(['name' => 'This customer has a project with this name.']);
        }
        $project = DB::transaction(function () use ($data, $customer) {
            $project = Project::create(['customer_id' => $customer->id, 'name' => $data['name'], 'description' => $data['description'] ?? '']);
            foreach ($data['environments'] ?? Project::DEFAULT_ENVIRONMENTS as $name) {
                $project->environments()->create(['name' => $name]);
            }

            return $project;
        });
        Audit::record($request, 'Created project', $project->name, $customer->id);

        return response()->json(Projects::present($project->fresh()), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $project = $this->find($request, $id);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:60', 'regex:/^[^\p{C}]+$/u', Rule::unique('projects')->where('customer_id', $project->customer_id)->ignore($project->id)],
            'description' => ['sometimes', 'nullable', 'string', 'max:200'],
        ], ['name.regex' => 'Enter the name on one line.', 'name.unique' => 'This customer has a project with this name.']);
        if (array_key_exists('description', $data)) {
            $data['description'] = (string) $data['description'];
        }
        $project->update($data);
        Audit::record($request, 'Changed project', $project->name, $project->customer_id);

        return response()->json(Projects::present($project->fresh()));
    }

    /**
     * Removes the project and its environments. The websites and the database servers stay:
     * they are then in no project. A website that loses shared variables gets a new container.
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $project = $this->find($request, $id);
        $jobs = DB::transaction(function () use ($project) {
            $changes = Projects::changes($project, $project->environments, [], array_fill_keys($project->environments->pluck('id')->all(), []));
            $this->leave($project->environments->pluck('id')->all());
            $project->delete();

            return $this->applyWithPreviews($project->customer, self::refreshed($changes), 'environment');
        });
        Audit::record($request, 'Removed project', $project->name, $project->customer_id);

        return response()->json(['jobs' => JobResource::collection($jobs)], $jobs ? 202 : 200);
    }

    /**
     * Sets and removes the shared variables of the project. A value of null removes the variable.
     * Each website of the project whose variables change gets a new container, with no stop.
     */
    public function environment(Request $request, string $id): JsonResponse
    {
        $project = $this->find($request, $id);
        $input = self::variables($request);
        $new = Variables::change($project->variables(), $input);
        if ($new === $project->variables()) {
            return response()->json(['project' => Projects::present($project), 'jobs' => []]);
        }
        $jobs = DB::transaction(function () use ($project, $new, $input) {
            $changes = Projects::changes($project, $project->environments, Variables::of($project, $new));
            Projects::checkCounts($changes);
            Projects::refuseMoving($changes);
            Projects::refuseSuspended($project->customer, $changes);
            $project->update(['environment' => $new ?: null]);
            // A value replaces the reference with the same name (docs/secret-managers.md).
            Secrets::dropRefs($project, $input);

            return $this->projects->apply($changes, 'Apply project variables');
        });
        Audit::record($request, 'Changed project variables', $project->name.': '.implode(', ', array_keys($request->input('variables'))), $project->customer_id);

        return response()->json(['project' => Projects::present($project->fresh()), 'jobs' => JobResource::collection($jobs)], $jobs ? 202 : 200);
    }

    /** Adds an environment. A new environment "preview" gets the previews of the websites of the project. */
    public function storeEnvironment(Request $request, string $id): JsonResponse
    {
        $project = $this->find($request, $id);
        $data = $request->validate(['name' => ['required', 'string', 'regex:'.ProjectEnvironment::NAME]], ['name.regex' => self::NAME_MESSAGE]);
        if ($project->environments()->where('name', $data['name'])->exists()) {
            throw ValidationException::withMessages(['name' => 'The project has an environment with this name.']);
        }
        if ($project->environments()->count() >= Project::MAX_ENVIRONMENTS) {
            throw ValidationException::withMessages(['name' => 'A project can have '.Project::MAX_ENVIRONMENTS.' environments.']);
        }
        DB::transaction(function () use ($project, $data) {
            $project->environments()->create(['name' => $data['name']]);
            if ($data['name'] === ProjectEnvironment::PREVIEW) {
                $this->previewsMove($project);
            }
        });
        Audit::record($request, 'Added project environment', "{$project->name}: {$data['name']}", $project->customer_id);

        return response()->json(Projects::present($project->fresh()), 201);
    }

    /**
     * Renames an environment. The websites keep their variables. When the name "preview" comes
     * or goes, the previews of the websites of the project move (previewsMove()).
     */
    public function updateEnvironment(Request $request, string $id): JsonResponse
    {
        $environment = $this->findEnvironment($request, $id);
        $data = $request->validate(['name' => ['required', 'string', 'regex:'.ProjectEnvironment::NAME,
            Rule::unique('project_environments')->where('project_id', $environment->project_id)->ignore($environment->id)]],
            ['name.regex' => self::NAME_MESSAGE, 'name.unique' => 'The project has an environment with this name.']);
        $old = $environment->name;
        DB::transaction(function () use ($environment, $data, $old) {
            $environment->update(['name' => $data['name']]);
            if ($old !== $data['name'] && in_array(ProjectEnvironment::PREVIEW, [$old, $data['name']], true)) {
                $this->previewsMove($environment->project);
            }
        });
        Audit::record($request, 'Renamed project environment', "{$environment->project->name}: {$old} → {$data['name']}", $environment->project->customer_id);

        return response()->json(Projects::present($environment->project->fresh()));
    }

    /**
     * Removes an environment. Its websites and database servers stay: they are then in no
     * project. A project keeps at least one environment.
     */
    public function destroyEnvironment(Request $request, string $id): JsonResponse
    {
        $environment = $this->findEnvironment($request, $id);
        $project = $environment->project;
        if ($project->environments()->count() <= 1) {
            throw ValidationException::withMessages(['environment' => 'A project has at least one environment. Remove the project instead.']);
        }
        $jobs = DB::transaction(function () use ($environment, $project) {
            $changes = Projects::changes($project, collect([$environment]), [], [$environment->id => []]);
            $this->leave([$environment->id]);
            $environment->delete();

            return $this->applyWithPreviews($project->customer, self::refreshed($changes), 'environment');
        });
        Audit::record($request, 'Removed project environment', "{$project->name}: {$environment->name}", $project->customer_id);

        return response()->json(['project' => Projects::present($project->fresh()), 'jobs' => JobResource::collection($jobs)], $jobs ? 202 : 200);
    }

    /** Sets and removes the shared variables of an environment, as environment() does for a project. */
    public function environmentVariables(Request $request, string $id): JsonResponse
    {
        $environment = $this->findEnvironment($request, $id);
        $project = $environment->project;
        $input = self::variables($request);
        $new = Variables::change($environment->variables(), $input);
        if ($new === $environment->variables()) {
            return response()->json(['project' => Projects::present($project), 'jobs' => []]);
        }
        $jobs = DB::transaction(function () use ($environment, $project, $new, $input) {
            $changes = Projects::changes($project, collect([$environment]), Variables::of($project), [$environment->id => Variables::of($environment, $new)]);
            Projects::checkCounts($changes);
            Projects::refuseMoving($changes);
            Projects::refuseSuspended($project->customer, $changes);
            $environment->update(['environment' => $new ?: null]);
            Secrets::dropRefs($environment, $input);

            return $this->projects->apply($changes, 'Apply project variables');
        });
        Audit::record($request, 'Changed project variables', "{$project->name} ({$environment->name}): ".implode(', ', array_keys($request->input('variables'))), $project->customer_id);

        return response()->json(['project' => Projects::present($project->fresh()), 'jobs' => JobResource::collection($jobs)], $jobs ? 202 : 200);
    }

    /**
     * Puts a website in an environment of a project of its customer, or takes it out of its
     * project (null). When the variables of the website change, it gets a new container. The
     * previews of the website move with it.
     */
    public function website(Request $request, string $websiteId): JsonResponse
    {
        // A member with a list of websites cannot see the projects. In a project, its website
        // would get the shared variables of the project, and the member could read them.
        abort_if((bool) $request->user()->limited_websites, 403, 'Your access is limited to some websites of the account. Ask a manager of the account to change the project of a website.');
        $website = $this->findWebsite($request, $websiteId);
        // A preview goes to an environment of the project of its website (docs/projects.md).
        Previews::refuseChange($website, 'environmentId', 'the project');
        $environment = $this->targetEnvironment($request, $website->customer_id);
        if ($environment?->id === $website->project_environment_id) {
            return response()->json(['website' => new WebsiteResource($website), 'job' => null]);
        }
        $before = Variables::forWebsite($website);
        $after = Variables::merge($environment ? Variables::of($environment->project) : [], $environment ? Variables::of($environment) : [], Variables::of($website));
        Variables::checkCount($website, $after, 'environmentId');
        WebsiteController::refuseFailed($website);
        $job = DB::transaction(function () use ($website, $environment, $before, $after) {
            // The environment must be of the customer of the website. A transfer of the website
            // can give it a different customer at the same time (WebsiteTransfer).
            WebsiteTransfer::refuseNewCustomer($website, 'environmentId');
            $website->update(['project_environment_id' => $environment?->id]);
            $jobs = $this->applyWithPreviews($website->customer, self::refreshed([[$website, $before, $after]]), 'environmentId');

            return collect($jobs)->firstWhere('website_id', $website->id);
        });
        Audit::record($request, $environment ? 'Added website to project' : 'Removed website from project',
            $website->name.($environment ? ": {$environment->project->name} ({$environment->name})" : ''), $website->customer_id);

        return response()->json(['website' => new WebsiteResource($website->fresh(['image', 'domains', 'server'])), 'job' => $job ? new JobResource($job) : null], $job ? 202 : 200);
    }

    /** Puts a database server in an environment of a project of its customer, or takes it out (null). */
    public function databaseServer(Request $request, string $id): JsonResponse
    {
        $ids = $request->user()->visibleCustomerIds();
        $server = DatabaseServer::query()->when($ids !== null, fn (Builder $q) => $q->whereIn('customer_id', $ids))->findOrFail($id);
        $environment = $this->targetEnvironment($request, $server->customer_id);
        DB::transaction(function () use ($server, $environment) {
            // A transfer of a website can give the database server to a different customer at
            // the same time (WebsiteTransfer). The lock waits for it.
            if (DatabaseServer::whereKey($server->id)->lockForUpdate()->value('customer_id') !== $server->customer_id) {
                throw ValidationException::withMessages(['environmentId' => 'The database server went to a different customer. Reload the page and try again.']);
            }
            // The column is not fillable: only this route and a transfer change it.
            $server->forceFill(['project_environment_id' => $environment?->id])->save();
        });
        Audit::record($request, $environment ? 'Added database server to project' : 'Removed database server from project',
            $server->name.($environment ? ": {$environment->project->name} ({$environment->name})" : ''), $server->customer_id);

        return response()->json(DatabaseServerController::present($server->fresh(['plan'])->loadCount('databases')));
    }

    private const NAME_MESSAGE = 'Use 1 to 40 lower-case letters, digits and hyphens. Start with a letter, and end with a letter or a digit.';

    /**
     * The validated changes of the variables: a value of null removes the variable.
     *
     * @return array<string, string|null>
     */
    private static function variables(Request $request): array
    {
        $data = $request->validate([
            'variables' => ['present', 'array', 'max:'.InputRules::MAX_ENVIRONMENT_VARIABLES],
            'variables.*' => ['nullable', 'string', Input::rule('envValue')],
        ]);
        foreach (array_keys($data['variables']) as $name) {
            if (! Input::valid('envName', (string) $name)) {
                throw ValidationException::withMessages(["variables.{$name}" => InputRules::MESSAGES['envName']]);
            }
        }

        return $data['variables'];
    }

    /** The environment of the request ("environmentId"), in a project of the customer, or null. */
    private function targetEnvironment(Request $request, string $customerId): ?ProjectEnvironment
    {
        $data = $request->validate(['environmentId' => ['present', 'nullable', 'string']]);
        if ($data['environmentId'] === null) {
            return null;
        }
        $environment = ProjectEnvironment::with('project')->find($data['environmentId']);
        if (! $environment || $environment->project->customer_id !== $customerId) {
            throw ValidationException::withMessages(['environmentId' => 'Select an environment of a project of the same customer.']);
        }

        return $environment;
    }

    /**
     * The websites and the database servers of the environments leave the project.
     *
     * @param  list<string>  $environmentIds
     */
    private function leave(array $environmentIds): void
    {
        // The foreign keys also do this. The update makes it the same on each database engine.
        Website::whereIn('project_environment_id', $environmentIds)->update(['project_environment_id' => null]);
        DatabaseServer::whereIn('project_environment_id', $environmentIds)->update(['project_environment_id' => null]);
    }

    /**
     * The project gets or loses the environment "preview": the previews of its websites go to
     * the environment that their websites now give them (docs/projects.md). Each preview whose
     * variables change gets a new container. The answer is the project, so the jobs show only
     * on the page Jobs.
     */
    private function previewsMove(Project $project): void
    {
        $websites = Website::whereIn('project_environment_id', $project->environments()->pluck('id'))->pluck('id')->all();
        $this->applyWithPreviews($project->customer, [], 'name', $websites);
    }

    /**
     * The previews follow their websites (docs/projects.md). After a change of the environments
     * of websites, this adds the previews of these websites, the previews of the websites in
     * $more, and the other previews of the websites whose previews are in the changes. Then
     * it checks all changes, and gives the jobs. When a preview is in $changes too, its
     * variables before are the ones in $changes.
     *
     * @param  list<array{0: Website, 1: array<string, string>, 2: array<string, string>}>  $changes
     * @param  list<string>  $more  the IDs of more websites whose previews follow them
     * @return list<AgentJob>
     */
    private function applyWithPreviews(Customer $customer, array $changes, string $field, array $more = []): array
    {
        $rows = [];
        foreach ($changes as $row) {
            // A website that went to a different customer left the project (WebsiteTransfer).
            if ($row[0]->customer_id === $customer->id) {
                $rows[$row[0]->id] = $row;
            }
        }
        $ids = array_keys($rows);
        $sources = Preview::where(fn (Builder $q) => $q->whereIn('website_id', [...$ids, ...$more])->orWhereIn('preview_website_id', $ids))->distinct()->pluck('website_id');
        foreach (Website::whereIn('id', $sources)->orderBy('name')->get() as $source) {
            // A transfer can give the website and its previews to a different customer at the
            // same time. The lock waits for it. Then the previews left the project with their
            // website, and they stay as the transfer left them.
            if (Website::whereKey($source->id)->lockForUpdate()->value('customer_id') !== $customer->id) {
                continue;
            }
            foreach (Previews::realign($source->refresh()) as [$site, $before, $after]) {
                $rows[$site->id] = [$site, $rows[$site->id][1] ?? $before, $after];
            }
        }
        $rows = array_values($rows);
        Projects::checkCounts($rows, $field);
        Projects::refuseMoving($rows);
        Projects::refuseSuspended($customer, $rows);

        return $this->projects->apply($rows, 'Apply environment variables');
    }

    /**
     * The websites of the changes, read again: the jobs must have the current state.
     *
     * @param  list<array{0: Website, 1: array, 2: array}>  $changes
     * @return list<array{0: Website, 1: array, 2: array}>
     */
    private static function refreshed(array $changes): array
    {
        return array_map(fn (array $row) => [$row[0]->fresh(['image', 'domains', 'server']), $row[1], $row[2]], $changes);
    }
}
