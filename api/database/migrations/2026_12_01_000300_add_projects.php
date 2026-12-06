<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Projects (docs/projects.md). A project of a customer groups websites and database servers in
 * environments, for example "production", "staging" and "preview". A project and each of its
 * environments have shared environment variables. A website gets the variables of its project,
 * then the variables of its environment, then its own variables. A later value replaces an
 * earlier value with the same name.
 *
 * "environment" is the encrypted JSON of the variables, as in the table websites.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('projects', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('customer_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('description', 200)->default('');
            $table->text('environment')->nullable();
            $table->timestamps();
            $table->unique(['customer_id', 'name']);
        });
        Schema::create('project_environments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('project_id')->constrained()->cascadeOnDelete();
            $table->string('name', 40);
            $table->text('environment')->nullable();
            $table->timestamps();
            $table->unique(['project_id', 'name']);
        });
        // A database server is in one environment of a project of its customer, or in none.
        Schema::table('database_servers', function (Blueprint $table) {
            $table->foreignUlid('project_environment_id')->nullable()->constrained()->nullOnDelete();
        });
    }
};
