<?php

namespace App\Models;

use Laravel\Sanctum\PersonalAccessToken;

/**
 * A token of the API. "kind" tells a sign-in session (the web panel) from an API token that a
 * user made, and from a support session. Only a sign-in session can change how the user signs
 * in (AuthController::isSession).
 */
class AccessToken extends PersonalAccessToken
{
    protected $table = 'personal_access_tokens';

    /** The token of a sign-in in the web panel. */
    public const SESSION = 'session';

    /** A token that a user made for a program (AuthController::createToken). */
    public const API = 'api';

    /**
     * A support session: a member of the staff of the provider uses the panel as this user
     * (SupportSessionController). "impersonator_id" is the staff member.
     */
    public const SUPPORT = 'support';

    /**
     * The token of a page or an action of a plugin, for 15 minutes (PluginController). The
     * plugin server can call the API with it.
     */
    public const PLUGIN = 'plugin';
}
