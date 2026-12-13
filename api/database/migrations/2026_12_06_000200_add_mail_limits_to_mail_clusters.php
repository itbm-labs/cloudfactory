<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The sending limits that the mail servers of a mail cluster have (App\Services\MailLimits). The
 * members share the limits. The values are the same as the values of servers.mail_limits_hash.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mail_clusters', function (Blueprint $table) {
            $table->string('mail_limits_hash', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mail_clusters', function (Blueprint $table) {
            $table->dropColumn('mail_limits_hash');
        });
    }
};
