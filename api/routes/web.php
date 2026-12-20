<?php

use App\Demo\DemoServerHetzner;
use App\Providers\DemoServiceProvider;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// The panel API has no web pages. The web panel is a separate app (see web/).
Route::get('/', fn () => response()->json(['name' => 'Cloudfactory panel API', 'version' => '0.1.0', 'documentation' => '/openapi.yaml']));

// The demonstration mode serves the example plugin (plugins/example): its page and its webhook.
// The sample plugin "Uptime monitor" uses this address. A production panel has no such routes.
if (DemoServiceProvider::enabled()) {
    Route::get('/demo-plugins/uptime/panel/status', fn () => response(file_get_contents(base_path('../plugins/example/page.html')), 200, [
        'Content-Type' => 'text/html; charset=utf-8',
        // The page may be in a frame of the web panel only.
        'Content-Security-Policy' => "frame-ancestors 'self' http://localhost:5173 http://127.0.0.1:5173",
    ]));
    Route::post('/demo-plugins/uptime/hooks/cloudfactory', fn () => response()->noContent())
        ->withoutMiddleware(PreventRequestForgery::class);
    // The action "Check now" and the before hook "website.removing" of the sample plugin.
    Route::post('/demo-plugins/uptime/actions/check', fn () => response()->json([
        'message' => 'The website answered in 182 ms from London, 96 ms from Frankfurt and 241 ms from Virginia.',
        'url' => rtrim((string) env('CF_DEMO_PLUGIN_URL', 'http://127.0.0.1:8000'), '/').'/demo-plugins/uptime/panel/status',
    ]))->withoutMiddleware(PreventRequestForgery::class);
    Route::post('/demo-plugins/uptime/hooks/before', fn () => response()->json(['allow' => true]))
        ->withoutMiddleware(PreventRequestForgery::class);
    // The Cloudflare DNS plugin (plugins/dns-cloudflare), with no Cloudflare: it accepts each
    // token, and gives the same name servers to each zone.
    Route::post('/demo-plugins/dns-cloudflare/dns/cloudflare', fn (Request $request) => response()->json(match ($request->input('operation')) {
        'verify' => ['account' => 'Demo account'],
        'records' => ['exists' => true, 'nameServers' => ['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com'], 'records' => [
            ['name' => '@', 'type' => 'TXT', 'ttl' => 300, 'value' => 'google-site-verification=demo'],
            // The plugin gives 300 for the automatic TTL of a proxied record.
            ['name' => 'shop', 'type' => 'CNAME', 'ttl' => 300, 'value' => 'shops.example.net', 'proxied' => true],
            ['name' => '@', 'type' => 'HTTPS', 'ttl' => 300, 'value' => '. alpn=h3,h2', 'priority' => 1],
            ['name' => 'office', 'type' => 'LOC', 'ttl' => 300, 'value' => '51 30 12.748 N 0 7 39.611 W 0.00m'],
        ]],
        'sync' => [
            'nameServers' => ['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com'], 'active' => true,
            'dnssec' => $request->boolean('zone.dnssec')
                ? ['state' => 'active', 'ds' => [['keyTag' => 2371, 'algorithm' => 13, 'digestType' => 2, 'digest' => strtoupper(hash('sha256', (string) $request->input('zone.name')))]]]
                : ['state' => 'off', 'ds' => []],
            'changes' => ['added' => 0, 'changed' => 0, 'removed' => 0],
        ],
        default => [],
    }))->withoutMiddleware(PreventRequestForgery::class);
    // The Hetzner Cloud servers plugin (plugins/server-hetzner), with no Hetzner.
    Route::post('/demo-plugins/server-hetzner/servers/hetzner', DemoServerHetzner::class)->withoutMiddleware(PreventRequestForgery::class);
}
