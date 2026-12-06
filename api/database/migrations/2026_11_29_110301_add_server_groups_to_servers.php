<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The group of a server, and the switch "Accept new websites". A server that does not accept
 * new websites keeps its websites, and the panel puts no new website on it. An administrator
 * can still select it for a new website.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->foreignUlid('server_group_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('accepts_websites')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('server_group_id');
            $table->dropColumn('accepts_websites');
        });
    }
};
