<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A resource of a subject that is near its limit (App\Services\UsageRecorder and
 * App\Services\MailLimits). The alert is open while "resolved_at" is null.
 */
#[Fillable(['subject_type', 'subject_id', 'customer_id', 'server_id', 'resource', 'level', 'used', 'limit', 'percent', 'notified_level', 'opened_at', 'resolved_at'])]
class UsageAlert extends Model
{
    use HasUlids;

    public const WEBSITE = 'website';

    public const SERVER = 'server';

    public const DATABASE_SERVER = 'database_server';

    /** A mailbox (FR-603). A mailbox can have alerts for more than one resource. */
    public const MAILBOX = 'mailbox';

    /** A mail domain that sent almost all the emails of its sending limit. Its resource is "sends". */
    public const MAIL_DOMAIN = 'mail_domain';

    public const WARNING = 'warning';

    public const CRITICAL = 'critical';

    /** The names of the resources for people, for example in an email. */
    public const RESOURCE_NAMES = [
        'cpu' => 'CPU',
        'memory' => 'Memory',
        'disk' => 'Disk',
        'bandwidth' => 'Bandwidth',
        'processes' => 'Processes',
        'sends' => 'Hourly sending',
        'storage' => 'Mailbox storage',
    ];

    protected function casts(): array
    {
        return ['used' => 'float', 'limit' => 'float', 'percent' => 'float', 'opened_at' => 'datetime', 'resolved_at' => 'datetime'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function isOpen(): bool
    {
        return $this->resolved_at === null;
    }
}
