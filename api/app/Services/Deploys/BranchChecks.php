<?php

namespace App\Services\Deploys;

use App\Http\Controllers\Api\DeployController;
use App\Models\GitSource;
use App\Models\Release;
use App\Models\Server;
use App\Services\AgentCallException;
use App\Services\AgentClient;
use App\Services\Audit;
use App\Services\Git\GitHubApp;
use App\Services\Git\GitHubException;
use App\Services\JobDispatcher;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * FR-1004: the deploys on a schedule. For each Git source with the trigger "schedule", the
 * panel asks the agent for the last commit of the branch each "check_minutes" minutes (the
 * default is 5). When the commit is not the commit of the last release, the panel deploys it.
 *
 * The panel deploys each commit one time. If the deploy of a commit fails, the next check does
 * not deploy the same commit again: push a new commit, or start a deploy by hand.
 *
 * For a source with a GitHub account, the panel reads the branch through the GitHub API.
 */
final class BranchChecks
{
    /** The checks in one request to an agent (agent: actions.MaxBranchChecks). */
    public const PER_REQUEST = 20;

    /** The time limit of one request to an agent, in seconds. */
    public const TIMEOUT = 180;

    /**
     * The scheduler runs the command each minute. A check that is due in less than this
     * number of seconds runs now, so that an interval of 5 minutes does not become 6.
     */
    private const EARLY_SECONDS = 30;

    public function __construct(private AgentClient $agent, private JobDispatcher $jobs) {}

    /**
     * The Git sources whose check is due now, on a server that operates. A website that
     * cannot deploy, or that deploys now, has no check.
     *
     * @return Collection<int, GitSource>
     */
    public static function due(): Collection
    {
        return GitSource::with(['website.server', 'website.customer', 'website.image', 'website.domains'])
            ->where('trigger', GitSource::SCHEDULE)
            ->orderBy('checked_at')
            ->get()
            ->filter(fn (GitSource $s) => $s->checked_at === null
                || $s->checked_at->lte(now()->subMinutes(max(1, $s->check_minutes))->addSeconds(self::EARLY_SECONDS)))
            ->filter(fn (GitSource $s) => Deploys::allowed($s->website)
                && in_array($s->website->server?->state, Server::WORKING, true)
                && ! Deploys::busy($s->website))
            ->values();
    }

    /**
     * Checks all sources that are due. One request to each server, with at most PER_REQUEST
     * checks. Gives the number of checks and the number of deploys that started.
     *
     * @return array{checks: int, deploys: int}
     */
    public function run(): array
    {
        // The panel reads the branch of a source with a GitHub account on GitHub, not through the agent.
        [$github, $agent] = self::due()->partition(fn (GitSource $s) => $s->usesGitHubApp());
        $checks = 0;
        $deploys = 0;
        // The agents first: a slow answer of GitHub does not delay the sources of the other Git hosts.
        foreach ($agent->groupBy(fn (GitSource $s) => $s->website->server_id) as $sources) {
            $server = $sources->first()->website->server;
            foreach ($sources->chunk(self::PER_REQUEST) as $chunk) {
                $checks += $chunk->count();
                $deploys += count(array_filter($this->check($server, $chunk->values())));
            }
        }
        $unavailable = null;
        foreach ($github as $source) {
            $checks++;
            if ($unavailable !== null) {
                // GitHub did not answer in this run: the panel does not wait for it again for each source.
                $this->record($source, null, $unavailable->getMessage());

                continue;
            }
            $deploys += $this->checkOnGitHub($source, $failure) !== null ? 1 : 0;
            if ($failure?->temporary) {
                $unavailable = $failure;
            }
        }

        return ['checks' => $checks, 'deploys' => $deploys];
    }

    /**
     * The check of a source with a GitHub account: the panel reads the head of the branch through
     * the GitHub API with a token that can only read the repository. Gives the release of the
     * deploy, or null. $failure gets the error of GitHub, or null.
     */
    public function checkOnGitHub(GitSource $source, ?GitHubException &$failure = null): ?Release
    {
        $failure = null;
        try {
            $commit = app(GitHubApp::class)->branchHead($source);
        } catch (GitHubException $e) {
            $failure = $e;

            return $this->record($source, null, $e->getMessage());
        }

        return $this->record($source, $commit, $commit === null ? "The branch {$source->branch} is not in the repository {$source->github_repository}." : null);
    }

    /**
     * Checks the sources of websites on one server. A source with a GitHub account is not in
     * the request (checkOnGitHub).
     *
     * @param  Collection<int, GitSource>  $sources
     * @return list<Release|null> the release of each deploy that started
     */
    public function check(Server $server, Collection $sources): array
    {
        $request = ['checks' => $sources->map(fn (GitSource $s) => [
            'websiteId' => $s->website_id,
            'repository' => $s->repository,
            'branch' => $s->branch,
            'deployKey' => AgentClient::deployKeyFor($s),
        ])->all()];
        try {
            $answer = $this->agent->call($server, 'CheckBranches', $request, self::TIMEOUT);
        } catch (AgentCallException $e) {
            foreach ($sources as $source) {
                $source->update(['checked_at' => now(), 'check_error' => $e->getMessage() ?: 'The server did not answer.']);
            }

            return [];
        }
        $heads = collect(is_array($answer['heads'] ?? null) ? $answer['heads'] : [])
            ->filter(fn ($h) => is_array($h) && is_string($h['websiteId'] ?? null))
            ->keyBy('websiteId');
        $started = [];
        foreach ($sources as $source) {
            $head = $heads->get($source->website_id, []);
            $started[] = $this->record($source, is_string($head['commit'] ?? null) ? $head['commit'] : null, is_string($head['error'] ?? null) ? $head['error'] : null);
        }

        return $started;
    }

    /**
     * Records the result of one check, and deploys a new commit. Gives the release of the
     * deploy, or null.
     */
    public function record(GitSource $source, ?string $commit, ?string $error): ?Release
    {
        if ($commit === null || ! preg_match(Webhook::COMMIT, $commit)) {
            $source->update(['checked_at' => now(), 'check_error' => Str::limit($error ?: 'The server gave no commit for the branch.', 500)]);

            return null;
        }
        $source->update(['checked_at' => now(), 'check_error' => null]);
        $website = $source->website;
        if ($commit === Deploys::lastCommit($website) || ! Deploys::allowed($website) || Deploys::busy($website)) {
            return null;
        }
        try {
            [$release] = DeployController::deploy($this->jobs, $website, $source, GitSource::SCHEDULE, commit: $commit);
        } catch (HttpException) {
            // A user started a deploy at the same time.
            return null;
        } catch (ValidationException $e) {
            // The GitHub account of the source is not active now (GitHubSources::requireActive).
            $source->update(['check_error' => Str::limit((string) collect($e->errors())->flatten()->first(), 500)]);

            return null;
        }
        Audit::system('Started deploy from branch check', "{$website->name}: ".substr($commit, 0, 7), $website->customer_id);

        return $release;
    }
}
