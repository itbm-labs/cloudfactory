<?php

namespace App\Http\Controllers\Api;

use App\Enums\Role;
use App\Enums\TeamRole;
use App\Http\Controllers\Controller;
use App\Models\AccessToken;
use App\Models\User;
use App\Models\Website;
use App\Services\Audit;
use App\Services\SupportSession;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The team of the own account of the user: the other users of the same customer, or the other
 * administrators of the provider. A manager adds members, changes their team roles and removes
 * them (docs/security.md#team-roles).
 *
 * Obey these rules:
 *
 * - A user cannot give a role with more scopes than its own token, and cannot change a member
 *   who has more scopes (the rule of CF-02 for tokens).
 * - Each account keeps at least one manager.
 * - A change to the administrators needs a sign-in session, the password and, when TOTP is on,
 *   a code (audit finding F09).
 * - A new role removes the sessions and the API tokens of the member, so the old scopes stop.
 * - A collaborator or a viewer of a website owner can have a list of websites
 *   (EnsureWebsiteList). Null gives all websites of the account.
 */
class TeamController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'data' => $this->members($user)->orderBy('name')->orderBy('id')->get()->map(fn (User $u) => self::present($u)),
            // The roles that a member of this account can have.
            'roles' => array_map(fn (TeamRole $r) => ['value' => $r->value, 'label' => $r->label(), 'description' => $r->description()], TeamRole::for($user->role)),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        UserController::normalEmail($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')],
            'teamRole' => ['required', Rule::in(array_map(fn (TeamRole $r) => $r->value, TeamRole::for($user->role)))],
            ...self::WEBSITE_RULES,
        ]);
        $role = TeamRole::from($data['teamRole']);
        $websites = $this->websiteList($user, $role, $data['websiteIds'] ?? null);
        $this->refuseWider($request, $role);
        $this->confirmForAdministrators($request);
        $member = DB::transaction(function () use ($data, $user, $role, $websites, &$password) {
            [$member, $password] = UserController::make($data['name'], $data['email'], $user->customer);
            $member->forceFill(['team_role' => $role, 'limited_websites' => $websites !== null])->save();
            $member->websites()->sync($websites ?? []);

            return $member;
        });
        Audit::record($request, $user->isAdministrator() ? 'Created administrator' : 'Added team member', "{$member->email} ({$role->label()})", $user->customer_id);

        return response()->json(self::present($member) + ['temporaryPassword' => $password], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $member = $this->find($user, $id);
        $data = $request->validate([
            'teamRole' => ['sometimes', 'required', Rule::in(array_map(fn (TeamRole $r) => $r->value, TeamRole::for($user->role)))],
            ...self::WEBSITE_RULES,
        ]);
        $role = isset($data['teamRole']) ? TeamRole::from($data['teamRole']) : $member->team_role;
        // Without websiteIds, the member keeps its list. A manager has no list.
        $websites = $this->websiteList($user, $role, array_key_exists('websiteIds', $data) ? $data['websiteIds'] : ($member->visibleWebsiteIds() ?? null), array_key_exists('websiteIds', $data));
        abort_if($member->id === $user->id, 403, 'You cannot change your own team role. Ask a different manager.');
        $this->refuseWider($request, $member->team_role);
        $this->refuseWider($request, $role);
        $this->keepManager($user, $member, $role);
        $this->confirmForAdministrators($request);
        $limited = $websites !== null;
        $scopesChange = $member->team_role !== $role || $member->limited_websites !== $limited;
        $old = $member->visibleWebsiteIds();
        if ($old !== null) {
            sort($old);
        }
        $listChange = $limited && $websites !== $old;
        DB::transaction(function () use ($user, $member, $role, $websites, $limited, $scopesChange) {
            $this->keepManager($user, $member, $role, lock: true);
            $member->forceFill(['team_role' => $role, 'limited_websites' => $limited])->save();
            $member->websites()->sync($websites ?? []);
            // The sessions and the tokens of the member have the scopes of the old role, and so
            // have the support sessions that the member started.
            if ($scopesChange) {
                $member->tokens()->delete();
                SupportSession::endStartedBy($member);
            }
        });
        if ($scopesChange) {
            Audit::record($request, $user->isAdministrator() ? 'Changed role of administrator' : 'Changed team role', "{$member->email} ({$role->label()}".($limited ? ', chosen websites' : '').')', $user->customer_id);
        } elseif ($listChange) {
            Audit::record($request, 'Changed websites of team member', $member->email, $user->customer_id);
        }

        return response()->json(self::present($member->fresh()));
    }

    /**
     * Session controls: signs out all sign-in sessions of a member, for example after the loss
     * of a laptop. The API tokens of the member stay.
     */
    public function signOut(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $member = $this->find($user, $id);
        abort_if($member->id === $user->id, 403, 'Sign out your own sessions in the settings.');
        $this->refuseWider($request, $member->team_role);
        $count = $member->tokens()->whereIn('kind', [AccessToken::SESSION, AccessToken::SUPPORT])->delete() + SupportSession::endStartedBy($member);
        // The tokens of the plugin pages and actions of the member are not sessions, but they
        // come from a session.
        $member->tokens()->where('kind', AccessToken::PLUGIN)->delete();
        Audit::record($request, 'Signed out team member', $member->email, $user->customer_id);

        return response()->json(['signedOut' => $count]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $member = $this->find($user, $id);
        abort_if($member->id === $user->id, 403, 'You cannot remove your own user.');
        $this->refuseWider($request, $member->team_role);
        $this->keepManager($user, $member, null);
        $this->confirmForAdministrators($request);
        DB::transaction(function () use ($user, $member) {
            $this->keepManager($user, $member, null, lock: true);
            $member->tokens()->delete();
            $member->delete();
        });
        Audit::record($request, $user->isAdministrator() ? 'Deleted administrator' : 'Removed team member', $member->email, $user->customer_id);

        return response()->json(null, 204);
    }

    /** @return array<string, mixed> */
    public static function present(User $u): array
    {
        $websites = $u->visibleWebsiteIds();
        if ($websites !== null) {
            sort($websites);
        }

        // Null: all websites of the account.
        return UserController::present($u) + ['websiteIds' => $websites];
    }

    /** The rules for the list of websites of a member. */
    private const WEBSITE_RULES = [
        'websiteIds' => ['sometimes', 'nullable', 'array', 'max:1000'],
        'websiteIds.*' => ['string', 'max:26', 'distinct'],
    ];

    /**
     * The list of websites for a member with this role, in the form that the panel keeps: the
     * IDs in lower case and in order. Null gives all websites of the account.
     *
     * @param  list<string>|null  $ids
     * @return list<string>|null
     */
    private function websiteList(User $user, TeamRole $role, ?array $ids, bool $given = true): ?array
    {
        if ($ids === null) {
            return null;
        }
        if ($user->role !== Role::Owner || ! in_array($role, [TeamRole::Collaborator, TeamRole::Viewer], true)) {
            // A change to a manager removes the list, unless the request gives one.
            if ($given) {
                throw ValidationException::withMessages(['websiteIds' => 'Only a collaborator or a viewer of a website owner can have a list of websites.']);
            }

            return null;
        }
        $ids = array_values(array_unique(array_map('strtolower', $ids)));
        sort($ids);
        $found = Website::where('customer_id', $user->customer_id)->whereIn('id', $ids)->count();
        if ($found !== count($ids)) {
            throw ValidationException::withMessages(['websiteIds' => 'Give only websites of your account.']);
        }

        return $ids;
    }

    /** The users of the account of the user. The users of plugins are not members. */
    private function members(User $user): Builder
    {
        return User::query()->whereNull('plugin_id')
            ->when($user->customer_id === null, fn (Builder $q) => $q->whereNull('customer_id'), fn (Builder $q) => $q->where('customer_id', $user->customer_id));
    }

    private function find(User $user, int $id): User
    {
        return $this->members($user)->findOrFail($id);
    }

    /** The scopes of the role must be scopes of the token of the request. */
    private function refuseWider(Request $request, TeamRole $role): void
    {
        $token = $request->user()->currentAccessToken();
        $wider = array_filter($role->scopes($request->user()->role), fn (string $scope) => ! AuthController::tokenHas($token, $scope));
        abort_if($wider !== [], 403, "Only a user with all the scopes of the role {$role->label()} can give or change it.");
    }

    /** Each account keeps at least one manager. */
    private function keepManager(User $user, User $member, ?TeamRole $role, bool $lock = false): void
    {
        if ($lock) {
            $member = $this->members($user)->whereKey($member->id)->lockForUpdate()->firstOrFail();
        }
        if ($member->team_role !== TeamRole::Manager || $role === TeamRole::Manager) {
            return;
        }
        $query = $this->members($user)->where('id', '!=', $member->id)->where('team_role', TeamRole::Manager->value);
        $others = $lock ? $query->lockForUpdate()->get(['id'])->isNotEmpty() : $query->exists();
        abort_unless($others, 409, 'The account must keep at least one manager. Make a different member a manager first.');
    }

    /** Audit finding F09: a change to the administrators needs a sign-in session and the identity of the user. */
    private function confirmForAdministrators(Request $request): void
    {
        if ($request->user()->role !== Role::Administrator) {
            return;
        }
        abort_unless(AuthController::isSession($request), 403, 'Sign in to the panel to change administrators. An API token cannot change them.');
        AuthController::confirmIdentity($request);
    }
}
