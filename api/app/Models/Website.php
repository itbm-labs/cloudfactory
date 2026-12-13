<?php

namespace App\Models;

use App\Enums\WebsiteStatus;
use App\Models\Concerns\GuardsState;
use App\Services\DatabaseEngines;
use App\Services\Mesh;
use App\Services\Networks;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'application',
    'backup_excludes',
    'backups_enabled',
    'bandwidth_blocked',
    'bandwidth_bytes',
    'bandwidth_month',
    'built_image',
    'cloned_from',
    'command',
    'copy_pending',
    'customer_id',
    'document_root',
    'edge',
    'environment',
    'extensions',
    'image_id',
    'image_pin',
    'image_tag',
    'install_command',
    'kind',
    'limits',
    'limits_not_applied',
    'malware_scan_schedule',
    'managed_by_terraform',
    'moving_to_server_id',
    'name',
    'php_ini',
    'php_workers',
    'plan_id',
    'previous_image_id',
    'previous_image_tag',
    'project_environment_id',
    'security',
    'server_id',
    'sftp_closed_by_suspension',
    'sftp_enabled',
    'sftp_keys',
    'sftp_shell',
    'staging_of',
    'status',
    'stopped_by_suspension',
    'unix_user',
    'usage',
    'visitor_stats',
    'worker_mode',
])]
// The API never gives the values of the environment variables, or the password hashes of the
// protection (App\Services\WebsiteSecurity).
#[Hidden(['environment', 'security'])]
class Website extends Model
{
    use GuardsState, HasFactory, HasUlids;

    /** The defaults of the table, also for a new model before the panel reads it again. */
    protected $attributes = ['malware_scan_schedule' => 'weekly'];

    /** A website with domains. The edge proxy serves it. */
    public const PUBLIC = 'public';

    /** A website with no domain: only the websites of its networks can connect to it. */
    public const PRIVATE = 'private';

    /** A background worker: its container runs a command of the customer and serves no HTTP. */
    public const WORKER = 'worker';

    public const KINDS = [self::PUBLIC, self::PRIVATE, self::WORKER];

    /** The words for a kind in a message. */
    public const KIND_NAMES = [self::PUBLIC => 'website', self::PRIVATE => 'private website', self::WORKER => 'worker'];

    /** True for a website that the edge proxy serves on its domains. */
    public function isPublic(): bool
    {
        return ($this->kind ?? self::PUBLIC) === self::PUBLIC;
    }

    public function isWorker(): bool
    {
        return $this->kind === self::WORKER;
    }

    /**
     * True when the container runs a command of the customer: a worker, or a Node.js or
     * Python website. The two have a start command.
     */
    public function hasStartCommand(): bool
    {
        return $this->isWorker() || (bool) $this->image?->isApp();
    }

    /** The environment variables of the website container, by name. */
    public function variables(): array
    {
        $env = $this->environment ?? [];
        ksort($env);

        return $env;
    }

    /** The table of the permitted changes is in App\Enums\WebsiteStatus. */
    public static function stateAttribute(): string
    {
        return 'status';
    }

    protected function casts(): array
    {
        return [
            'status' => WebsiteStatus::class,
            'worker_mode' => 'boolean',
            'edge' => 'array',
            'extensions' => 'array',
            'php_ini' => 'array',
            'php_workers' => 'integer',
            'image_pin' => 'array',
            'built_image' => 'array',
            'copy_pending' => 'boolean',
            'limits' => 'array',
            'limits_not_applied' => 'array',
            'bandwidth_blocked' => 'boolean',
            'usage' => 'array',
            'managed_by_terraform' => 'boolean',
            'sftp_enabled' => 'boolean',
            'sftp_keys' => 'array',
            'sftp_shell' => 'boolean',
            'backups_enabled' => 'boolean',
            'backup_excludes' => 'array',
            'stopped_by_suspension' => 'boolean',
            'sftp_closed_by_suspension' => 'boolean',
            'environment' => 'encrypted:array',
            'security' => 'array',
            'visitor_stats' => 'boolean',
        ];
    }

    /**
     * A new website is a member of the network "default" of its customer. The mesh state of
     * the servers changes with the websites (Mesh::refresh).
     */
    protected static function booted(): void
    {
        static::created(function (Website $website) {
            Networks::join($website);
            Mesh::refreshLater();
        });
        static::updated(function (Website $website) {
            if ($website->wasChanged('customer_id')) {
                Networks::leave($website);
                Networks::join($website);
            }
            if ($website->wasChanged(['customer_id', 'server_id', 'kind'])) {
                Mesh::refreshLater();
            }
        });
        static::deleted(function (Website $website) {
            Networks::leave($website);
            Mesh::refreshLater();
        });
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** The server that receives the website, while the status is "moving". */
    public function movingTo(): BelongsTo
    {
        return $this->belongsTo(Server::class, 'moving_to_server_id');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /** The environment of a project that the website is in (docs/projects.md), or null. */
    public function projectEnvironment(): BelongsTo
    {
        return $this->belongsTo(ProjectEnvironment::class);
    }

    public function image(): BelongsTo
    {
        return $this->belongsTo(Image::class);
    }

    public function previousImage(): BelongsTo
    {
        return $this->belongsTo(Image::class, 'previous_image_id');
    }

    public function domains(): HasMany
    {
        return $this->hasMany(Domain::class);
    }

    public function databases(): HasMany
    {
        return $this->hasMany(Database::class);
    }

    /** The databases that a staging copy includes: not the Valkey databases. */
    public function sqlDatabases(): HasMany
    {
        return $this->databases()->whereIn('engine', DatabaseEngines::withUsers());
    }

    /**
     * The databases that a backup includes: the SQL databases and the databases of pack
     * engines, and the Valkey databases in a
     * database server on a server whose agent has the feature "valkey-backups" on. The
     * feature is off by default, so a backup has the SQL databases only, as before.
     */
    public function backupDatabases(): HasMany
    {
        return $this->databases()->where(fn ($q) => $q->whereIn('engine', DatabaseEngines::withUsers())
            ->orWhere(fn ($q) => $q->where('engine', Database::VALKEY)
                ->whereHas('databaseServer.server', fn ($q) => $q->whereJsonContains('agent_features', 'valkey-backups'))));
    }

    public function databaseUsers(): HasMany
    {
        return $this->hasMany(DatabaseUser::class);
    }

    public function releases(): HasMany
    {
        return $this->hasMany(Release::class)->latest();
    }

    /** The command log of the website (FR-802). */
    public function commands(): HasMany
    {
        return $this->hasMany(WebsiteCommand::class);
    }

    /** The malware scans of the website, the newest first (App\Services\MalwareScans). */
    public function malwareScans(): HasMany
    {
        return $this->hasMany(MalwareScan::class)->latest()->orderByDesc('id');
    }

    /** The sessions of the web terminal of the website (FR-802). */
    public function terminalSessions(): HasMany
    {
        return $this->hasMany(TerminalSession::class);
    }

    public function cronJobs(): HasMany
    {
        return $this->hasMany(CronJob::class)->oldest()->orderBy('id');
    }

    public function uptimeChecks(): HasMany
    {
        return $this->hasMany(UptimeCheck::class)->oldest()->orderBy('id');
    }

    /** The app of an app pack that the panel installed in the website (App\Services\Apps\Apps). */
    public function app(): HasOne
    {
        return $this->hasOne(WebsiteApp::class);
    }

    public function gitSource(): HasOne
    {
        return $this->hasOne(GitSource::class);
    }

    /** FR-206: WordPress in the document root of the website. */
    public function wordpress(): HasOne
    {
        return $this->hasOne(WordPressSite::class);
    }

    public function wordpressCommands(): HasMany
    {
        return $this->hasMany(WordPressCommand::class)->latest('created_at')->orderByDesc('id');
    }

    /** The previews of the pull requests of the Git source of this website. */
    public function previews(): HasMany
    {
        return $this->hasMany(Preview::class)->orderBy('number');
    }

    /** For a preview website: its pull request and the website of the Git source. */
    public function previewOf(): HasOne
    {
        return $this->hasOne(Preview::class, 'preview_website_id');
    }

    public function snapshots(): HasMany
    {
        return $this->hasMany(Snapshot::class)->latest();
    }

    public function jobs(): HasMany
    {
        return $this->hasMany(AgentJob::class)->latest();
    }

    /** The image tag that the website uses. */
    public function currentTag(): string
    {
        return $this->image_tag ?? $this->image->tag;
    }

    /** True when a newer signed image is ready for this website. */
    public function updateReady(): bool
    {
        $available = $this->image->available_tag;
        // A website that the panel could not make has no container to update.
        if ($available === null || in_array($this->status, [WebsiteStatus::Stopped, WebsiteStatus::Failed], true)) {
            return false;
        }
        // FR-1110: an image that an administrator added can get a new digest for the same tag.
        // A rollout sets image_tag on each website that it updates.
        $sameTag = $available === $this->image->tag && $this->image_tag === null;

        return $this->currentTag() !== $available || $sameTag;
    }
}
