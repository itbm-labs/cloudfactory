<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The server group and the location that a new server gets when it joins with the token. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('join_tokens', function (Blueprint $table) {
            $table->foreignUlid('server_group_id')->nullable()->constrained()->nullOnDelete();
            $table->string('location', 100)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('join_tokens', function (Blueprint $table) {
            $table->dropConstrainedForeignId('server_group_id');
            $table->dropColumn('location');
        });
    }
};
