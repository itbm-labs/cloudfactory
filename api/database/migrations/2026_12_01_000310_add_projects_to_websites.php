<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Projects (docs/projects.md): a website is in one environment of a project of its customer,
 * or in none. The website gets the shared variables of the project and of the environment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('websites', function (Blueprint $table) {
            $table->foreignUlid('project_environment_id')->nullable()->constrained()->nullOnDelete();
        });
    }
};
