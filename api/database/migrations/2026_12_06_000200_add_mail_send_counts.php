<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The emails that each mailbox sent through a server in one UTC hour, from the reports of the
 * agent (App\Services\MailLimits). Each member of a mail cluster reports the mail that it sent,
 * so the count of a mailbox is the sum of the rows of all members.
 *
 * - "address" is the address of the mailbox in lower case.
 * - "hour_at" is the start of the UTC hour.
 * - "sent" is the number of accepted recipients.
 * - "refused_mailbox" is the number of recipients and messages that the limit of the mailbox
 *   refused, and "refused_domain" the number that the limit of the mail domain refused. The
 *   agent does not report the refusals of the limit of the server.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mail_send_counts', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('server_id')->constrained()->cascadeOnDelete();
            $table->string('address', 320);
            $table->timestamp('hour_at');
            $table->unsignedInteger('sent')->default(0);
            $table->unsignedInteger('refused_mailbox')->default(0);
            $table->unsignedInteger('refused_domain')->default(0);
            $table->timestamps();
            $table->unique(['server_id', 'address', 'hour_at']);
            $table->index(['hour_at', 'address']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_send_counts');
    }
};
