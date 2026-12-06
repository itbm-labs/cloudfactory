<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The log forwarders of the websites (docs/log-forwarding.md). The agent of the server of the
 * website sends the access log, the output and the errors of the website to each forwarder
 * that is on: a syslog server over TLS, the push API of Grafana Loki or an HTTP log intake.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('log_forwarders', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('website_id')->constrained()->cascadeOnDelete();
            // "syslog", "loki" or "http".
            $table->string('kind', 10);
            $table->string('name', 100);
            // The address of the destination, with no user name and no password.
            $table->string('url', 500);
            // The logs that the forwarder sends: "access", "output" and "error".
            $table->json('sources');
            // The credentials of the destination, encrypted: for Loki a user name and a password
            // or a token, and a tenant; for HTTP the name and the value of one header.
            $table->text('credentials')->nullable();
            $table->boolean('enabled')->default(true);
            $table->timestamps();
        });
    }
};
