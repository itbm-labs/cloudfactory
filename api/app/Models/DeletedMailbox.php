<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * G15: a deleted mailbox that a user can restore while its backups stay. "record" has the
 * size and the encryption of the mailbox. A restore makes the mailbox again with the same ID
 * and a new password, then restores its newest backup.
 */
#[Hidden(['record'])]
#[Fillable(['id', 'customer_id', 'mail_domain_id', 'local_part', 'address', 'record', 'deleted_at', 'remove_after'])]
class DeletedMailbox extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'record' => 'encrypted:array',
            'deleted_at' => 'datetime',
            'remove_after' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function domain(): BelongsTo
    {
        return $this->belongsTo(MailDomain::class, 'mail_domain_id');
    }
}
