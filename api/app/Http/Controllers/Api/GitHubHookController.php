<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Git\GitHubEvents;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The webhook of the GitHub App (docs/github-app.md#the-webhook-of-the-app). GitHub sends the
 * events of all installations to this address. The signature with the webhook secret of the
 * app is the only credential (GitHubEvents).
 */
class GitHubHookController extends Controller
{
    public function handle(Request $request, GitHubEvents $events): JsonResponse
    {
        [$status, $answer] = $events->handle($request);

        return response()->json($answer, $status);
    }
}
