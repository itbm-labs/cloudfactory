<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The image that a website runs when a deploy built it from a Dockerfile
 * (docs/container-images.md#builds-from-a-dockerfile): the release of the image and its HTTP
 * port. Null when the website runs its own image (image_id).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('websites', function (Blueprint $table) {
            $table->json('built_image')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('websites', fn (Blueprint $table) => $table->dropColumn('built_image'));
    }
};
