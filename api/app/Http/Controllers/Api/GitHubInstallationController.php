<?php

namespace App\Http\Controllers\Api;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\GitHubApp as GitHubAppRecord;
use App\Models\GitHubInstallation;
use App\Models\GitSource;
use App\Services\Audit;
use App\Services\Git\GitHubApp;
use App\Services\Git\GitHubException;
use App\Services\Git\GitHubSources;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The GitHub accounts of the customers: the installations of the GitHub App (docs/github-app.md).
 *
 * A user starts a connection for a customer, and GitHub sends the browser back with the
 * installation ID and a user authorisation code. The panel keeps the installation only when the
 * GitHub user of that code controls the account of the installation (GitHubApp::userInstallation):
 * the user is the GitHub user of the account, or has admin access to each repository of the
 * installation on an organisation. So a forged installation ID, or access to only one repository
 * of the account, gives nothing. One installation belongs to one customer, and a user sees only the
 * installations of the customers that the user can see. A member with a list of websites cannot
 * use these routes (EnsureWebsiteList).
 */
class GitHubInstallationController extends Controller
{
    public function __construct(private GitHubApp $github) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['customerId' => ['sometimes', 'nullable', 'string', 'max:64']]);
        $app = GitHubAppRecord::current();
        $ids = $request->user()->visibleCustomerIds();
        $rows = $app ? GitHubInstallation::with('customer')
            ->when($ids !== null, fn ($q) => $q->whereIn('customer_id', $ids))
            ->when($data['customerId'] ?? null, fn ($q, $id) => $q->where('customer_id', strtolower($id)))
            ->orderBy('account_login')->orderBy('id')->get() : collect();

        return response()->json([
            // Null when the panel has no app: the web panel then shows no GitHub choice.
            'app' => $app ? ['name' => $app->name, 'slug' => $app->slug] : null,
            'data' => $rows->map(fn (GitHubInstallation $i) => self::resource($i))->all(),
        ]);
    }

    /** Starts a connection: gives the address of GitHub where the user installs the app. */
    public function connect(Request $request): JsonResponse
    {
        $data = $request->validate(['customerId' => ['sometimes', 'nullable', 'string', 'max:64']]);
        $user = $request->user();
        $customerId = isset($data['customerId']) ? strtolower($data['customerId']) : ($user->role === Role::Owner ? $user->customer_id : null);
        $customer = $customerId ? Customer::find($customerId) : null;
        if (! $customer || ! $user->canSeeCustomer($customer->id)) {
            throw ValidationException::withMessages(['customerId' => 'Select a customer that you control.']);
        }
        $app = GitHubAppRecord::current();
        abort_unless($app !== null, 409, GitHubApp::TEXTS['no_app']);
        abort_if($customer->isSuspended(), 409, 'This customer is suspended. Lift the suspension before you connect GitHub.');
        if (GitHubInstallation::where('customer_id', $customer->id)->count() >= GitHubInstallation::MAX_PER_CUSTOMER) {
            throw ValidationException::withMessages(['customerId' => 'A customer can connect '.GitHubInstallation::MAX_PER_CUSTOMER.' GitHub accounts. Remove an account first.']);
        }
        $state = Str::random(43);
        // For one use, for 10 minutes, for this user and for this customer.
        Cache::put(self::stateKey($state), ['user' => $user->id, 'customer' => $customer->id], now()->addMinutes(GitHubApp::STATE_MINUTES));

        return response()->json(['url' => $app->installUrl().'?state='.rawurlencode($state)]);
    }

    /**
     * GitHub sent the browser back after the installation. The panel keeps the installation
     * only when the GitHub user of the code controls the account of the installation.
     */
    public function callback(Request $request): JsonResponse
    {
        $data = $request->validate([
            'state' => ['required', 'string', 'max:100'],
            'installationId' => ['required', 'integer', 'min:1', 'max:9007199254740992'],
            'setupAction' => ['required', 'string', 'in:install,update,request'],
            'code' => ['nullable', 'string', 'regex:/^[A-Za-z0-9_-]{1,100}$/'],
        ]);
        $user = $request->user();
        $saved = Cache::pull(self::stateKey($data['state']));
        $customer = is_array($saved) && is_string($saved['customer'] ?? null) ? Customer::find($saved['customer']) : null;
        if (! $customer || ($saved['user'] ?? null) !== $user->id || ! $user->canSeeCustomer($customer->id) || $customer->isSuspended()) {
            throw ValidationException::withMessages(['state' => 'The connection is too old, or it is not yours. Start again in the panel.']);
        }
        if ($data['setupAction'] === 'request') {
            return response()->json(['status' => 'requested', 'message' => 'An owner of the GitHub organisation must approve the app. Then select Connect a GitHub account again, as a GitHub user with admin access to each repository of the app.'], 202);
        }
        // The app must have "Request user authorization (OAuth) during installation".
        if (! isset($data['code'])) {
            throw ValidationException::withMessages(['code' => 'GitHub gave no user authorisation. Speak to your provider.']);
        }
        $app = GitHubAppRecord::current();
        abort_unless($app !== null, 409, GitHubApp::TEXTS['no_app']);
        $id = (int) $data['installationId'];
        try {
            $entry = $this->github->userInstallation($app, $data['code'], $id);
        } catch (GitHubException $e) {
            abort_if($e->reason === 'no_access', 403, $e->getMessage());
            GitHubSources::refuse('code', $e);
        }
        $values = self::entryValues($entry);
        $existing = GitHubInstallation::where('installation_id', $id)->first();
        abort_if($existing && $existing->customer_id !== $customer->id, 409, 'This GitHub account is connected to a different customer in the panel. Remove it there first.');
        if (! $existing) {
            $others = GitHubInstallation::where('customer_id', $customer->id)
                ->whereNot(fn ($q) => $q->where('state', GitHubInstallation::REMOVED)->where('account_id', $values['account_id']))->count();
            if ($others >= GitHubInstallation::MAX_PER_CUSTOMER) {
                throw ValidationException::withMessages(['customerId' => 'A customer can connect '.GitHubInstallation::MAX_PER_CUSTOMER.' GitHub accounts. Remove an account first.']);
            }
        }
        $installation = DB::transaction(function () use ($existing, $app, $customer, $id, $values, $user) {
            $installation = $existing ?? new GitHubInstallation(['customer_id' => $customer->id, 'installation_id' => $id]);
            $installation->fill($values + ['github_app_id' => $app->id, 'connected_by' => $user->id])->save();
            // A customer that installed the app again: its websites use the new installation.
            $old = GitHubInstallation::where('customer_id', $customer->id)->where('account_id', $values['account_id'])
                ->where('state', GitHubInstallation::REMOVED)->whereKeyNot($installation->id)->get();
            foreach ($old as $row) {
                GitSource::where('github_installation_id', $row->id)->update(['github_installation_id' => $installation->id]);
                $row->delete();
            }

            return $installation;
        });
        $this->github->forgetTokens($installation->installation_id);
        $this->github->forgetRepositories($installation);
        Audit::record($request, 'Connected GitHub account', $installation->account_login, $customer->id);

        return response()->json(self::resource($installation->refresh()), $existing ? 200 : 201);
    }

    /** Removes a GitHub account from the panel. The app stays on GitHub. */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $installation = $this->find($request, $id);
        $count = $installation->gitSources()->count();
        abort_if($count > 0, 409, "{$count} websites deploy from this GitHub account. Change their repository first.");
        $this->github->forgetTokens($installation->installation_id);
        $this->github->forgetRepositories($installation);
        $installation->delete();
        Audit::record($request, 'Removed GitHub account', $installation->account_login, $installation->customer_id);

        return response()->json(null, 204);
    }

    /** The repositories that the app can read on the account. */
    public function repositories(Request $request, string $id): JsonResponse
    {
        $installation = $this->find($request, $id);
        $data = $request->validate(['search' => ['sometimes', 'nullable', 'string', 'max:100']]);
        abort_unless($installation->isActive(), 409, GitHubApp::stateError($installation)->getMessage());
        try {
            [$repositories, $truncated] = $this->github->repositories($installation, (string) ($data['search'] ?? ''));
        } catch (GitHubException $e) {
            self::refuse($e);
        }

        return response()->json(['data' => $repositories, 'repositorySelection' => $installation->repository_selection, 'truncated' => $truncated]);
    }

    /** The first 100 branches of a repository of the account. */
    public function branches(Request $request, string $id): JsonResponse
    {
        $installation = $this->find($request, $id);
        $data = $request->validate(['repository' => ['required', 'string', 'max:200']]);
        abort_unless($installation->isActive(), 409, GitHubApp::stateError($installation)->getMessage());
        $fullName = $data['repository'];
        if (! GitHubApp::validFullName($fullName) || strcasecmp(strstr($fullName, '/', true), $installation->account_login) !== 0) {
            throw ValidationException::withMessages(['repository' => "Select a repository of the GitHub account {$installation->account_login}."]);
        }
        try {
            [$repositories] = $this->github->repositories($installation);
            $repository = collect($repositories)->first(fn (array $r) => strcasecmp($r['fullName'], $fullName) === 0);
            if (! $repository) {
                throw ValidationException::withMessages(['repository' => GitHubApp::noAccess($fullName)->getMessage()]);
            }
            [$branches, $truncated] = $this->github->branches($installation, $repository['id'], $repository['fullName']);
        } catch (GitHubException $e) {
            self::refuse($e);
        }

        return response()->json(['data' => $branches, 'defaultBranch' => $repository['defaultBranch'], 'truncated' => $truncated]);
    }

    /** @return array<string, mixed> */
    public static function resource(GitHubInstallation $installation): array
    {
        return [
            'id' => $installation->id,
            'customerId' => $installation->customer_id,
            'customerName' => $installation->customer?->name,
            'installationId' => $installation->installation_id,
            'account' => $installation->account_login,
            'accountType' => $installation->account_type,
            'repositorySelection' => $installation->repository_selection,
            'state' => $installation->state,
            'settingsUrl' => $installation->settingsUrl(),
            'websites' => $installation->gitSources()->count(),
            'createdAt' => $installation->created_at?->toIso8601String(),
        ];
    }

    /** An installation of a customer that the user can see. Else "not found". */
    private function find(Request $request, string $id): GitHubInstallation
    {
        $ids = $request->user()->visibleCustomerIds();

        return GitHubInstallation::with('customer')->when($ids !== null, fn ($q) => $q->whereIn('customer_id', $ids))->findOrFail(strtolower($id));
    }

    /**
     * The columns of an installation from its entry in GET /user/installations.
     *
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private static function entryValues(array $entry): array
    {
        $account = $entry['account'] ?? null;
        if (! is_array($account) || ! is_int($account['id'] ?? null) || $account['id'] < 1
            || ! is_string($account['login'] ?? null) || ! preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,38})$/', $account['login'])
            || ! in_array($account['type'] ?? null, ['User', 'Organization'], true)
            || ! in_array($entry['repository_selection'] ?? null, ['all', 'selected'], true)) {
            throw ValidationException::withMessages(['code' => GitHubApp::TEXTS['unexpected']]);
        }

        return [
            'account_id' => $account['id'],
            'account_login' => $account['login'],
            'account_type' => $account['type'],
            'repository_selection' => $entry['repository_selection'],
            'state' => ($entry['suspended_at'] ?? null) !== null ? GitHubInstallation::SUSPENDED : GitHubInstallation::ACTIVE,
        ];
    }

    /** A GitHub error: 503 for a temporary error, else 409 with the text. */
    private static function refuse(GitHubException $e): never
    {
        abort($e->temporary ? 503 : 409, $e->getMessage());
    }

    private static function stateKey(string $state): string
    {
        return 'github:state:install:'.hash('sha256', $state);
    }
}
