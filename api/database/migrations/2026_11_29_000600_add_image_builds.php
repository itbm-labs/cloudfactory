<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The builds of an image from a Dockerfile in the Git repository of a website
 * (docs/container-images.md#builds-from-a-dockerfile).
 *
 * - "build_mode" of a Git source is "commands" (the build commands, in the image of the
 *   website) or "dockerfile" (a deploy builds the image of the website). "dockerfile" and
 *   "build_context" are paths in the repository. "container_port" is the HTTP port of the
 *   image that the build makes.
 * - "built_image" of a release is the image that its deploy built: its ID and its HTTP port.
 *
 * The column of the websites is in add_image_builds_to_websites.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('git_sources', function (Blueprint $table) {
            $table->string('build_mode', 20)->default('commands');
            $table->string('dockerfile', 200)->default('Dockerfile');
            $table->string('build_context', 200)->default('.');
            $table->unsignedInteger('container_port')->default(8080);
        });
        Schema::table('releases', function (Blueprint $table) {
            $table->json('built_image')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('releases', fn (Blueprint $table) => $table->dropColumn('built_image'));
        Schema::table('git_sources', fn (Blueprint $table) => $table->dropColumn(['build_mode', 'dockerfile', 'build_context', 'container_port']));
    }
};
