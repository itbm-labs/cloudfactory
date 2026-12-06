<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * G15: the deleted websites and mailboxes that a user can restore. The backups of a deleted
 * website or mailbox stay for a set time (backup_removals, mailbox_snapshots.remove_after).
 * During that time, the panel keeps the settings of the website or the mailbox here. A
 * restore makes the website or the mailbox again with the same ID, and restores the newest
 * backup (App\Services\WebsiteRebuild).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deleted_websites', function (Blueprint $table) {
            // The ID of the website. A restore gives the website the same ID, so that its
            // snapshots in the repository (tag "website=ID") are its snapshots again.
            $table->string('id', 26)->primary();
            $table->foreignUlid('customer_id')->constrained()->cascadeOnDelete();
            // The server can be gone: there is no foreign key.
            $table->string('server_id', 26);
            $table->string('name');
            $table->string('kind');
            // The website with its domains, databases, database users and cron jobs, and the
            // records of its snapshots. It has the environment variables, so it is encrypted.
            $table->text('record');
            // The state of a restore: the step, its jobs and the error.
            $table->json('rebuild')->nullable();
            $table->timestamp('deleted_at');
            $table->timestamp('remove_after')->index();
            $table->timestamps();
            $table->index(['customer_id', 'deleted_at']);
        });

        Schema::create('deleted_mailboxes', function (Blueprint $table) {
            // The ID of the mailbox. Its snapshots (mailbox_snapshots.mailbox_id) have it.
            $table->string('id', 26)->primary();
            $table->foreignUlid('customer_id')->constrained()->cascadeOnDelete();
            // A mailbox of a mail domain that is gone cannot come back.
            $table->foreignUlid('mail_domain_id')->constrained()->cascadeOnDelete();
            $table->string('local_part');
            $table->string('address');
            // The size and the encryption keys of the mailbox. The private key has a password,
            // and the record is encrypted.
            $table->text('record');
            $table->timestamp('deleted_at');
            $table->timestamp('remove_after')->index();
            $table->timestamps();
            $table->index(['customer_id', 'deleted_at']);
        });

        Schema::table('snapshots', function (Blueprint $table) {
            // The password hash of each database user of the website in the database servers
            // of the backup, by "engine:name". Encrypted.
            $table->text('user_hashes')->nullable();
        });
    }
};
