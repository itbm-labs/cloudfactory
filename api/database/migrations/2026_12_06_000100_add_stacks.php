<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stacks (docs/stacks.md). A stack file makes or changes the websites, the database servers and
 * the network of one project in one step.
 *
 * - "projects.stack_source" is the last file that the stack applied, with each value of the
 *   environment variables replaced by null. The values are only in websites.environment
 *   (encrypted). Null when no stack made the project.
 * - "stack_members" links each member that the stack made to the project. A second apply finds
 *   the members by "type" and "name". "prune" removes only members with a row here. The row goes
 *   with its website, database server or network (cascade), and with the project.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            // mediumText: the file can have 256 KiB, and MySQL "text" has 64 KiB. Not "json":
            // MySQL reorders the keys of a JSON column, and the order of the members matters.
            $table->mediumText('stack_source')->nullable();
            $table->timestamp('stack_applied_at')->nullable();
        });
        Schema::create('stack_members', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('project_id')->constrained()->cascadeOnDelete();
            // "website", "databaseServer" or "network".
            $table->string('type', 16);
            // The key of the member in the file, or the name of the network.
            $table->string('name', 40);
            // A resource is in at most one stack.
            $table->foreignUlid('website_id')->nullable()->unique()->constrained()->cascadeOnDelete();
            $table->foreignUlid('database_server_id')->nullable()->unique()->constrained()->cascadeOnDelete();
            $table->foreignUlid('network_id')->nullable()->unique()->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['project_id', 'type', 'name']);
        });
    }
};
