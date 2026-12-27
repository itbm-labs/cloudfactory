<?php

namespace App\Services;

use App\Enums\Role;
use App\Models\AccessToken;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Sign in as a customer (docs/security.md#support-sessions). A member of the staff of the
 * provider uses the panel as a user of a customer, with a support session. The token of the
 * session belongs to the user of the customer, so that the panel shows what that user sees.
 * The audit log records each change with the staff member (Audit::record).
 */
class SupportSession
{
    /** The name of the token of a support session. */
    public const NAME = 'Support session';

    /** A support session ends after this time. The staff member cannot make it longer. */
    public const MINUTES = 60;

    /** The staff member of a request in a support session, or null for all other requests. */
    public static function staff(Request $request): ?User
    {
        $token = $request->user()?->currentAccessToken();
        if (! $token instanceof AccessToken || $token->getAttribute('kind') !== AccessToken::SUPPORT) {
            return null;
        }
        $id = $token->getAttribute('impersonator_id');
        $cached = $request->attributes->get('support-staff');
        if ($cached instanceof User && $cached->id === $id) {
            return $cached;
        }
        $staff = User::find($id);
        $request->attributes->set('support-staff', $staff);

        return $staff;
    }

    /**
     * Refuses a request of a support session when the staff member cannot use the panel now:
     * the staff member is suspended, is outside the administrator networks, or its team role no
     * longer has the scope users:write. EnsureActive calls this check for each signed-in request.
     */
    public static function refuse(Request $request): ?JsonResponse
    {
        $token = $request->user()?->currentAccessToken();
        if (! $token instanceof AccessToken || $token->getAttribute('kind') !== AccessToken::SUPPORT) {
            return null;
        }
        $staff = self::staff($request);
        $totpMissing = $staff !== null
            && config('cloudfactory.require_totp', true)
            && in_array($staff->role, [Role::Administrator, Role::Reseller], true)
            && $staff->totp_secret === null;
        if ($staff === null || $staff->isSuspended() || $staff->must_change_password || $totpMissing || ! SecurityPolicy::allowsAddress($staff, $request->ip()) || ! in_array('users:write', $staff->sessionScopes(), true)) {
            return response()->json(['message' => 'This support session cannot continue. Go back to your own account.'], 403);
        }

        return null;
    }

    /**
     * The support session of the request for GET /v1/me, so that the web panel shows a banner.
     *
     * @return array{by: string, expiresAt: string|null}|null
     */
    public static function present(Request $request): ?array
    {
        $staff = self::staff($request);

        return $staff === null ? null : [
            'by' => $staff->name,
            'expiresAt' => $request->user()->currentAccessToken()->expires_at?->toIso8601String(),
        ];
    }

    /** Ends the support sessions that a staff member started, for example when the member is signed out. */
    public static function endStartedBy(User $staff): int
    {
        return AccessToken::where('impersonator_id', $staff->id)->delete();
    }
}
