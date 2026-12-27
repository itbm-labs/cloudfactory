<?php

namespace App\Http\Controllers\Agent;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateAgent;
use App\Models\JoinToken;
use App\Models\ProviderServer;
use App\Models\Server;
use App\Services\PanelCertificate;
use App\Services\ServerProviders\ProviderServers;
use App\Validation\Input;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * FR-1201: a new server joins the panel with one command. The install script runs
 * "cf-agent join", and the agent sends its facts and the SHA-256 fingerprint of its certificate.
 */
class JoinController extends Controller
{
    /** The same list as check_os in install/install.sh. */
    public const OPERATING_SYSTEMS = ['debian-13', 'ubuntu-26.04'];

    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:200'],
            // Adversarial review, finding A3-13: the panel checks that the name is free only
            // after the token is correct, so the answer tells an unknown caller nothing.
            'name' => ['required', 'string', 'regex:/^[a-z][a-z0-9-]{1,30}$/'],
            'agentUrl' => ['required', 'url:https', 'max:255'],
            'certificateSha256' => ['required', Input::rule('sha256')],
            'certificatePem' => ['required', 'string', 'max:8000'],
            'agentVersion' => ['required', 'string', 'max:32'],
            'os' => ['required', Rule::in(self::OPERATING_SYSTEMS)],
            'osName' => ['nullable', 'string', 'max:100'],
            'kernel' => ['nullable', 'string', 'max:100'],
            'arch' => ['required', Rule::in(['x86-64', 'arm64'])],
            'bareMetal' => ['boolean'],
            'podmanVersion' => ['nullable', 'string', 'max:32'],
            'gvisorVersion' => ['nullable', 'string', 'max:64'],
            'roles' => ['nullable', 'array'],
            'roles.*' => [Rule::in(['web', 'database', 'email', 'dns', 'backup', 'storage'])],
        ]);

        // The fingerprint must match the single X.509 certificate that the agent sent; reject
        // multi-certificate bundles so extra CA certificates cannot be injected into trustFile().
        $singlePem = self::singleCertificate($data['certificatePem']);
        if ($singlePem === null || self::fingerprint($singlePem) !== $data['certificateSha256']) {
            return response()->json(['message' => 'The certificate does not agree with its fingerprint.'], 422);
        }
        $data['certificatePem'] = $singlePem;

        // CF-10: only the agent on the panel server joins directly, not through the edge proxy.
        // It uses the HTTPS port of the API, and its TLS connection has the certificate of the
        // request. Thus the agent has the private key of the certificate that the panel keeps.
        $direct = AuthenticateAgent::directFingerprint($request);
        $local = ! AuthenticateAgent::viaEdge($request)
            && (($direct !== '' && hash_equals($data['certificateSha256'], $direct)) || AuthenticateAgent::fromDevelopmentAddress($request));

        return DB::transaction(function () use ($data, $local) {
            $join = JoinToken::where('token_hash', hash('sha256', $data['token']))
                ->whereNull('used_at')->where('expires_at', '>', now())->lockForUpdate()->first();
            if (! $join) {
                return response()->json(['message' => 'The join token is not valid or has expired.'], 401);
            }
            // A server that the panel made at a provider gets the name and the roles that the
            // administrator gave (docs/plugins.md#server-providers).
            $provider = ProviderServer::where('join_token_id', $join->id)->lockForUpdate()->first();
            if ($provider && ! in_array($provider->state, ProviderServer::WAITING, true)) {
                return response()->json(['message' => 'The join token is not valid or has expired.'], 401);
            }
            $name = $provider->name ?? $data['name'];
            if (Server::where('name', $name)->exists() || ProviderServer::reserves($name, $provider)) {
                // The agent does not try again (panel.Client.Join), so the server cannot join now.
                if ($provider) {
                    app(ProviderServers::class)->fail($provider, "The server tried to join, but the panel has a different server with the name {$name} now. Remove the server, and create it again with a different name.");
                }

                return response()->json(['message' => 'The name has already been taken.', 'errors' => ['name' => ['The name has already been taken.']]], 422);
            }
            $join->update(['used_at' => now()]);

            $agentToken = 'cfa_'.Str::random(48);
            $server = Server::create([
                'name' => $name,
                // The administrator gave the group and the location with the token.
                'server_group_id' => $join->server_group_id,
                'location' => $join->location ?? '',
                'roles' => $provider->roles ?? $data['roles'] ?? ['web'],
                'state' => 'healthy',
                'agent_url' => $data['agentUrl'],
                'agent_version' => $data['agentVersion'],
                'certificate_fingerprint' => $data['certificateSha256'],
                'certificate_pem' => $data['certificatePem'],
                'agent_token_hash' => hash('sha256', $agentToken),
                'os' => $data['osName'] ?? $data['os'],
                'kernel' => $data['kernel'] ?? null,
                'arch' => $data['arch'],
                'bare_metal' => $data['bareMetal'] ?? false,
                'podman_version' => $data['podmanVersion'] ?? null,
                'gvisor_version' => $data['gvisorVersion'] ?? null,
                'last_seen_at' => now(),
                'local' => $local,
            ]);
            $provider?->update(['server_id' => $server->id, 'state' => ProviderServer::JOINED, 'joined_at' => now(), 'error' => null]);

            return response()->json([
                'serverId' => $server->id, 'agentToken' => $agentToken, 'panelCertificateSha256' => self::panelFingerprint(),
                // The agent also trusts the CA of the panel (agent/internal/pki PinnedCA).
                'panelCaSha256' => PanelCertificate::current()['caSha256'],
            ], 201);
        });
    }

    /** The agent accepts calls only from a client with this certificate (FR-1706). */
    private static function panelFingerprint(): ?string
    {
        $path = config('cloudfactory.agent.client_certificate');

        return is_readable($path) ? self::fingerprint(file_get_contents($path)) : null;
    }

    /**
     * Parses a PEM string and returns its canonical single X.509 PEM when it contains exactly one
     * valid certificate block and no extra PEM blocks or trailing data.
     */
    public static function singleCertificate(string $pem): ?string
    {
        if (! preg_match('/\A\s*(-----BEGIN CERTIFICATE-----\s+[A-Za-z0-9+\/\s=]+-----END CERTIFICATE-----)\s*\z/', $pem, $m)) {
            return null;
        }
        $cert = @openssl_x509_read($m[1]);
        if ($cert === false) {
            return null;
        }
        if (! openssl_x509_export($cert, $canonical)) {
            return null;
        }

        return (string) $canonical;
    }

    /** The SHA-256 fingerprint of the first certificate in a PEM text. */
    public static function fingerprint(string $pem): ?string
    {
        if (! preg_match('/-----BEGIN CERTIFICATE-----(.+?)-----END CERTIFICATE-----/s', $pem, $m)) {
            return null;
        }
        $der = base64_decode(preg_replace('/\s/', '', $m[1]), true);

        return $der === false ? null : hash('sha256', $der);
    }
}
