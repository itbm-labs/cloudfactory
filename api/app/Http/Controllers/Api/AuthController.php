<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureActive;
use App\Models\AccessToken;
use App\Models\AuditEntry;
use App\Models\IdentityProvider;
use App\Models\User;
use App\Services\Audit;
use App\Services\Branding;
use App\Services\InterfacePreferences;
use App\Services\LoginThrottle;
use App\Services\Notifications\Devices;
use App\Services\Notifications\Notifier;
use App\Services\Notifications\Senders;
use App\Services\Passkeys;
use App\Services\SecurityPolicy;
use App\Services\Sso\SingleSignOn;
use App\Services\SupportSession;
use App\Services\Totp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\NewAccessToken;

/** FR-103 and FR-104: sign in, and API tokens with scopes and an expiry date. */
class AuthController extends Controller
{
    /**
     * Sign in with an email and a password, and a TOTP code when TOTP is on for the account.
     * The answer holds a session token.
     *
     * The panel checks the password first. A wrong email or password gives an error at once.
     * When the password is correct and the account has TOTP, the panel asks for the code: the
     * client then sends the same request with the code. An account with no TOTP needs no code.
     * Thus the answer shows that a password is correct to a person who does not have the
     * second factor. The limit of failed attempts (CF-12) applies to the password and to the
     * code.
     *
     * CF-12: each account has its own limit of failed attempts. CF-14: the panel checks a
     * password hash also when the email is not known, so that the time does not show which
     * emails have accounts. CF-08: the users of a suspended customer cannot sign in.
     */
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:1000'],
            'totp' => ['nullable', 'digits:6'],
            // A random ID that the web panel keeps in the browser. A sign-in from a different
            // device gives an email to the user.
            'deviceId' => ['nullable', 'string', 'max:100'],
        ]);
        // The panel keeps each email in lower case (adversarial review, finding A1-02).
        $data['email'] = User::normalEmail($data['email']);
        $ip = (string) $request->ip();
        if ($seconds = LoginThrottle::lockedFor($data['email'], $ip)) {
            return response()->json(['message' => "Too many failed attempts. Try again in {$seconds} seconds."], 429)
                ->header('Retry-After', (string) $seconds);
        }
        // Nobody signs in as the user of a plugin. Only the token of the plugin uses it.
        $user = User::where('email', $data['email'])->whereNull('plugin_id')->first();
        $passwordOk = Hash::check($data['password'], $user?->password ?? self::dummyHash()) && $user;
        // Audit finding S8: with no second factor, the answer for a suspended account must not
        // show that the password is correct.
        if (! $passwordOk || ($user->isSuspended() && ! $user->totp_secret)) {
            self::failed($data['email'], $ip);
            throw ValidationException::withMessages(['email' => 'The email or the password is not correct.']);
        }
        $code = $data['totp'] ?? '';
        if ($user->totp_secret && $code === '') {
            // Not a failed attempt: the client does not know that the account has TOTP before
            // this answer. "totpRequired" tells the client to ask for the code.
            return response()->json([
                'message' => 'Type the code from your authenticator app.',
                'errors' => ['totp' => ['Type the code from your authenticator app.']],
                'totpRequired' => true,
            ], 422);
        }
        // The code is checked (and used up) only after a correct password.
        if (! Totp::consume($user, $code)) {
            self::failed($data['email'], $ip);
            throw ValidationException::withMessages(['totp' => 'The code is not correct. A code works one time only.']);
        }
        // Adversarial review, finding A1-10: a temporary password stops after some time. The
        // user has shown the correct password, so the answer can give the reason.
        if ($user->must_change_password && $user->temporary_password_at && $user->temporary_password_at->lt(now()->subHours(UserController::TEMPORARY_PASSWORD_HOURS))) {
            return response()->json(['message' => 'This temporary password is too old. Ask your provider for a new temporary password.'], 403);
        }
        if ($user->isSuspended()) {
            // A user who gave a correct code has shown more than the password, and gets the reason.
            return response()->json(['message' => 'This account is suspended. Contact your provider.'], 403);
        }
        LoginThrottle::clear($data['email'], $ip);

        return self::startSession($request, $user, $user->totp_secret ? 'Signed in with password and TOTP' : 'Signed in with password');
    }

    /**
     * Makes the session token of a sign-in, records the sign-in, and sends an email when the
     * device is new. The token expires after 12 hours.
     */
    public static function startSession(Request $request, User $user, string $action): JsonResponse
    {
        $request->setUserResolver(fn () => $user);
        // Session controls: an administrator signs in only from the networks of the policy.
        if (! SecurityPolicy::allowsAddress($user, $request->ip())) {
            Audit::record($request, 'Refused administrator sign-in from a network that is not allowed', "{$user->email} from {$request->ip()}");
            abort(403, self::NETWORK_REFUSED);
        }
        $token = self::sessionToken($user);
        $token->accessToken->forceFill(['ip' => $request->ip(), 'device' => mb_substr(Devices::label((string) $request->userAgent()), 0, 100)])->save();
        Audit::record($request, $action, $user->email);
        if (Devices::seen($user, $request)) {
            app(Notifier::class)->newDevice($user, Devices::label((string) $request->userAgent()), (string) $request->ip());
        }

        return response()->json(['token' => $token->plainTextToken, 'expiresAt' => $token->accessToken->expires_at?->toIso8601String()]);
    }

    /**
     * A new sign-in session of the user, with the scopes of its team role. It expires after
     * 12 hours.
     */
    public static function sessionToken(User $user, ?\DateTimeInterface $expires = null): NewAccessToken
    {
        $token = $user->createToken(self::SESSION, $user->sessionScopes(), $expires ?? now()->addHours(12));
        $token->accessToken->forceFill(['kind' => AccessToken::SESSION])->save();

        return $token;
    }

    /**
     * The ways to sign in that the sign-in page shows, for the domain of the request. A person
     * who has not signed in can read it.
     */
    public function methods(Request $request): JsonResponse
    {
        // The link to set a new password needs an SMTP server: the server of the reseller that
        // has this panel domain, else the server of the panel.
        $reseller = Branding::resellerForHost($request->getHost());

        return response()->json([
            'passwordReset' => Senders::server($reseller) !== null,
            // FR-103: a passkey works only on a panel domain (Passkeys::rpIds).
            'passkeys' => Passkeys::rpIdFor($request->getHost()) !== null,
            // Single sign-on works only on the panel domain (SingleSignOn::baseUrl).
            'providers' => SingleSignOn::baseUrl($request) === null ? [] : IdentityProvider::where('enabled', true)->orderBy('name')->get(['id', 'name'])
                ->map(fn (IdentityProvider $p) => ['id' => $p->id, 'name' => $p->name])->all(),
        ])->header('Cache-Control', 'no-cache');
    }

    /** The name of the token of a sign-in. */
    public const SESSION = 'Web session';

    /** The answer to an administrator outside the networks of the security policy. */
    public const NETWORK_REFUSED = 'Administrators cannot use the panel from this network. Use an allowed network, or ask a different administrator to change the administrator networks.';

    /** Counts a failed sign-in, and records the lock in the audit log when the attempt starts one. */
    private static function failed(string $email, string $ip): void
    {
        if (LoginThrottle::fail($email, $ip)) {
            Audit::system('Locked sign-in after failed attempts', "{$email} from {$ip}");
        }
    }

    /**
     * Audit finding S8: sign out. The panel deletes the token of this request, so that a copy
     * of the token does not work after the sign-out.
     */
    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()->currentAccessToken();
        if (SupportSession::staff($request)) {
            Audit::record($request, 'Ended support session', $request->user()->email);
        }
        if ($token && method_exists($token, 'delete')) {
            $token->delete();
        }

        return response()->json(null, 204);
    }

    /**
     * R-01: change the password. The user gives the current password and, when TOTP is on, a
     * code. The panel then signs out all other sessions of the user. Audit finding S8: it also
     * deletes the API tokens of the user, because a person who knew the old password could
     * make a token.
     */
    public function changePassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'currentPassword' => ['required', 'string'],
            'password' => ['required', 'string', 'confirmed', 'different:currentPassword', Password::min(12)],
            'totp' => ['nullable', 'digits:6'],
        ]);
        $user = self::sessionUser($request);
        self::withIdentityLock($user, fn () => self::checkSecondFactor($user, $data['currentPassword'], $data['totp'] ?? '', 'currentPassword'));
        $user->forceFill(['password' => $data['password'], 'must_change_password' => false, 'temporary_password_at' => null])->save();
        $current = $user->currentAccessToken();
        $user->tokens()->when($current?->id, fn ($q, $id) => $q->where('id', '!=', $id))->delete();
        SupportSession::endStartedBy($user);
        Audit::record($request, 'Changed password', $user->email);

        return response()->json(null, 204);
    }

    /**
     * R-01: the first step to turn on TOTP. The panel makes a new key and keeps it for 10 minutes.
     * TOTP is on only after the user confirms a code from the app (enableTotp).
     */
    public function setupTotp(Request $request): JsonResponse
    {
        $user = self::sessionUser($request);
        if ($user->totp_secret) {
            return response()->json(['message' => 'TOTP is already on. Turn it off first.'], 409);
        }
        $secret = Totp::generateSecret();
        Cache::put(self::pendingTotpKey($user), Crypt::encryptString($secret), now()->addMinutes(10));
        $issuer = rawurlencode((string) config('app.name', 'Cloudfactory'));

        return response()->json([
            'secret' => $secret,
            'uri' => "otpauth://totp/{$issuer}:".rawurlencode($user->email)."?secret={$secret}&issuer={$issuer}&algorithm=SHA1&digits=6&period=30",
        ]);
    }

    /** R-01: turns on TOTP with the key from setupTotp, the password and a code from the app. */
    public function enableTotp(Request $request): JsonResponse
    {
        $data = $request->validate(['password' => ['required', 'string'], 'code' => ['required', 'digits:6']]);
        $user = self::sessionUser($request);
        if ($user->totp_secret) {
            return response()->json(['message' => 'TOTP is already on. Turn it off first.'], 409);
        }
        self::withIdentityLock($user, function () use ($data, $user) {
            if (! Hash::check($data['password'], $user->password)) {
                throw ValidationException::withMessages(['password' => 'The password is not correct.']);
            }
        });
        $pending = Cache::get(self::pendingTotpKey($user));
        if (! $pending) {
            throw ValidationException::withMessages(['code' => 'Start the setup again. The key is valid for 10 minutes.']);
        }
        $secret = Crypt::decryptString($pending);
        $step = Totp::step($secret, $data['code']);
        if ($step === null) {
            throw ValidationException::withMessages(['code' => 'The code is not correct. Check the time on your device.']);
        }
        $user->forceFill(['totp_secret' => $secret, 'totp_last_step' => $step])->save();
        Cache::forget(self::pendingTotpKey($user));
        Audit::record($request, 'Set up TOTP', $user->email);

        return response()->json(null, 204);
    }

    /** R-01: turns off TOTP. The user gives the password and a code. */
    public function disableTotp(Request $request): JsonResponse
    {
        $data = $request->validate(['password' => ['required', 'string'], 'code' => ['required', 'digits:6']]);
        $user = self::sessionUser($request);
        if (! $user->totp_secret) {
            return response()->json(null, 204);
        }
        self::withIdentityLock($user, fn () => self::checkSecondFactor($user, $data['password'], $data['code'], 'password', 'code'));
        $user->forceFill(['totp_secret' => null, 'totp_last_step' => null])->save();
        SupportSession::endStartedBy($user);
        Audit::record($request, 'Removed TOTP', $user->email);

        return response()->json(null, 204);
    }

    /**
     * R-01: only a sign-in session can change how the user signs in. An API token cannot, also
     * when it has all scopes.
     */
    public static function sessionUser(Request $request): User
    {
        abort_if(SupportSession::staff($request) !== null, 403, 'A support session cannot change how the user signs in.');
        abort_unless(self::isSession($request), 403, 'Sign in to the panel to change your sign-in settings. An API token cannot change them.');

        return $request->user();
    }

    /**
     * Adversarial review, finding A7-01: the user of a plugin is an administrator, and the
     * scopes of its token are its only limit. Some requests give a secret or make a path to a
     * server, and a scope to read does not show that. No plugin can make these requests, also
     * not with the token of a page or an action that it gets for a user (AccessToken::PLUGIN).
     */
    public static function refusePlugin(Request $request): void
    {
        $token = $request->user()?->currentAccessToken();
        abort_if($request->user()?->plugin_id !== null || ($token instanceof AccessToken && $token->getAttribute('kind') === AccessToken::PLUGIN), 403, 'A plugin cannot make this request.');
    }

    /** True when the request has the token of a sign-in, and not an API token. */
    public static function isSession(Request $request): bool
    {
        $token = $request->user()?->currentAccessToken();

        return $token instanceof AccessToken && $token->getAttribute('kind') === AccessToken::SESSION;
    }

    /**
     * Audit finding F09: a change to an administrator account needs the password of the user who
     * makes the change and, when TOTP is on, a code. Thus a person who has only a stolen session
     * cannot take the other administrator accounts. After 5 wrong attempts, the user waits
     * 15 minutes.
     *
     * @throws ValidationException
     */
    public static function confirmIdentity(Request $request): void
    {
        $data = $request->validate([
            'password' => ['required', 'string'],
            'totp' => ['nullable', 'digits:6'],
        ], ['password.required' => 'Type your password to confirm this change.']);
        $user = $request->user();
        self::withIdentityLock($user, fn () => self::checkSecondFactor($user, $data['password'], $data['totp'] ?? '', 'password'));
    }

    /**
     * Runs a check of the password or of a TOTP code of a signed-in user. After 5 failed
     * checks, the user cannot do a new check for 15 minutes. Without this lock, a person with
     * a stolen token could try passwords and codes with only the rate limit of the route
     * (adversarial review, finding A1-03).
     *
     * @throws ValidationException
     */
    private static function withIdentityLock(User $user, \Closure $check): void
    {
        $key = "confirm-identity:{$user->id}";
        if (RateLimiter::tooManyAttempts($key, 5)) {
            $seconds = RateLimiter::availableIn($key);
            abort(response()->json(['message' => "Too many failed attempts. Try again in {$seconds} seconds."], 429)->header('Retry-After', (string) $seconds));
        }
        try {
            $check();
        } catch (ValidationException $e) {
            if (RateLimiter::hit($key, 15 * 60) === 5) {
                Audit::system('Locked password and code checks after failed attempts', $user->email);
            }
            throw $e;
        }
        RateLimiter::clear($key);
    }

    /** @throws ValidationException */
    private static function checkSecondFactor(User $user, string $password, string $code, string $passwordField, string $codeField = 'totp'): void
    {
        if (! Hash::check($password, $user->password)) {
            throw ValidationException::withMessages([$passwordField => 'The password is not correct.']);
        }
        if (! Totp::consume($user, $code)) {
            throw ValidationException::withMessages([$codeField => 'The code is not correct.']);
        }
    }

    private static function pendingTotpKey(User $user): string
    {
        return "totp-setup:{$user->id}";
    }

    /**
     * CF-14: a fixed hash of a random password that nobody knows. It has the default cost
     * (BCRYPT_ROUNDS=12), so a check for an unknown email takes the same time as a check for a
     * real account. The panel does not make a new hash for each request, because that takes more
     * time than a check.
     */
    public const DUMMY_HASH = '$2y$12$XePybNj9/.6zjnbETTpgDOEnx7ObhvG05470wrnl1SEGb3vnQR9bW';

    /**
     * The dummy hash for the current hash settings. If the settings are not the default, the panel
     * makes one hash with these settings and keeps it in the cache for all later requests.
     */
    public static function dummyHash(): string
    {
        if (! Hash::needsRehash(self::DUMMY_HASH)) {
            return self::DUMMY_HASH;
        }
        $key = 'auth:dummy-hash:'.hash('sha256', json_encode([config('hashing.driver'), config('hashing.bcrypt'), config('hashing.argon')]));

        return Cache::rememberForever($key, fn () => Hash::make(Str::random(40)));
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role->value,
            // The role of the user in the team of its account, and the scopes of this token.
            // The web panel shows only the pages of these scopes.
            'teamRole' => $user->team_role->value,
            'scopes' => self::scopes($user->currentAccessToken()),
            // The member sees only the websites of its list (EnsureWebsiteList).
            'limitedWebsites' => (bool) $user->limited_websites,
            // Sign in as a customer: the staff member of a support session, for a banner.
            'supportSession' => SupportSession::present($request),
            'customerId' => $user->customer_id,
            'totpEnabled' => $user->totp_secret !== null,
            // The user has a temporary password. The API refuses all other work until the user
            // sets a new password (EnsureActive).
            'mustChangePassword' => (bool) $user->must_change_password,
            // Audit finding F09: an administrator or a reseller must turn on TOTP. The API
            // refuses all other work in a sign-in session until then (EnsureActive).
            'totpSetupRequired' => EnsureActive::totpSetupRequired($request),
            // Adversarial review, finding X1-08: the notices are audit data. A token with a
            // small scope does not get them.
            'securityNotices' => self::isSession($request) || $user->tokenCan('audit:read') ? self::securityNotices($user) : [],
            // White label: the brand that this user sees.
            'brand' => Branding::forUser($user),
            // The theme and the language that the user chose. Null: the default of the brand.
            'interface' => InterfacePreferences::of($user),
        ]);
    }

    /** The audit actions that change who can sign in as an administrator. */
    public const ADMINISTRATOR_CHANGES = [
        'Changed role of administrator',
        'Created administrator',
        'Deleted administrator',
        'Reset password and removed TOTP of administrator',
        'Reset password of administrator',
    ];

    /**
     * Audit finding F09: each administrator sees the changes that a different person made to
     * the administrator accounts in the last 7 days. A person who took one account cannot
     * change the other accounts with no notice. A new administrator gets no notice that its
     * own account was made.
     *
     * @return list<array{action: string, target: string, actor: string, at: string|null}>
     */
    private static function securityNotices(User $user): array
    {
        if (! $user->isAdministrator()) {
            return [];
        }

        return AuditEntry::whereIn('action', self::ADMINISTRATOR_CHANGES)
            ->where('created_at', '>=', now()->subDays(7))
            ->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', '!=', $user->id))
            // The target is the email, and for a new administrator also the team role:
            // "jo@example.com (Support)".
            ->whereNot(fn ($q) => $q->where('action', 'Created administrator')->where(fn ($q) => $q->where('target', $user->email)
                ->orWhereRaw('substr(target, 1, ?) = ?', [mb_strlen($user->email) + 2, "{$user->email} ("])))
            ->latest('id')->limit(10)->get()
            // Only a sign-in session makes these changes, so the notice gives the name only.
            ->map(fn (AuditEntry $e) => ['action' => $e->action, 'target' => $e->target, 'actor' => str_replace(' (token '.self::SESSION.')', '', $e->actor), 'at' => $e->created_at?->toIso8601String()])
            ->all();
    }

    public function tokens(Request $request): JsonResponse
    {
        // The sign-in sessions are in GET /v1/me/sessions (SessionController).
        return response()->json(['data' => $request->user()->tokens()->where('kind', AccessToken::API)->latest()->get()->map(fn ($t) => [
            'id' => $t->id,
            'name' => $t->name,
            'scopes' => $t->abilities,
            'createdAt' => $t->created_at?->toIso8601String(),
            'expiresAt' => $t->expires_at?->toIso8601String(),
            'lastUsedAt' => $t->last_used_at?->toIso8601String(),
        ])]);
    }

    /**
     * CF-02: a new token can have only the scopes of the token that makes it. The user must
     * also give their password, and their TOTP code when TOTP is on.
     */
    public function createToken(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'scopes' => ['required', 'array', 'min:1'],
            'scopes.*' => ['distinct', Rule::in(config('cloudfactory.scopes'))],
            // FR-104: each token has an expiry date.
            'expiresInDays' => ['required', 'integer', 'min:1', 'max:365'],
            'password' => ['required', 'string'],
            'totp' => ['nullable', 'digits:6'],
        ]);
        $user = $request->user();
        $current = $user->currentAccessToken();
        $wider = array_values(array_filter($data['scopes'], fn (string $scope) => ! self::tokenHas($current, $scope)));
        if ($wider) {
            return response()->json(['message' => 'A new token cannot have scopes that this token does not have: '.implode(', ', $wider).'.'], 403);
        }
        self::withIdentityLock($user, fn () => self::checkSecondFactor($user, $data['password'], $data['totp'] ?? '', 'password'));
        // Adversarial review, finding A1-13: the name of a sign-in session is not available
        // for an API token, and a new token does not live longer than the token that makes it.
        if (strcasecmp(trim($data['name']), self::SESSION) === 0) {
            throw ValidationException::withMessages(['name' => 'This name is reserved. Give a different name.']);
        }
        $expires = now()->addDays($data['expiresInDays']);
        if (! self::isSession($request) && $current?->expires_at && $expires->gt($current->expires_at)) {
            $expires = $current->expires_at;
        }
        $token = $user->createToken($data['name'], $data['scopes'], $expires);
        Audit::record($request, 'Created API token', $data['name']);

        return response()->json([
            'id' => $token->accessToken->id,
            'token' => $token->plainTextToken,
            'scopes' => $data['scopes'],
            'expiresAt' => $token->accessToken->expires_at?->toIso8601String(),
        ], 201);
    }

    /**
     * The scopes of a token, in the order of the configuration. A token with "*" has all.
     *
     * @return list<string>
     */
    private static function scopes(mixed $token): array
    {
        if (! $token || ! method_exists($token, 'can')) {
            return [];
        }

        return array_values(array_filter(config('cloudfactory.scopes'), fn (string $scope) => self::tokenHas($token, $scope)));
    }

    /** A write scope also gives the read scope of the same area (EnsureScope). */
    public static function tokenHas(mixed $token, string $scope): bool
    {
        if (! $token || ! method_exists($token, 'can')) {
            return false;
        }

        return $token->can($scope) || (str_ends_with($scope, ':read') && $token->can(substr($scope, 0, -5).':write'));
    }

    public function revokeToken(Request $request, int $id): JsonResponse
    {
        $token = $request->user()->tokens()->findOrFail($id);
        $token->delete();
        Audit::record($request, 'Revoked API token', $token->name);

        return response()->json(null, 204);
    }
}
