<?php

namespace App\Services\Git;

use App\Models\GitHubInstallation;
use App\Models\GitSource;
use App\Models\Website;
use App\Validation\Input;
use App\Validation\InputRules;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The Git sources with a GitHub account (docs/github-app.md): the GitHub part of
 * DeployController::update and of a deploy. A source with an installation deploys
 * "https://github.com/<owner>/<name>.git" with a token of the GitHub App, and no deploy key.
 */
final class GitHubSources
{
    public function __construct(private GitHubApp $github) {}

    /**
     * The repository and the GitHub columns of a Git source from the request of
     * DeployController::update, with nulls for a source with no installation.
     *
     * @param  array<string, mixed>  $data  the validated request
     * @return array{repository: string, github_installation_id: string|null, github_repository_id: int|null, github_repository: string|null}
     *
     * @throws ValidationException|HttpException
     */
    public function resolve(Request $request, Website $website, ?GitSource $source, array $data): array
    {
        $current = $source?->github_installation_id;
        $id = array_key_exists('githubInstallationId', $data) ? $data['githubInstallationId'] : $current;
        $id = is_string($id) && $id !== '' ? strtolower($id) : null;
        // Team roles: a member with a list of websites cannot connect a GitHub account to a website.
        $limited = (bool) $request->user()?->limited_websites;
        if ($limited && $id !== $current) {
            abort(403, 'Your access is limited to some websites of the account. Ask a manager of the account to connect GitHub.');
        }
        $repository = (string) $data['repository'];
        if ($id === null) {
            if (! Input::valid('gitRepository', $repository)) {
                throw ValidationException::withMessages(['repository' => InputRules::MESSAGES['gitRepository']]);
            }

            return ['repository' => $repository, 'github_installation_id' => null, 'github_repository_id' => null, 'github_repository' => null];
        }
        // The same text for an ID of a different customer and for an ID that does not exist.
        $installation = GitHubInstallation::whereKey($id)->where('customer_id', $website->customer_id)->first();
        if (! $installation) {
            throw ValidationException::withMessages(['githubInstallationId' => 'Select a GitHub account that is connected to the customer of this website.']);
        }
        if (! $installation->isActive()) {
            throw ValidationException::withMessages(['githubInstallationId' => GitHubApp::stateError($installation)->getMessage()]);
        }
        $fullName = self::fullNameOf($repository);
        if ($fullName === null) {
            throw ValidationException::withMessages(['repository' => 'Enter the repository as OWNER/NAME, for example acme/shop.']);
        }
        if (strcasecmp(strstr($fullName, '/', true), $installation->account_login) !== 0) {
            throw ValidationException::withMessages(['repository' => "The repository must belong to the GitHub account {$installation->account_login}."]);
        }
        $same = $source !== null && $source->github_installation_id === $installation->id && $source->github_repository_id !== null
            && strcasecmp($fullName, (string) $source->github_repository) === 0;
        // A member with a list of websites cannot select a different repository of the account.
        if ($limited && ! $same) {
            abort(403, 'Your access is limited to some websites of the account. Ask a manager of the account to change the GitHub repository.');
        }
        // No change of the repository and the branch: no request to GitHub.
        if ($same && $source->branch === $data['branch']) {
            return ['repository' => $source->repository, 'github_installation_id' => $installation->id, 'github_repository_id' => $source->github_repository_id, 'github_repository' => $source->github_repository];
        }
        try {
            $found = $this->github->repository($installation, $fullName);
            $head = $this->github->head($installation, $found['id'], $found['fullName'], (string) $data['branch']);
        } catch (GitHubException $e) {
            self::refuse('repository', $e);
        }
        if ($head === null) {
            throw ValidationException::withMessages(['branch' => "The branch {$data['branch']} is not in the repository {$found['fullName']}."]);
        }
        $url = GitHubApp::WEB.'/'.$found['fullName'].'.git';
        if (! Input::valid('gitRepository', $url)) {
            throw ValidationException::withMessages(['repository' => 'Enter the repository as OWNER/NAME, for example acme/shop.']);
        }

        return ['repository' => $url, 'github_installation_id' => $installation->id, 'github_repository_id' => $found['id'], 'github_repository' => $found['fullName']];
    }

    /** "acme/shop", "https://github.com/acme/shop" or "https://github.com/acme/shop.git" gives "acme/shop", or null. */
    public static function fullNameOf(string $repository): ?string
    {
        $value = trim($repository);
        if (preg_match('#^https://github\.com/([^?\#]+?)/?$#i', $value, $m)) {
            $value = $m[1];
        }
        $value = (string) preg_replace('/\.git$/i', '', $value);

        return GitHubApp::validFullName($value) ? $value : null;
    }

    /**
     * Refuses a deploy of a source whose installation is not active, or when the panel has no
     * GitHub App (DeployController::deploy).
     *
     * @throws ValidationException
     */
    public static function requireActive(GitSource $source): void
    {
        if (! $source->usesGitHubApp()) {
            return;
        }
        $installation = GitHubInstallation::with('app')->find($source->github_installation_id);
        if (! $installation?->app) {
            throw ValidationException::withMessages(['repository' => GitHubApp::TEXTS['no_app']]);
        }
        if (! $installation->isActive()) {
            throw ValidationException::withMessages(['repository' => GitHubApp::stateError($installation)->getMessage()]);
        }
    }

    /**
     * A GitHub error as the answer of a request: 503 for a temporary error, else 422 on the field.
     *
     * @throws ValidationException|HttpException
     */
    public static function refuse(string $field, GitHubException $e): never
    {
        if ($e->temporary) {
            abort(503, $e->getMessage());
        }

        throw ValidationException::withMessages([$field => $e->getMessage()]);
    }
}
