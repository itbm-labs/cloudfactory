<?php

use App\Http\Controllers\Api\GitHubAppController;
use App\Http\Controllers\Api\GitHubHookController;
use App\Http\Controllers\Api\GitHubInstallationController;
use Illuminate\Support\Facades\Route;

// The GitHub App of the panel and the GitHub accounts of the customers (docs/github-app.md).

// The webhook of the app. The signature with the webhook secret of the app is the only credential.
Route::post('hooks/github', [GitHubHookController::class, 'handle'])->middleware('throttle:300,1,post-hooks-github');

// The app of the panel. Only an administrator.
Route::middleware(['signed-in', 'admin', 'scope:platform'])->group(function () {
    Route::get('github/app', [GitHubAppController::class, 'show']);
    Route::patch('github/app', [GitHubAppController::class, 'update'])->middleware('throttle:10,1,patch-github-app');
    Route::delete('github/app', [GitHubAppController::class, 'destroy']);
    Route::post('github/app/callback', [GitHubAppController::class, 'callback'])->middleware('throttle:10,1,post-github-app-callback');
    Route::post('github/app/manifest', [GitHubAppController::class, 'manifest'])->middleware('throttle:10,1,post-github-app-manifest');
});

// The GitHub accounts of the customers and their repositories. A member with a list of
// websites cannot use these routes (EnsureWebsiteList refuses each path that is not in its lists).
Route::middleware(['signed-in', 'scope:websites'])->group(function () {
    Route::get('github/installations', [GitHubInstallationController::class, 'index']);
    Route::post('github/installations/callback', [GitHubInstallationController::class, 'callback'])->middleware('throttle:10,1,post-github-installations-callback');
    Route::post('github/installations/connect', [GitHubInstallationController::class, 'connect'])->middleware('throttle:10,1,post-github-installations-connect');
    Route::delete('github/installations/{id}', [GitHubInstallationController::class, 'destroy']);
    Route::get('github/installations/{id}/branches', [GitHubInstallationController::class, 'branches'])->middleware('throttle:60,1,get-github-installations-x-branches');
    Route::get('github/installations/{id}/repositories', [GitHubInstallationController::class, 'repositories'])->middleware('throttle:60,1,get-github-installations-x-repositories');
});
