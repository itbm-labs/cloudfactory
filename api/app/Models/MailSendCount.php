<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The emails that a mailbox sent through a server in one UTC hour, from the reports of the agent
 * (App\Services\MailLimits). Each recipient counts as one email.
 */
#[Fillable([
    'address',
    'hour_at',
    'refused_domain',
    'refused_mailbox',
    'sent',
    'server_id',
])]
class MailSendCount extends Model
{
    protected function casts(): array
    {
        return [
            'hour_at' => 'datetime',
            'refused_domain' => 'integer',
            'refused_mailbox' => 'integer',
            'sent' => 'integer',
        ];
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }
}
