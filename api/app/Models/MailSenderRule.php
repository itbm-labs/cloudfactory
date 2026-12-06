<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A sender rule of a mail domain. "block": the mail server refuses the mail of the sender.
 * "allow": the spam filter does not check the mail of the sender.
 *
 * A rule with no mailbox is for all addresses of the domain. A block rule of a mailbox is for
 * the address of the mailbox only, not for its aliases or the catch-all address. An allow rule
 * of a mailbox also applies to the mail that goes to the mailbox through an alias or the
 * catch-all address.
 */
#[Fillable([
    'action',
    'customer_id',
    'mail_domain_id',
    'mailbox_id',
    'sender',
])]
class MailSenderRule extends Model
{
    use HasUlids;

    public const ALLOW = 'allow';

    public const BLOCK = 'block';

    /** The rules of one mail domain: the rules of the domain and of its mailboxes together. */
    public const MAX_PER_DOMAIN = 500;

    /** The senders of one request. */
    public const MAX_PER_REQUEST = 100;

    /**
     * The agent keeps each rule with the key "<address>|<sender>". The address is the address
     * of the mailbox, or "@" and the domain. The key has at most 255 characters.
     */
    public const MAX_KEY = 255;

    public function domain(): BelongsTo
    {
        return $this->belongsTo(MailDomain::class, 'mail_domain_id');
    }

    public function mailbox(): BelongsTo
    {
        return $this->belongsTo(Mailbox::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** The address of the mailbox, or "@" and the domain for a rule of the domain. */
    public function address(): string
    {
        return ($this->mailbox?->local_part ?? '').'@'.$this->domain->name;
    }
}
