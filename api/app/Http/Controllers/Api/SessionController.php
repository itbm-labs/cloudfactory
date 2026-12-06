<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccessToken;
use App\Services\Audit;
use App\Services\SupportSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Session controls: the sign-in sessions of the user, with the device and the client address
 * of each. The user signs out one session or all other sessions, for example after the loss
 * of a laptop (docs/security.md#session-controls).
 */
class SessionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $current = $request->user()->currentAccessToken();

        return response()->json(['data' => $this->sessions($request)->orderByDesc('last_used_at')->orderByDesc('id')->get()
            ->map(fn (AccessToken $t) => [
                'id' => $t->id,
                'device' => self::device($t),
                // Sign in as a customer: the user does not see the address of the staff member.
                'ip' => $t->kind === AccessToken::SUPPORT ? null : $t->ip,
                'createdAt' => $t->created_at?->toIso8601String(),
                'lastUsedAt' => $t->last_used_at?->toIso8601String(),
                'expiresAt' => $t->expires_at?->toIso8601String(),
                'current' => $current instanceof AccessToken && $current->id === $t->id,
                // A support session of the provider. The user sees it and can end it.
                'support' => $t->kind === AccessToken::SUPPORT,
            ])]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $session = $this->sessions($request)->findOrFail($id);
        $session->delete();
        // A sign-in session can have made plugin page and action tokens. The panel does not keep
        // the session of each token, so it removes all of them, as for a sign-out of the others.
        if ($session->kind === AccessToken::SESSION) {
            $request->user()->tokens()->where('kind', AccessToken::PLUGIN)->delete();
        }
        Audit::record($request, 'Signed out a session', $session->kind === AccessToken::SUPPORT ? SupportSession::NAME : trim("{$session->device} {$session->ip}"));

        return response()->json(null, 204);
    }

    /**
     * Signs out all sessions of the user, except the session of the request. It also ends the
     * support sessions that the user started (SupportSession), and removes the tokens of the
     * plugin pages and actions of the user. An open plugin page gets a new token at the next
     * renewal of the web panel, or when the user opens the page again.
     */
    public function destroyOthers(Request $request): JsonResponse
    {
        $current = $request->user()->currentAccessToken();
        $count = $this->sessions($request)
            ->when($current instanceof AccessToken, fn ($q) => $q->where('id', '!=', $current->id))
            ->delete() + SupportSession::endStartedBy($request->user());
        $request->user()->tokens()->where('kind', AccessToken::PLUGIN)->delete();
        Audit::record($request, 'Signed out other sessions', (string) $count);

        return response()->json(['signedOut' => $count]);
    }

    private static function device(AccessToken $token): string
    {
        return $token->kind === AccessToken::SUPPORT ? SupportSession::NAME : ($token->device ?? 'An unknown client');
    }

    private function sessions(Request $request)
    {
        return AccessToken::query()
            ->where('tokenable_type', $request->user()->getMorphClass())
            ->where('tokenable_id', $request->user()->id)
            ->whereIn('kind', [AccessToken::SESSION, AccessToken::SUPPORT])
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }
}
