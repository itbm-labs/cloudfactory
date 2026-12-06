<?php

namespace App\Http\Controllers\Api;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\AccessToken;
use App\Models\User;
use App\Services\Audit;
use App\Services\Notifications\Devices;
use App\Services\Notifications\Notifier;
use App\Services\SupportSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Sign in as a customer (docs/security.md#support-sessions). An administrator signs in as a
 * user of a customer. A reseller signs in as a user of its own customers.
 *
 * - The staff member gives a reason, the password and, when TOTP is on, a code.
 * - Nobody signs in as an administrator, or as a user of the own account.
 * - The session ends after 60 minutes. It has the scopes of the user, but only the scopes that
 *   the staff member also has, and never the scope to make API tokens.
 * - The user gets an email with the reason, and can end the session in the list of sessions.
 * - The audit log records each change with the name of the staff member (Audit::record).
 */
class SupportSessionController extends Controller
{
    public function store(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        abort_unless(AuthController::isSession($request), 403, 'Sign in to the panel to start a support session. An API token cannot start one.');
        $staff = $request->user();
        $target = User::whereNull('plugin_id')->find($id);
        abort_if($target === null || ! $staff->canSeeCustomer($target->customer_id), 404, 'The user does not exist.');
        abort_if($target->customer_id === null, 403, 'Nobody can sign in as an administrator.');
        abort_if($staff->role === Role::Owner || $target->customer_id === $staff->customer_id, 403, 'You can sign in only as a user of your customers.');
        abort_if($target->isSuspended(), 409, 'The account of this user is suspended. Lift the suspension first.');
        abort_if((bool) $target->must_change_password, 409, 'This user has a temporary password. The user must set a new password first.');
        AuthController::confirmIdentity($request);

        $reason = trim($data['reason']);
        $current = $staff->currentAccessToken();
        $scopes = array_values(array_filter($target->sessionScopes(), fn (string $scope) => $scope !== 'tokens:write' && AuthController::tokenHas($current, $scope)));
        $token = $target->createToken(SupportSession::NAME, $scopes, now()->addMinutes(SupportSession::MINUTES));
        $token->accessToken->forceFill([
            'kind' => AccessToken::SUPPORT,
            'impersonator_id' => $staff->id,
            'ip' => $request->ip(),
            'device' => mb_substr(Devices::label((string) $request->userAgent()), 0, 100),
        ])->save();
        Audit::record($request, 'Started support session', "{$target->email}: {$reason}", $target->customer_id);
        app(Notifier::class)->supportSession($target, $reason);

        return response()->json([
            'token' => $token->plainTextToken,
            'expiresAt' => $token->accessToken->expires_at?->toIso8601String(),
        ], 201);
    }
}
