<?php

namespace App\Services\Git;

use App\Models\GitHubApp as GitHubAppRecord;
use App\Models\GitHubInstallation;
use App\Models\GitSource;
use App\Plans\PlanFeatures;
use App\Services\Audit;
use App\Services\Deploys\Deploys;
use App\Services\Deploys\PullRequest;
use App\Services\Deploys\Webhook;
use App\Services\JobDispatcher;
use App\Services\Previews;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The webhook of the GitHub App (POST /api/v1/hooks/github, docs/github-app.md#the-webhook-of-the-app).
 * The signature with the webhook secret of the app is the only credential. The panel finds the
 * Git sources by the installation and the full name of the repository, and checks the
 * repository ID. It ignores the events of an installation that no customer connected.
 */
final class GitHubEvents
{
    /** The panel ignores a repeated delivery for this number of hours. */
    private const DELIVERY_HOURS = 24;

    public function __construct(private GitHubApp $github, private JobDispatcher $jobs) {}

    /**
     * True when the request has a correct X-Hub-Signature-256 of the secret. Only this header:
     * Webhook::verify also accepts the headers of other Git hosts.
     */
    public static function verify(Request $request, string $secret): bool
    {
        $value = strtolower(trim((string) $request->header('X-Hub-Signature-256', '')));

        return $secret !== '' && str_starts_with($value, 'sha256=')
            && hash_equals(hash_hmac('sha256', $request->getContent(), $secret), substr($value, 7));
    }

    /**
     * Reads one event of the app.
     *
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public function handle(Request $request): array
    {
        $app = GitHubAppRecord::current();
        if (! $app) {
            return [404, ['message' => 'The panel has no GitHub App.']];
        }
        if (! self::verify($request, (string) $app->webhook_secret)) {
            return [401, ['message' => 'The request has no correct signature of the GitHub App.']];
        }
        if ((string) $request->header('X-GitHub-Hook-Installation-Target-ID') !== (string) $app->app_id) {
            return self::ignored('The event is for a different GitHub App.');
        }
        $delivery = (string) $request->header('X-GitHub-Delivery');
        if ($delivery === '' || strlen($delivery) > 100) {
            return self::ignored('The request has no delivery ID.');
        }
        // A repeated request cannot start a second deploy.
        $key = 'github:delivery:'.hash('sha256', $delivery);
        if (! Cache::add($key, true, now()->addHours(self::DELIVERY_HOURS))) {
            return self::ignored('The panel has this delivery already.');
        }
        try {
            return $this->event($request, $app);
        } catch (\Throwable $e) {
            // The panel did not complete the event: a redelivery on GitHub must be able to start it again.
            Cache::forget($key);

            throw $e;
        }
    }

    /**
     * One event of the app, after the checks of the signature and of the delivery.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function event(Request $request, GitHubAppRecord $app): array
    {
        $event = mb_substr((string) $request->header('X-GitHub-Event'), 0, 100);
        $payload = json_decode($request->getContent(), true);
        if (! is_array($payload)) {
            return self::ignored('The request has no JSON body.');
        }
        if ($event === 'ping') {
            return [200, ['status' => 'ok', 'message' => 'The webhook of the GitHub App operates.']];
        }
        $id = data_get($payload, 'installation.id');
        // The panel makes a row only in the setup callback, never from an event.
        $installation = is_int($id) ? GitHubInstallation::where('github_app_id', $app->id)->where('installation_id', $id)->first() : null;
        if (! $installation) {
            return self::ignored('No customer of the panel connected this GitHub account.');
        }

        return match ($event) {
            'installation' => $this->installation($installation, (string) ($payload['action'] ?? ''), $payload),
            'installation_repositories' => $this->repositoriesChanged($installation, $payload),
            'push' => $installation->isActive() ? $this->push($request, $installation, $payload) : self::ignored(GitHubApp::stateError($installation)->getMessage()),
            'pull_request' => $installation->isActive() ? $this->pullRequest($request, $installation, $payload) : self::ignored(GitHubApp::stateError($installation)->getMessage()),
            default => self::ignored('The panel does not use this event.'),
        };
    }

    /**
     * The app was removed, suspended or changed on the account.
     *
     * @param  array<string, mixed>  $payload
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function installation(GitHubInstallation $installation, string $action, array $payload): array
    {
        $login = $installation->account_login;
        switch ($action) {
            case 'deleted':
                $installation->update(['state' => GitHubInstallation::REMOVED]);
                $this->forget($installation);
                Audit::system('GitHub App removed from account', $login, $installation->customer_id);

                return self::ok("The panel turned off the GitHub account {$login}.");
            case 'suspend':
                $installation->update(['state' => GitHubInstallation::SUSPENDED]);
                $this->forget($installation);
                Audit::system('GitHub App suspended on account', $login, $installation->customer_id);

                return self::ok("The panel turned off the GitHub account {$login}.");
            case 'unsuspend':
                // A removed installation stays removed: the customer connects it again.
                if ($installation->state === GitHubInstallation::SUSPENDED) {
                    $installation->update(['state' => GitHubInstallation::ACTIVE]);
                    Audit::system('GitHub App unsuspended on account', $login, $installation->customer_id);
                }

                return self::ok("The panel turned on the GitHub account {$login}.");
            case 'created':
            case 'new_permissions_accepted':
                $installation->update(self::accountValues($installation, $payload));
                $this->forget($installation);

                return self::ok("The panel changed the GitHub account {$installation->account_login}.");
            default:
                return self::ignored('The panel does not use this action.');
        }
    }

    /**
     * The account gave the app access to more or fewer repositories.
     *
     * @param  array<string, mixed>  $payload
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function repositoriesChanged(GitHubInstallation $installation, array $payload): array
    {
        $selection = data_get($payload, 'installation.repository_selection');
        if (in_array($selection, ['all', 'selected'], true)) {
            $installation->update(['repository_selection' => $selection]);
        }
        $this->forget($installation);
        $removed = collect((array) ($payload['repositories_removed'] ?? []))->filter(fn ($r) => is_array($r) && is_int($r['id'] ?? null));
        foreach ($removed as $repository) {
            $count = $installation->gitSources()->where('github_repository_id', $repository['id'])->count();
            if ($count > 0) {
                Audit::system('GitHub repository access removed', ($installation->gitSources()->where('github_repository_id', $repository['id'])->value('github_repository') ?? $installation->account_login).": {$count} websites", $installation->customer_id);
            }
        }

        return self::ok("The panel changed the repositories of the GitHub account {$installation->account_login}.");
    }

    /**
     * A push: each Git source of the installation and the repository deploys, as with the
     * webhook of a website (Deploys::push).
     *
     * @param  array<string, mixed>  $payload
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function push(Request $request, GitHubInstallation $installation, array $payload): array
    {
        $sources = $this->sources($installation, $payload);
        $fullName = (string) data_get($payload, 'repository.full_name');
        if ($sources->isEmpty()) {
            return self::ignored('No website deploys from this repository.');
        }
        $event = Webhook::read($request);
        $websites = [];
        foreach ($sources as $source) {
            try {
                [, $answer] = Deploys::push($source, $event, $request, $this->jobs);
            } catch (HttpException|ValidationException $e) {
                // For example, a user started a deploy at the same time.
                $answer = ['status' => 'refused', 'message' => $e instanceof ValidationException ? (string) collect($e->errors())->flatten()->first() : $e->getMessage()];
            }
            $websites[] = ['websiteId' => $source->website_id, 'status' => $answer['status'], 'message' => $answer['message']] + array_intersect_key($answer, ['releaseId' => true]);
        }
        $branch = is_string($payload['ref'] ?? null) ? preg_replace('#^refs/heads/#', '', $payload['ref']) : '';

        return self::summary("The panel read the push to {$branch} of {$fullName}.", $websites);
    }

    /**
     * A pull request event: the previews of the Git sources of the installation and the
     * repository change (Previews::hook).
     *
     * @param  array<string, mixed>  $payload
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function pullRequest(Request $request, GitHubInstallation $installation, array $payload): array
    {
        try {
            $pull = PullRequest::from($request, $payload);
        } catch (ValidationException $e) {
            return [422, ['message' => (string) collect($e->errors())->flatten()->first(), 'errors' => $e->errors()]];
        }
        if (! $pull) {
            return self::ignored('The panel does not use this event.');
        }
        $sources = $this->sources($installation, $payload)
            ->filter(fn (GitSource $s) => $s->previews && PlanFeatures::allows($s->website, 'git_deploys'));
        if ($sources->isEmpty()) {
            return self::ignored('No website with previews deploys from this repository.');
        }
        $websites = [];
        foreach ($sources as $source) {
            [, $answer] = app(Previews::class)->hook($source, $pull, $request);
            $websites[] = ['websiteId' => $source->website_id, 'status' => $answer['status'], 'message' => $answer['message']]
                + array_intersect_key($answer, ['previewWebsiteId' => true]);
        }

        return self::summary("The panel read pull request #{$pull->number} of ".data_get($payload, 'repository.full_name').'.', $websites);
    }

    /**
     * The Git sources of an event: the sources of the installation (so of its customer) with the
     * full name and the ID of the repository of the event. A source of a different installation
     * with the same name never agrees, and a repository that a user made again with the same
     * name has a new ID. A website of a different customer never uses the installation. A
     * preview website has a copy of the source with the trigger "manual", so it does not deploy
     * from a push.
     *
     * @param  array<string, mixed>  $payload
     * @return Collection<int, GitSource>
     */
    private function sources(GitHubInstallation $installation, array $payload): Collection
    {
        $fullName = data_get($payload, 'repository.full_name');
        $id = data_get($payload, 'repository.id');
        if (! GitHubApp::validFullName($fullName) || ! is_int($id)) {
            return collect();
        }

        return $installation->gitSources()->with('website')->where('github_repository_id', $id)->get()
            ->filter(fn (GitSource $s) => strcasecmp((string) $s->github_repository, $fullName) === 0 && $s->github_repository_id === $id
                && $s->website?->customer_id === $installation->customer_id)
            ->values();
    }

    /** Forgets the kept tokens and the repository list of an installation. */
    private function forget(GitHubInstallation $installation): void
    {
        $this->github->forgetTokens($installation->installation_id);
        $this->github->forgetRepositories($installation);
    }

    /**
     * The account values of an installation event, for a known row.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private static function accountValues(GitHubInstallation $installation, array $payload): array
    {
        $values = [];
        $login = data_get($payload, 'installation.account.login');
        if (is_string($login) && preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,38})$/', $login) && data_get($payload, 'installation.account.id') === $installation->account_id) {
            $values['account_login'] = $login;
        }
        $type = data_get($payload, 'installation.account.type');
        if (in_array($type, ['User', 'Organization'], true)) {
            $values['account_type'] = $type;
        }
        $selection = data_get($payload, 'installation.repository_selection');
        if (in_array($selection, ['all', 'selected'], true)) {
            $values['repository_selection'] = $selection;
        }

        return $values;
    }

    /**
     * The answer for the websites of one event: 202 when one or more websites started or
     * queued a deploy, or made, deployed or removed a preview.
     *
     * @param  list<array<string, mixed>>  $websites
     * @return array{0: int, 1: array<string, mixed>}
     */
    private static function summary(string $message, array $websites): array
    {
        $accepted = collect($websites)->contains(fn (array $w) => in_array($w['status'], ['started', 'queued', 'waiting', 'removing'], true));

        return [$accepted ? 202 : 200, ['status' => 'ok', 'message' => $message, 'websites' => $websites]];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private static function ok(string $message): array
    {
        return [200, ['status' => 'ok', 'message' => $message]];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private static function ignored(string $message): array
    {
        return [200, ['status' => 'ignored', 'message' => $message]];
    }
}
