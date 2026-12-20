<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The vulnerability scans of the images (docs/image-scans.md). A row is the last scan of one
 * version of an image:
 *
 * - an image of a registry (an image of an administrator or of a customer) and its digest, or
 * - the image that a deploy built for a release, with the ID of that image as "digest".
 *
 * "customer_id" is the customer of the image, or null for an image of an administrator: only
 * administrators see the scans of those images. "website_id" is the website whose server and
 * Unix user ran the last scan. "state" is "running", "done" or "failed". A failed scan keeps the
 * result of the scan before it. "counts" has the number of vulnerabilities of each severity,
 * and "findings" the most severe vulnerabilities (ImageScans::MAX_FINDINGS).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('image_scans', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('image_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignUlid('release_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('digest', 80);
            $table->foreignUlid('customer_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignUlid('website_id')->nullable()->constrained()->nullOnDelete();
            $table->ulid('agent_job_id')->nullable()->index();
            $table->string('trigger', 20);
            $table->string('state', 20);
            $table->json('counts')->nullable();
            $table->unsignedInteger('total')->default(0);
            $table->unsignedInteger('fixable')->default(0);
            $table->unsignedInteger('exploited')->default(0);
            $table->json('findings')->nullable();
            $table->boolean('truncated')->default(false);
            $table->string('distro', 100)->nullable();
            $table->string('scanner', 60)->nullable();
            $table->timestamp('database_built_at')->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('scanned_at')->nullable();
            $table->timestamps();
            $table->unique(['image_id', 'digest']);
            $table->unique('release_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('image_scans');
    }
};
