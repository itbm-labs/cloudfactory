<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The sending limits that the mail server has (App\Services\MailLimits). "mail_limits_hash" is
 * the hash of the limits of the last SetMailLimits job that succeeded: on the mail cluster for
 * the members of a cluster, and on the server for a server with no cluster. Null when the mail
 * server has no limits from the panel.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->string('mail_limits_hash', 64)->nullable();
        });
        Schema::table('mail_clusters', function (Blueprint $table) {
            $table->string('mail_limits_hash', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mail_clusters', function (Blueprint $table) {
            $table->dropColumn('mail_limits_hash');
        });
        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn('mail_limits_hash');
        });
    }
};
