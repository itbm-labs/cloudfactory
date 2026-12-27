<?php

namespace App\Http\Controllers\Api;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\ServerRole;
use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Models\AgentJob;
use App\Models\Database;
use App\Models\DatabaseServer;
use App\Models\JoinToken;
use App\Models\MailDomain;
use App\Models\Plugin;
use App\Models\Server;
use App\Models\ServerRecovery;
use App\Models\Website;
use App\Services\AgentClient;
use App\Services\Audit;
use App\Services\Dns\Zones;
use App\Services\JobDispatcher;
use App\Services\MailLimits;
use App\Services\MailSettings;
use App\Services\Mesh;
use App\Services\PanelCertificate;
use App\Services\PanelUpdates;
use App\Services\ServerProviders\ProviderServers;
use App\Services\Storage\StorageServers;
use App\Validation\Input;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** FR-1112 to FR-1118 and FR-1201 to FR-1203: servers and host updates. */
class ServerController extends Controller
{
    public function __construct(private JobDispatcher $jobs, private Zones $zones) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => Server::withCount(['websites', 'databaseServers'])->orderBy('name')->get()->map(fn (Server $s) => self::present($s))]);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json(self::present(Server::withCount(['websites', 'databaseServers'])->findOrFail($id)));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $server = Server::findOrFail($id);
        $data = $request->validate([
            'name' => ['sometimes', 'regex:/^[a-z][a-z0-9-]{1,30}$/', Rule::unique('servers', 'name')->ignore($server->id)],
            'location' => ['sometimes', 'string', 'max:100'],
            // The server group of the server (docs/server-groups.md). Null: no group.
            'serverGroupId' => ['sometimes', 'nullable', 'string', 'exists:server_groups,id'],
            // False: the panel puts no new website on the server. An administrator can still select it.
            'acceptsWebsites' => ['sometimes', 'boolean'],
            'roles' => ['sometimes', 'array', 'min:1'],
            'roles.*' => [Rule::enum(ServerRole::class)],
            // FR-1112: security updates only, all updates, or manual.
            'updatePolicy' => ['sometimes', Rule::in(['security', 'all', 'manual'])],
            'maintenanceWindow' => ['sometimes', 'regex:/^([01]\d|2[0-3]):[0-5]\d-([01]\d|2[0-3]):[0-5]\d$/'],
            // FR-310: systrap by default. KVM only on bare metal.
            'gvisorPlatform' => ['sometimes', Rule::in(['systrap', 'kvm'])],
            // The host name of the server as a name server, for example "ns1.example.net". A
            // server with the role "dns" answers DNS queries only when it has this name.
            'dnsName' => ['sometimes', 'nullable', 'string', Input::rule('domain'), Rule::unique('servers', 'dns_name')->ignore($server->id)],
        ], ['dnsName.unique' => 'A different server has this name server host name.']);
        if (isset($data['roles']) && ! in_array('email', $data['roles'], true) && $server->mailDomains()->exists()) {
            throw ValidationException::withMessages(['roles' => 'This server has mail domains. Remove the mail domains before you remove the email role.']);
        }
        StorageServers::refuseRoleRemoval($server, $data['roles'] ?? null);
        if (($data['gvisorPlatform'] ?? null) === 'kvm' && ! $server->bare_metal) {
            throw ValidationException::withMessages(['gvisorPlatform' => 'The KVM platform needs a bare-metal server.']);
        }
        // The agent writes the units again and restarts the containers. The panel records the new
        // platform when the job succeeds.
        $platform = $data['gvisorPlatform'] ?? null;
        unset($data['gvisorPlatform']);
        $answered = Zones::servers()->contains('id', $server->id);
        $nameServers = Zones::nameServers();
        $apply = fn () => $server->update(collect($data)->mapWithKeys(fn ($v, $k) => [Str::snake($k) => $v])->all());
        isset($data['name']) && $data['name'] !== $server->name ? ProviderServers::rename($data['name'], $apply) : $apply();
        // A change of the role "dns" or of the name server host name changes the NS records
        // of all zones. A server that does not answer DNS queries now loses its zones.
        if (Zones::nameServers() !== $nameServers) {
            if ($answered && ! Zones::servers()->contains('id', $server->id)) {
                $this->zones->retire($server);
            }
            $this->zones->pushAll();
        }
        $job = null;
        if ($platform !== null && $platform !== $server->gvisor_platform) {
            $job = $this->jobs->dispatch($server, AgentAction::ConfigureHost, ['gvisorPlatform' => $platform], "Change gVisor platform of {$server->name} to {$platform}");
        }
        Audit::record($request, 'Changed server settings', $server->name);

        return response()->json(self::present($server->fresh()) + ['job' => $job ? new JobResource($job) : null]);
    }

    /**
     * Turns on email for a server with the role "email", or changes the host name of its mail
     * server. The agent starts the mail server, opens the mail ports and gets a TLS
     * certificate for the host name.
     *
     * The host name is in the MX record and in the DKIM settings of each mail domain. Thus it
     * does not change while the server has mail domains.
     */
    public function setMail(Request $request, string $id): JsonResponse
    {
        $server = Server::withCount(['websites', 'databaseServers'])->findOrFail($id);
        $data = $request->validate(['hostname' => ['required', 'string', Input::rule('domain')]]);
        if (! in_array(ServerRole::Email->value, $server->roles ?? [], true)) {
            throw ValidationException::withMessages(['hostname' => 'Give the server the email role first.']);
        }
        if ($server->mail_cluster_id !== null) {
            throw ValidationException::withMessages(['hostname' => 'This server is a member of a mail cluster. The cluster controls its mail server.']);
        }
        if ($data['hostname'] !== $server->mail_hostname && $server->mailDomains()->exists()) {
            throw ValidationException::withMessages(['hostname' => 'This server has mail domains. Their DNS records use the host name, thus it cannot change.']);
        }
        if (Server::where('mail_hostname', $data['hostname'])->where('id', '!=', $server->id)->exists() || MailDomain::where('name', $data['hostname'])->exists() || StorageServers::uses($data['hostname'])) {
            throw ValidationException::withMessages(['hostname' => 'This name is in use.']);
        }
        $open = AgentJob::where('server_id', $server->id)->where('action', AgentAction::SetMailServer->value)
            ->whereIn('state', [JobState::Queued->value, JobState::Running->value])->exists();
        if ($open) {
            throw ValidationException::withMessages(['hostname' => 'The panel changes the mail server. Wait until it is complete.']);
        }
        $previous = ['hostname' => $server->mail_hostname, 'status' => $server->mail_status];
        $server->update(['mail_hostname' => $data['hostname'], 'mail_status' => 'starting']);
        $job = $this->jobs->dispatch($server, AgentAction::SetMailServer, ['hostname' => $data['hostname'], 'previous' => $previous], "Set up email on {$server->name}");
        Audit::record($request, 'Set up email', "{$server->name} {$data['hostname']}");

        return response()->json(['server' => self::present($server), 'job' => new JobResource($job)], 202);
    }

    /**
     * Sets the spam filter, the outbound relay and the virus scan of the mail server of a
     * server. A message with the spam score or more goes to the junk folder of the mailbox.
     * With a reject score, the mail server refuses a message with that score or more. With a
     * relay, the mail server sends the outgoing mail through it, for example when the provider
     * of the server blocks port 25. Leave out "relay.password" to keep the password. With the
     * virus scan, ClamAV examines each message from the internet, and the mail server refuses
     * a message with malware.
     */
    public function setMailSettings(Request $request, string $id): JsonResponse
    {
        $server = Server::withCount(['websites', 'databaseServers'])->findOrFail($id);
        $data = $request->validate([
            'spamFilter' => ['required', 'boolean'],
            'spamScore' => ['required', 'numeric', 'between:'.MailSettings::MIN_SPAM_SCORE.','.MailSettings::MAX_SPAM_SCORE],
            'rejectScore' => ['nullable', 'numeric', 'gt:spamScore', 'max:'.MailSettings::MAX_REJECT_SCORE],
            'relay' => ['nullable', 'array'],
            'relay.host' => ['required_with:relay', 'string', Input::rule('domain')],
            'relay.port' => ['required_with:relay', 'integer', Rule::in(MailSettings::RELAY_PORTS)],
            'relay.username' => ['nullable', 'string', 'max:500', 'regex:/^[^\x00-\x1f\x7f]*$/'],
            'relay.password' => ['sometimes', 'nullable', 'string', 'max:500', 'regex:/^[^\x00-\x1f\x7f]*$/'],
            'sendsPerHour' => ['required', 'integer', 'min:0', 'max:'.MailSettings::MAX_SENDS_PER_HOUR],
            'virusScan' => ['required', 'boolean'],
        ], [
            'rejectScore.gt' => 'The reject score must be more than the spam score.',
            'relay.port.in' => 'Use one of the ports 25, 465, 587 or 2525.',
            'relay.username.regex' => 'The user name cannot have a line break or a control character.',
            'relay.password.regex' => 'The password cannot have a line break or a control character.',
        ]);
        if ($server->mail_cluster_id !== null) {
            throw ValidationException::withMessages(['spamFilter' => 'This server is a member of a mail cluster. The cluster controls its mail server.']);
        }
        if (! $server->hasMail()) {
            throw ValidationException::withMessages(['spamFilter' => 'Turn on email for this server first.']);
        }
        $relay = null;
        $password = null;
        if (! empty($data['relay'])) {
            $username = ($data['relay']['username'] ?? '') !== '' ? $data['relay']['username'] : null;
            $relay = ['host' => $data['relay']['host'], 'port' => (int) $data['relay']['port'], 'username' => $username];
            // Leave out the password to keep it. A relay with no user name has no password.
            $password = $username === null ? null : (array_key_exists('password', $data['relay']) ? ($data['relay']['password'] ?? '') : (string) $server->mail_relay_password);
            if ($username !== null && $password === '') {
                throw ValidationException::withMessages(['relay.password' => 'Type the password of the relay.']);
            }
        }
        $previous = $server->mail_settings;
        // The panel does not keep the old password. When the job fails before the step of the
        // relay, the old relay comes back with no password (MailSettings::failed).
        $passwordChanged = $password !== $server->mail_relay_password;
        $settings = [
            'spamFilter' => (bool) $data['spamFilter'],
            'spamScore' => round((float) $data['spamScore'], 1),
            'rejectScore' => isset($data['rejectScore']) ? round((float) $data['rejectScore'], 1) : null,
            'relay' => $relay,
            'sendsPerHour' => (int) $data['sendsPerHour'],
            'virusScan' => (bool) $data['virusScan'],
        ];
        // The sending limit is not in the SetMailSettings job: SetMailLimits sends it. A change of
        // only the sending limit sends no SetMailSettings job.
        $current = MailSettings::of($server);
        $limitChanged = $settings['sendsPerHour'] !== $current['sendsPerHour'];
        $onlyLimit = $limitChanged && ! $passwordChanged && array_diff_key($settings, ['sendsPerHour' => 0]) == array_diff_key($current, ['sendsPerHour' => 0]);
        $job = null;
        if (! $onlyLimit) {
            $open = AgentJob::where('server_id', $server->id)->whereIn('action', [AgentAction::SetMailServer->value, AgentAction::SetMailSettings->value])
                ->whereIn('state', [JobState::Queued->value, JobState::Running->value])->exists();
            if ($open) {
                throw ValidationException::withMessages(['spamFilter' => 'The panel changes the mail server. Wait until it is complete.']);
            }
        }
        $server->update(['mail_settings' => $settings, 'mail_relay_password' => $password]);
        if (! $onlyLimit) {
            $job = $this->jobs->dispatch($server, AgentAction::SetMailSettings, [...MailSettings::payload($settings), 'revert' => ['mail_settings' => $previous, 'relayPasswordChanged' => $passwordChanged]], "Change mail settings of {$server->name}");
        }
        if ($limitChanged) {
            app(MailLimits::class)->sync($server);
        }
        Audit::record($request, 'Changed mail settings', $server->name.($relay ? " relay {$relay['host']}:{$relay['port']}" : '').($limitChanged ? ($settings['sendsPerHour'] > 0 ? " sending limit {$settings['sendsPerHour']} emails each hour" : ' no sending limit') : ''));

        return response()->json(['server' => self::present($server), 'job' => $job ? new JobResource($job) : null], $job ? 202 : 200);
    }

    /**
     * FR-1201: a token for "install.sh --join". It works for one server, for 24 hours. The new
     * server gets the server group and the location of the token.
     */
    public function joinToken(Request $request): JsonResponse
    {
        AuthController::refusePlugin($request);
        $data = $request->validate([
            'serverGroupId' => ['sometimes', 'nullable', 'string', 'exists:server_groups,id'],
            'location' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);
        [$join, $token] = JoinToken::issue(now()->addDay(), $data['serverGroupId'] ?? null, $data['location'] ?? null);
        Audit::record($request, 'Made server join token');

        // The new server trusts the CA of the panel by the fingerprint of its root certificate.
        // It needs it when the panel has a certificate from its own CA, and it keeps it for a
        // later change back from Let's Encrypt.
        $pin = PanelCertificate::current()['caSha256'];

        return response()->json([
            'token' => $token,
            'expiresAt' => $join->expires_at->toIso8601String(),
            // R-14: the same signed installation script from GitHub Releases as in the README.
            'command' => 'curl -fsSL '.self::installUrl()." | sh -s -- --join {$token} --panel https://".config('cloudfactory.panel_domain')
                .($pin ? " --panel-ca-sha256 {$pin}" : ''),
            'installUrl' => self::installUrl(),
            'panelCaSha256' => $pin,
        ], 201);
    }

    /**
     * The installation script for a new server: the script of the release of this panel. Before,
     * the address was "releases/latest", which GitHub does not have while each release is a
     * pre-release. Then the command of the panel failed with error 404.
     */
    public static function installUrl(): string
    {
        return config('cloudfactory.install_url')
            ?: 'https://github.com/'.config('cloudfactory.repository').'/releases/download/v'.config('cloudfactory.agent.latest_version').'/install.sh';
    }

    /**
     * FR-1111: installs the updates now. "tools" updates only the container tools (FR-1113). The
     * administrator updates them on one server, checks it, and then updates the other servers.
     */
    public function installUpdates(Request $request, string $id): JsonResponse
    {
        $server = Server::findOrFail($id);
        if ($server->state === 'lost') {
            throw ValidationException::withMessages(['server' => 'This server is lost. You cannot install updates on it.']);
        }
        self::refusePanelUpdate($server);
        $policy = $request->validate(['policy' => ['sometimes', Rule::in(['security', 'all', 'tools'])]])['policy'] ?? null;
        $policy ??= $server->update_policy === 'all' ? 'all' : 'security';
        if ($policy === 'tools') {
            $busy = AgentJob::where('action', AgentAction::InstallHostUpdates->value)->whereIn('state', [JobState::Queued->value, JobState::Running->value])->get()
                ->first(fn (AgentJob $j) => ($j->payload['policy'] ?? null) === 'tools');
            if ($busy) {
                throw ValidationException::withMessages(['policy' => 'The container tools are being updated on a different server. Wait until that update is complete.']);
            }
        }
        self::refuseOpenJob($server, AgentAction::InstallHostUpdates);
        $job = $this->jobs->dispatch($server, AgentAction::InstallHostUpdates, ['policy' => $policy], $policy === 'tools' ? "Update container tools on {$server->name}" : "Install updates on {$server->name}");
        Audit::record($request, $policy === 'tools' ? 'Updated container tools' : 'Installed host updates', $server->name);

        return response()->json(['job' => new JobResource($job)], 202);
    }

    /** FR-1116: reboot only one server of each role at a time. */
    public function reboot(Request $request, string $id): JsonResponse
    {
        $server = Server::findOrFail($id);
        if (in_array($server->state, Server::DOWN, true)) {
            throw ValidationException::withMessages(['server' => 'This server is not reachable. You cannot reboot it.']);
        }
        self::refusePanelUpdate($server);
        $busy = Server::where('id', '!=', $server->id)->where('state', 'rebooting')->get()
            ->first(fn (Server $s) => array_intersect($s->roles, $server->roles));
        if ($busy) {
            throw ValidationException::withMessages(['server' => "{$busy->name} has the same role and is rebooting. Wait until it is healthy."]);
        }
        self::refuseOpenJob($server, AgentAction::Reboot);
        $server->update(['state' => 'rebooting']);
        $job = $this->jobs->dispatch($server, AgentAction::Reboot, ['now' => true], "Reboot {$server->name}");
        Audit::record($request, 'Rebooted server', $server->name);

        return response()->json(['job' => new JobResource($job)], 202);
    }

    public function updateAgent(Request $request, string $id): JsonResponse
    {
        $server = Server::findOrFail($id);
        if ($server->state === 'lost') {
            throw ValidationException::withMessages(['server' => 'This server is lost. You cannot update its agent.']);
        }
        self::refusePanelUpdate($server);
        $version = config('cloudfactory.agent.latest_version');
        // CF-16: the agent refuses an older version unless an administrator allows it.
        $allowDowngrade = $request->validate(['allowDowngrade' => ['sometimes', 'boolean']])['allowDowngrade'] ?? false;
        self::refuseOpenJob($server, AgentAction::UpdateAgent);
        $job = $this->jobs->dispatch($server, AgentAction::UpdateAgent, ['version' => $version, 'allowDowngrade' => $allowDowngrade], "Update agent on {$server->name}", ref: $version);
        Audit::record($request, 'Updated agent', "{$server->name} {$version}");

        return response()->json(['job' => new JobResource($job)], 202);
    }

    /**
     * Tests the connection from the panel to the agent of the server, and gives the server with
     * the result. The administrator uses this after a change of the DNS or of a firewall.
     */
    public function checkConnection(string $id, AgentClient $client): JsonResponse
    {
        $server = Server::withCount(['websites', 'databaseServers'])->findOrFail($id);
        $client->check($server);

        return response()->json(self::present($server));
    }

    /**
     * Removes a server from the panel, for example a server that joined with a wrong address.
     * The panel does not change the server itself. A server with websites stays: delete or
     * move its websites first.
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $server = Server::withCount(['websites', 'databaseServers'])->findOrFail($id);
        if ($server->local) {
            throw ValidationException::withMessages(['server' => 'This server has the panel. You cannot remove it.']);
        }
        // G04: the recovery reads the backups in the repository of the lost server.
        if (ServerRecovery::where('server_id', $server->id)->where('state', '!=', ServerRecovery::COMPLETE)->exists()) {
            throw ValidationException::withMessages(['server' => 'The panel recovers the parts of this server. Wait until the recovery is complete.']);
        }
        if ($server->websites_count > 0) {
            throw ValidationException::withMessages(['server' => "This server has {$server->websites_count} ".($server->websites_count === 1 ? 'website' : 'websites').'. Delete the websites first.']);
        }
        if (Website::where('moving_to_server_id', $server->id)->exists()) {
            throw ValidationException::withMessages(['server' => 'A website moves to this server. Wait until the move is complete.']);
        }
        if ($server->database_servers_count > 0) {
            throw ValidationException::withMessages(['server' => "This server has {$server->database_servers_count} ".($server->database_servers_count === 1 ? 'database server' : 'database servers').'. Remove the database servers first.']);
        }
        // Adversarial review, finding A9-11: a database server that moves to this server would
        // stay in the state "moving".
        if (DatabaseServer::where('moving_to_server_id', $server->id)->exists()) {
            throw ValidationException::withMessages(['server' => 'A database server moves to this server. Wait until the move is complete.']);
        }
        if (Plugin::where('server_id', $server->id)->exists()) {
            throw ValidationException::withMessages(['server' => 'This server runs one or more plugins. Remove the plugins first.']);
        }
        if ($server->mailDomains()->exists()) {
            throw ValidationException::withMessages(['server' => 'This server has mail domains. Remove the mail domains first.']);
        }
        if ($server->mail_cluster_id !== null) {
            throw ValidationException::withMessages(['server' => 'This server is a member of a mail cluster. The panel cannot remove a member of a cluster.']);
        }
        StorageServers::refuseRemoval($server);
        // A server that the panel made at a provider: the provider deletes it first, when the administrator asks.
        if ($request->boolean('atProvider')) {
            app(ProviderServers::class)->deleteAtProvider($server, $request);
        }
        $answered = Zones::servers()->contains('id', $server->id);
        // The tunnels of the server go with it. The other servers then close their side.
        $peers = Mesh::peersOf($server);
        DB::transaction(function () use ($server) {
            // The jobs of the server go with it. The audit log keeps the record of the actions.
            AgentJob::where('server_id', $server->id)->delete();
            $server->delete();
        });
        // The zones lose the NS record of a server that answered DNS queries.
        if ($answered) {
            $this->zones->pushAll();
        }
        app(Mesh::class)->sync(...$peers);
        Audit::record($request, 'Removed server', $server->name);

        return response()->json(null, 204);
    }

    /** The host and the port of the agent address, for example "web2.example.com:7443". */
    private static function address(?string $agentUrl): ?string
    {
        $parts = $agentUrl ? parse_url($agentUrl) : false;
        if (! $parts || empty($parts['host'])) {
            return null;
        }

        return $parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    public static function present(Server $s): array
    {
        $state = $s->state;
        $agentUpdate = $s->agent_version && version_compare($s->agent_version, config('cloudfactory.agent.latest_version'), '<');
        if ($state === 'healthy' && $agentUpdate) {
            $state = 'agent_update';
        }
        // The agent reports to the panel, but the panel cannot connect to the agent: the jobs of
        // the server fail. Thus the server is not healthy.
        if ($s->connection_error !== null && in_array($state, ['healthy', 'agent_update'], true)) {
            $state = 'degraded';
        }

        return [
            'id' => $s->id,
            'name' => $s->name,
            'location' => $s->location,
            // The server group of the server, or null (docs/server-groups.md).
            'serverGroupId' => $s->server_group_id,
            // False: the panel puts no new website on the server.
            'acceptsWebsites' => (bool) ($s->accepts_websites ?? true),
            'roles' => $s->roles,
            'state' => $state,
            'agentVersion' => $s->agent_version,
            // The state can be "degraded" or "offline" while the agent is old. Thus the panel tells this apart.
            'agentUpdateAvailable' => (bool) $agentUpdate,
            // The address that the panel uses to connect to the agent, and the reason when the
            // last connection failed.
            'agentAddress' => self::address($s->agent_url),
            'connectionError' => $s->connection_error,
            // The server of the panel. It cannot be removed.
            'panel' => (bool) $s->local,
            'os' => $s->os,
            'kernel' => $s->kernel,
            'arch' => $s->arch,
            'podmanVersion' => $s->podman_version,
            'gvisorVersion' => $s->gvisor_version,
            'gvisorPlatform' => $s->gvisor_platform,
            // The database engines that the agent of the server can operate.
            'databaseEngines' => $s->database_engines ?? Database::SQL_ENGINES,
            // True when the agent can operate the database servers of customers.
            'databaseInstances' => (bool) $s->database_instances,
            // The number of database servers of customers on this server.
            'databaseServers' => $s->database_servers_count ?? null,
            // DNS hosting: the host name of the server as a name server, true when the agent
            // can operate DNS, and the public addresses that the agent reported.
            'dnsName' => $s->dns_name,
            'dns' => (bool) $s->dns,
            'addresses' => $s->addresses ?? [],
            'bareMetal' => $s->bare_metal,
            'updatePolicy' => $s->update_policy,
            'maintenanceWindow' => $s->maintenance_window,
            // FR-1118: pending updates, the date of the last update, and whether the server needs a reboot.
            'pendingUpdates' => $s->pending_updates ?? [],
            'lastUpdateAt' => $s->last_update_at?->toIso8601String(),
            'rebootRequired' => $s->reboot_required,
            'services' => Server::presentServices($s->services),
            // Spec section 10: the port of the SFTP container.
            'sftpPort' => $s->sftp_port ?? Server::SFTP_PORT,
            'usage' => $s->usage,
            // Email: null until an administrator turns it on. "status" is "starting",
            // "running" or "failed".
            'mail' => $s->mail_hostname === null ? null : [
                'hostname' => $s->mail_hostname,
                'status' => $s->mail_status,
                'domains' => $s->mailDomains()->count(),
                // Not null: the server is a member of this mail cluster.
                'clusterId' => $s->mail_cluster_id,
                'settings' => MailSettings::present($s),
            ],
            // Storage (docs/storage.md): null until an administrator sets it up.
            'storage' => StorageServers::present($s),
            'websites' => $s->websites_count ?? null,
            'lastSeenAt' => $s->last_seen_at?->toIso8601String(),
        ];
    }

    /**
     * G20: an update of the panel replaces the agent and the panel on the panel server, one
     * job after the other. A different update of the agent, an installation of host updates or
     * a reboot would stop it.
     */
    private static function refusePanelUpdate(Server $server): void
    {
        if ($server->local && PanelUpdates::active()) {
            throw ValidationException::withMessages(['server' => 'The panel updates itself. Wait until the update is complete.']);
        }
    }

    /**
     * Adversarial review, finding A3-12: a server has one reboot, one update of the agent and
     * one installation of updates at a time.
     */
    private static function refuseOpenJob(Server $server, AgentAction $action): void
    {
        $open = AgentJob::where('server_id', $server->id)->where('action', $action->value)
            ->whereIn('state', [JobState::Queued->value, JobState::Running->value])->exists();
        if ($open) {
            throw ValidationException::withMessages(['server' => "{$server->name} has a job of this type that is not complete. Wait until that job is complete."]);
        }
    }
}
