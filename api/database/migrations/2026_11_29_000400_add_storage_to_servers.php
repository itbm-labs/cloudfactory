<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Storage servers (docs/storage.md). A server with the role "storage" gives S3-compatible
 * storage to the websites through the edge proxy, on one public host name.
 *
 * - "storage_hostname" is the name that the S3 clients of the websites connect to, for
 *   example "s3.example.net". It is unique: each name points to one server.
 * - "storage_status" is null until an administrator sets up storage on the server. Then it is
 *   "starting", "running" or "failed".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->string('storage_hostname')->nullable()->unique();
            $table->string('storage_status')->nullable();
        });
    }
};
