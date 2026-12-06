<?php

namespace App\Demo;

use App\Models\AgentJob;
use App\Models\WebsiteApp;

/**
 * The install of an app by the demonstration agent (App\Services\Apps\Apps). The agent
 * downloads nothing and runs no command. It gives the version of the app, as a real agent does.
 */
final class DemoApps
{
    /** @return array{app: array{version: string}} */
    public static function result(AgentJob $job): array
    {
        $app = WebsiteApp::where('website_id', $job->website_id)->first();

        return ['app' => ['version' => (string) ($app?->app_version ?? '')]];
    }
}
