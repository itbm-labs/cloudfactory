<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Server groups (docs/server-groups.md). A group has servers, and a plan can have a group. A
 * new website of a plan with a group goes to a server of that group. "placement" is the rule
 * that selects the server in the group: "fewest-websites", "least-load" or "random". Only the
 * plans with a reserved group can use the servers of that group.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('server_groups', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('name', 100);
            $table->string('description', 500)->nullable();
            $table->string('placement', 20)->default('fewest-websites');
            $table->boolean('reserved')->default(false);
            $table->timestamps();
        });
        // Each group has a different name, also in a different case.
        DB::statement('CREATE UNIQUE INDEX server_groups_name_lower_unique ON server_groups (lower(name))');
    }

    public function down(): void
    {
        Schema::dropIfExists('server_groups');
    }
};
