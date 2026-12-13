<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The sending limits that the mail server of a server with no mail cluster has
 * (App\Services\MailLimits). The mail cluster keeps the value for its members.
 *
 * - Null: the panel did not apply limits to the mail server. This is the same as no limits.
 * - A hash: the limits that the last SetMailLimits job that succeeded applied.
 * - An empty string: the panel does not know the limits of the mail server, for example after a
 *   failed job. The panel sends the limits again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->string('mail_limits_hash', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn('mail_limits_hash');
        });
    }
};
