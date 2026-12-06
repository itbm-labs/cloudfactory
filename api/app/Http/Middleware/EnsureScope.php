<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * FR-104: check the scope of the API token. A GET or HEAD request needs "<area>:read".
 * Other methods need "<area>:write". A token with the "*" ability has all scopes. A route of
 * two areas, for example "scope:plugins,packs", needs the scope of one of them. A route can
 * also name the scope, for example "scope:platform:write" for a GET that shows a secret.
 */
class EnsureScope
{
    public function handle(Request $request, Closure $next, string ...$areas): Response
    {
        $suffix = $request->isMethodSafe() ? ':read' : ':write';
        $token = $request->user()?->currentAccessToken();
        $needed = array_map(fn (string $area) => str_contains($area, ':') ? $area : $area.$suffix, $areas);

        // A write scope also gives read access.
        $allowed = $token && collect($needed)->contains(fn (string $scope) => $token->can($scope) || (str_ends_with($scope, ':read') && $token->can(substr($scope, 0, -5).':write')));
        if (! $allowed) {
            $abilities = implode(' or ', $needed);

            return response()->json(['message' => "The token does not have the {$abilities} scope."], 403);
        }

        return $next($request);
    }
}
