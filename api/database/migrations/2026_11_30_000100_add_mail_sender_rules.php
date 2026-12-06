<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The sender rules of the mail domains (App\Services\MailPolicy). A rule blocks or allows the
 * mail of a sender, for all addresses of a domain ("mailbox_id" null) or for one mailbox.
 *
 * - "sender" is a mail address, or "@" and a domain for all addresses of that domain.
 * - "action" is "block" or "allow".
 * - The panel checks that a domain or a mailbox has one rule for each sender. A unique index
 *   cannot do it, because "mailbox_id" is null for a rule of the domain.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mail_sender_rules', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('mail_domain_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('mailbox_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('sender', 254);
            $table->string('action', 5);
            $table->timestamps();
            $table->index(['mail_domain_id', 'mailbox_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_sender_rules');
    }
};
