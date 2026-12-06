<?php

namespace App\Http\Middleware;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Team roles: a member of a website owner can have a list of websites (users.limited_websites,
 * docs/security.md#team-roles). Such a member uses only the routes below. The API refuses all
 * other routes, also the routes that a later change adds. EnsureActive calls this check for
 * each signed-in request.
 *
 * - The routes of the own user (OWN). The notification channels are there too, because the
 *   controller gives such a member only its personal channels.
 * - The routes of a website in the list: "websites/{id}/...".
 * - The lists that the controllers limit to the websites in the list: the websites, the jobs,
 *   the uptime checks, the uptime incidents and the usage alerts.
 * - The lists that show no data of a customer: the runtime images and the database engines.
 *   The list of the database servers, so that the member can add a database.
 *
 * The member cannot add websites, also not a staging copy, a clone or a preview of a website in
 * the list.
 */
class EnsureWebsiteList
{
    /** The routes for each user, by the first part of the path. */
    private const OWN = [
        'auth',
        'me',
        'notification-channels',
        'tokens',
    ];

    /** The routes of a website in the list that make a new website. */
    private const NEW_WEBSITES = [
        'websites/{id}/clone',
        'websites/{id}/staging',
        'websites/{websiteId}/previews',
    ];

    /** The lists that a member with a list of websites can read (GET only). */
    private const LISTS = [
        'adminer-logins/{id}',
        'database-engines',
        'database-servers',
        'jobs',
        'jobs/{id}',
        'runtime-images',
        'uptime-checks',
        'uptime-incidents',
        'usage-alerts',
        'websites',
    ];

    public static function refuse(Request $request): ?JsonResponse
    {
        $user = $request->user();
        if (! $user?->limited_websites) {
            return null;
        }
        $uri = (string) preg_replace('#^api/v1/#', '', (string) $request->route()?->uri());
        $parts = explode('/', $uri);
        if (in_array($parts[0], self::OWN, true)) {
            return null;
        }
        if ($request->isMethodSafe() && in_array($uri, self::LISTS, true)) {
            return null;
        }
        if (! $request->isMethodSafe() && in_array($uri, self::NEW_WEBSITES, true)) {
            return response()->json(['message' => 'Your access is limited to some websites of the account, so you cannot add websites. Ask a manager of the account.'], 403);
        }
        if ($parts[0] === 'websites' && isset($parts[1]) && preg_match('/^\{(\w+)\}$/', $parts[1], $name)) {
            $id = strtolower((string) $request->route($name[1]));
            if (in_array($id, $user->visibleWebsiteIds() ?? [], true)) {
                return null;
            }

            return response()->json(['message' => 'The website does not exist.'], 404);
        }

        return response()->json(['message' => 'Your access is limited to some websites of the account. Ask a manager of the account for more access.'], 403);
    }
}
