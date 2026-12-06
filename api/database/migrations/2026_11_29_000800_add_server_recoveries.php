<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * G04: the recovery of a lost server onto a different server (App\Services\ServerRecoveries).
 * The panel makes the database servers, the websites, the mail domains and the storage
 * instances of the lost server again on the new servers, and restores them from the repository
 * of the lost server.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('server_recoveries', function (Blueprint $table) {
            $table->ulid('id')->primary();
            // The lost server. The administrator removes it after the recovery: there is no
            // foreign key.
            $table->string('server_id', 26)->index();
            $table->string('server_name');
            // The server that gets the websites and the database servers, or null when the
            // lost server had none.
            $table->string('target_server_id', 26)->nullable();
            // The server that gets the mail domains, or null when the lost server had none.
            $table->string('mail_server_id', 26)->nullable();
            // The server that gets the storage instances, or null when the lost server had none.
            $table->string('storage_server_id', 26)->nullable();
            // The IDs of the database servers, websites, mail domains, mailboxes, aliases and
            // storage instances of the lost server, and the password hash of each mailbox.
            // Encrypted.
            $table->text('plan');
            // "running", "failed" or "complete".
            $table->string('state');
            // The step, its jobs by item, the items that failed and the error.
            $table->string('step')->nullable();
            $table->json('jobs');
            $table->json('failed');
            $table->text('error')->nullable();
            $table->json('notes');
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }
};
