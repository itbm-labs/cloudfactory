<?php

namespace App\Demo;

use App\Models\GitHubApp as GitHubAppRecord;
use App\Models\GitHubInstallation;
use App\Models\GitSource;
use App\Services\Deploys\Deploys;
use App\Services\Git\GitHubApp;
use App\Services\Git\GitHubException;

/**
 * The GitHub App of the demonstration mode. It makes no request to GitHub: the repositories and
 * the branches of the sample GitHub account are in the constants below. A branch check gives the
 * commit of the last release, so that no deploy starts.
 */
class DemoGitHubApp extends GitHubApp
{
    /** The repositories of each sample installation, by the installation ID of GitHub. */
    public const REPOSITORIES = [
        55500001 => [
            ['id' => 810000001, 'fullName' => 'acme-example/api', 'private' => true, 'defaultBranch' => 'main', 'htmlUrl' => 'https://github.com/acme-example/api'],
            ['id' => 810000002, 'fullName' => 'acme-example/storefront', 'private' => false, 'defaultBranch' => 'main', 'htmlUrl' => 'https://github.com/acme-example/storefront'],
        ],
    ];

    /** The branches of each sample repository. */
    public const BRANCHES = [
        ['name' => 'main', 'protected' => true],
        ['name' => 'develop', 'protected' => false],
        ['name' => 'feature/invoice-csv', 'protected' => false],
    ];

    public function convertManifest(string $code): array
    {
        throw self::demo();
    }

    public function describeApp(GitHubAppRecord $app): array
    {
        throw self::demo();
    }

    public function userInstallation(GitHubAppRecord $app, string $code, int $installationId): array
    {
        throw self::demo();
    }

    public function installationToken(GitHubInstallation $installation, array $repositoryIds, array $permissions, bool $reuse = true, ?string $repository = null): string
    {
        throw self::demo();
    }

    public function deployToken(GitSource $source): string
    {
        $this->installationOf($source);

        return 'ghs_'.str_repeat('0', 36);
    }

    public function repositories(GitHubInstallation $installation, string $search = ''): array
    {
        $this->requireActive($installation);
        $search = trim($search);
        $list = array_values(array_filter(self::REPOSITORIES[$installation->installation_id] ?? [],
            fn (array $r) => $search === '' || stripos($r['fullName'], $search) !== false));

        return [$list, false];
    }

    public function repository(GitHubInstallation $installation, string $fullName): array
    {
        $this->requireActive($installation);
        foreach (self::REPOSITORIES[$installation->installation_id] ?? [] as $repository) {
            if (strcasecmp($repository['fullName'], $fullName) === 0) {
                return $repository;
            }
        }

        throw self::noAccess($fullName);
    }

    public function branches(GitHubInstallation $installation, int $repositoryId, string $fullName): array
    {
        $this->requireActive($installation);

        return [self::BRANCHES, false];
    }

    public function branchHead(GitSource $source, ?string $branch = null): ?string
    {
        $this->installationOf($source);
        $branch ??= $source->branch;
        if (! in_array($branch, array_column(self::BRANCHES, 'name'), true)) {
            return null;
        }

        return ($source->website ? Deploys::lastCommit($source->website) : null) ?? sha1("{$source->github_repository} {$branch}");
    }

    public function head(GitHubInstallation $installation, int $repositoryId, string $fullName, string $branch): ?string
    {
        $this->requireActive($installation);

        return in_array($branch, array_column(self::BRANCHES, 'name'), true) ? sha1("{$fullName} {$branch}") : null;
    }

    public function setCommitStatus(GitSource $source, string $sha, string $state, string $description, string $targetUrl, string $context): void {}

    public function createDeployment(GitSource $source, string $sha, string $environment, string $description, bool $production, bool $transient): int
    {
        return 1;
    }

    public function setDeploymentStatus(GitSource $source, int $deploymentId, string $state, string $description, ?string $environmentUrl, ?string $logUrl): void {}

    public function writeComment(GitSource $source, int $number, ?int $commentId, string $body): int
    {
        return $commentId ?? 1;
    }

    private function requireActive(GitHubInstallation $installation): void
    {
        if (! $installation->isActive()) {
            throw self::stateError($installation);
        }
    }

    private static function demo(): GitHubException
    {
        return new GitHubException('demo', self::TEXTS['demo']);
    }
}
