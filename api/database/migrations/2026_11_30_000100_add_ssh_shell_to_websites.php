<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The SSH shell of a website (docs/security.md#the-ssh-shell). When it is on and SFTP is on, the
 * keys of the website can open a shell and run commands in the container of the website, through
 * the SFTP container of the server. The plan switch "ssh_shell" must also allow it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('websites', function (Blueprint $table) {
            $table->boolean('sftp_shell')->default(false)->after('sftp_keys');
        });
    }

    public function down(): void
    {
        Schema::table('websites', fn (Blueprint $table) => $table->dropColumn('sftp_shell'));
    }
};
