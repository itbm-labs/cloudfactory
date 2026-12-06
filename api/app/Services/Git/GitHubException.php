<?php

namespace App\Services\Git;

/**
 * A request to GitHub that failed, or a GitHub account that the panel cannot use now. The
 * message is always a fixed text of the panel that a customer can read. It never has a value
 * from an answer of GitHub, a token, a key, a JWT, a code or an address.
 *
 * "reason" is one of: unavailable, rate_limit, app_key, suspended, removed, no_access,
 * bad_code, wrong_customer, no_app, demo, unexpected (docs/github-app.md#messages).
 */
final class GitHubException extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message, public readonly bool $temporary = false)
    {
        parent::__construct($message);
    }
}
