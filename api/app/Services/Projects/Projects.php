<?php

namespace App\Services\Projects;

use App\Enums\AgentAction;
use App\Enums\WebsiteStatus;
use App\Models\AgentJob;
use App\Models\Customer;
use App\Models\DatabaseServer;
use App\Models\Preview;
use App\Models\Project;
use App\Models\ProjectEnvironment;
use App\Models\Website;
use App\Services\JobDispatcher;
use App\Services\Previews;
use App\Services\Secrets\Secrets;
use App\Validation\InputRules;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Projects (docs/projects.md): the shared variables of a project and of its environments, and
 * the jobs that give new variables to the websites of the project.
 */
class Projects
{
    public function __construct(private JobDispatcher $jobs) {}

    /**
     * Starts a new container with the new variables for each website whose variables change,
     * with no stop (a job SetRuntime), as a change of the variables of one website does. A
     * website that the panel could not make has no container: it gets the variables when the
     * panel makes it again. A website in $restart gets a new container also when its variables
     * do not change, for example after a change of its start command.
     *
     * @param  iterable<array{0: Website, 1: array<string, string>, 2: array<string, string>}>  $changes  the website, its variables before and after
     * @param  list<string>  $restart  the IDs of websites that need a new container for a different reason
     * @return list<AgentJob>
     */
    public function apply(iterable $changes, string $title, array $restart = []): array
    {
        $jobs = [];
        foreach ($changes as [$website, $before, $after]) {
            if (($before === $after && ! in_array($website->id, $restart, true)) || $website->status === WebsiteStatus::Failed) {
                continue;
            }
            $jobs[] = $this->jobs->dispatch($website->server, AgentAction::SetRuntime, JobDispatcher::websitePayload($website), $title, $website);
        }

        return $jobs;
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
     * @param  list<string>  $restart  the IDs of websites that need a new container for a different reason (apply())
     * @return list<AgentJob>
     */
    public function applyWithPreviews(Customer $customer, array $changes, string $field, array $more = [], string $title = 'Apply environment variables', array $restart = []): array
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
        self::checkCounts($rows, $field);
        self::refuseMoving($rows);
        self::refuseSuspended($customer, $rows);

        return $this->apply($rows, $title, $restart);
    }

    /**
     * The variables of each website of the environments before and after a change. $project
     * and $changed give the new shared variables, with the references (Variables::of). The
     * callers then check the totals and call apply().
     *
     * @param  Collection<int, ProjectEnvironment>  $environments
     * @param  array<string, string>  $project  the new variables of the project
     * @param  array<string, array<string, string>>  $changed  the new variables of an environment, by its ID
     * @return list<array{0: Website, 1: array<string, string>, 2: array<string, string>}>
     */
    public static function changes(Project $old, Collection $environments, array $project, array $changed = []): array
    {
        $rows = [];
        $shared = Variables::of($old);
        foreach ($environments as $environment) {
            $current = Variables::of($environment);
            foreach ($environment->websites()->with(['image', 'domains', 'server'])->get() as $website) {
                $own = Variables::of($website);
                $rows[] = [
                    $website,
                    Variables::merge($shared, $current, $own),
                    Variables::merge($project, $changed[$environment->id] ?? $current, $own),
                ];
            }
        }

        return $rows;
    }

    /**
     * Checks the totals after a change. The agent refuses a website with too many variables.
     *
     * @param  list<array{0: Website, 1: array<string, string>, 2: array<string, string>}>  $changes
     */
    public static function checkCounts(array $changes, string $field = 'variables'): void
    {
        foreach ($changes as [$website, , $after]) {
            Variables::checkCount($website, $after, $field);
        }
    }

    /**
     * The new jobs must not go to a website that moves to a different server: the old server
     * would send the files from before the change.
     *
     * @param  list<array{0: Website, 1: array<string, string>, 2: array<string, string>}>  $changes
     */
    public static function refuseMoving(array $changes): void
    {
        foreach ($changes as [$website, $before, $after]) {
            abort_if($before !== $after && $website->status === WebsiteStatus::Moving, 409, "The website {$website->name} moves to a different server now. Try again when the move is complete.");
        }
    }

    /**
     * A change that gives new variables to the websites of a suspended customer would start
     * their containers. The person who can lift the suspension must lift it first. A website
     * that the panel could not make has no container, so it does not count (apply()).
     *
     * @param  list<array{0: Website, 1: array<string, string>, 2: array<string, string>}>  $changes
     */
    public static function refuseSuspended(Customer $customer, array $changes): void
    {
        $starts = collect($changes)->contains(fn (array $row) => $row[1] !== $row[2] && $row[0]->status !== WebsiteStatus::Failed);
        abort_if($starts && $customer->isSuspended(), 409, 'This customer is suspended. Lift the suspension first.');
    }

    /** The environment with the name $name in the project of the website, or null. */
    public static function environmentNamed(Website $website, string $name): ?ProjectEnvironment
    {
        return $website->projectEnvironment?->project->environments()->where('name', $name)->first();
    }

    /**
     * The environment of a staging copy of a website in a project: the environment "staging"
     * of the same project, when the project has one. Else the environment of the source
     * website. The copy has the variables of its source website. The agent refuses a website
     * with too many variables, so a copy that does not fit in "staging" also stays in the
     * environment of its source. A preview does not use this rule (Previews::placement()).
     */
    public static function environmentForStaging(Website $source): ?string
    {
        $staging = self::environmentNamed($source, ProjectEnvironment::STAGING);
        if ($staging) {
            $total = count(Variables::merge(Variables::of($staging->project), Variables::of($staging), Variables::of($source)));
            if ($total <= InputRules::MAX_ENVIRONMENT_VARIABLES) {
                return $staging->id;
            }
        }

        return $source->projectEnvironment?->id;
    }

    /** A project for the API. The API gives the names of the variables, never the values. */
    public static function present(Project $project): array
    {
        $project->loadMissing(['environments.websites', 'environments.databaseServers', 'stackMembers']);
        // The name of each member in the stack file of the project (docs/stacks.md).
        $stackWebsites = $project->stackMembers->whereNotNull('website_id')->pluck('name', 'website_id');
        $stackDatabaseServers = $project->stackMembers->whereNotNull('database_server_id')->pluck('name', 'database_server_id');

        return [
            'id' => $project->id,
            'customerId' => $project->customer_id,
            'name' => $project->name,
            'description' => $project->description,
            // The names of the shared variables of the project.
            'environment' => array_keys($project->variables()),
            // The shared variables whose values are in a secret manager (docs/secret-managers.md).
            'secretReferences' => Secrets::listOf($project),
            'environments' => $project->environments->map(fn (ProjectEnvironment $e) => [
                'id' => $e->id,
                'name' => $e->name,
                // The names of the shared variables of the environment.
                'environment' => array_keys($e->variables()),
                'secretReferences' => Secrets::listOf($e),
                'websites' => $e->websites->map(fn (Website $w) => ['id' => $w->id, 'name' => $w->name, 'kind' => $w->kind ?? Website::PUBLIC, 'status' => $w->status->value, 'stackMember' => $stackWebsites[$w->id] ?? null])->values()->all(),
                'databaseServers' => $e->databaseServers->map(fn (DatabaseServer $s) => ['id' => $s->id, 'name' => $s->name, 'engine' => $s->engine, 'status' => $s->status, 'stackMember' => $stackDatabaseServers[$s->id] ?? null])->values()->all(),
            ])->values()->all(),
            // The stack of the project (docs/stacks.md), or null when no stack made it.
            'stack' => $project->stack_applied_at ? ['appliedAt' => $project->stack_applied_at->toIso8601String(), 'members' => $project->stackMembers->count()] : null,
            'createdAt' => $project->created_at?->toIso8601String(),
            'updatedAt' => $project->updated_at?->toIso8601String(),
        ];
    }

    /**
     * The project of a website or a database server, for the API: the project, the environment
     * and, for a website, the names of the variables that it gets from them.
     */
    public static function memberOf(Website|DatabaseServer $member): ?array
    {
        $environment = $member->projectEnvironment;
        if (! $environment) {
            return null;
        }

        return [
            'id' => $environment->project_id,
            'name' => $environment->project->name,
            'environmentId' => $environment->id,
            'environmentName' => $environment->name,
            ...($member instanceof Website ? ['variables' => array_keys(Variables::inherited($member))] : []),
        ];
    }
}
