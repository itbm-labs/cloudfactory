<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A destination of the logs of a website (docs/log-forwarding.md): a syslog server over TLS,
 * the push API of Grafana Loki or an HTTP log intake. The agent of the server of the website
 * sends the entries (App\Services\LogForwarding). The API never gives the credentials.
 */
#[Fillable([
    'website_id',
    'kind',
    'name',
    'url',
    'sources',
    'credentials',
    'enabled',
])]
#[Hidden(['credentials'])]
class LogForwarder extends Model
{
    use HasUlids;

    public const SYSLOG = 'syslog';

    public const LOKI = 'loki';

    public const HTTP = 'http';

    public const KINDS = [self::SYSLOG, self::LOKI, self::HTTP];

    /** The logs that a forwarder can send. */
    public const SOURCES = ['access', 'output', 'error'];

    protected function casts(): array
    {
        return [
            'sources' => 'array',
            'credentials' => 'encrypted:array',
            'enabled' => 'boolean',
        ];
    }

    public function website(): BelongsTo
    {
        return $this->belongsTo(Website::class);
    }
}
