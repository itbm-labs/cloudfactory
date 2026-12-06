<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The version of a container image of the customer that a website runs
 * (docs/container-images.md): the digest, the HTTP port and the start command. A change of the
 * image changes each website with a job. When the job of a website fails, the website keeps
 * the version that it had. Null when the website runs the current version of its image, and
 * for each other image.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('websites', function (Blueprint $table) {
            $table->json('image_pin')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('websites', fn (Blueprint $table) => $table->dropColumn('image_pin'));
    }
};
