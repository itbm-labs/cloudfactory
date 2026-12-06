<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The apps of the websites (docs/packs.md#the-app-contract-cf-app1). A website has one app at
 * most. The panel installs the app when it makes the website, and keeps the values of the
 * manifest that the website needs after the install: the cron jobs, the commands of a backup
 * and of a restore, and the secrets of the placeholders.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('website_apps', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('website_id')->unique()->constrained()->cascadeOnDelete();
            // The pack of the app. A pack that an administrator removed leaves the app as it is.
            $table->foreignUlid('pack_id')->nullable()->constrained('packs')->nullOnDelete();
            $table->string('slug', 40);
            $table->string('name', 100);
            $table->string('pack_version', 40);
            $table->string('app_version', 40);
            // The SHA-256 hash of the exact bytes of the manifest. The agent installs the app only
            // from a pack with this hash.
            $table->string('manifest_sha256', 64);
            // "frankenphp", "apache-php-fpm", "node" or "python".
            $table->string('runtime', 20);
            // "mariadb", "postgresql", "none" or the name of a database pack.
            $table->string('engine', 40);
            $table->foreignUlid('database_id')->nullable()->constrained()->nullOnDelete();
            // "installing", "ready" or "failed".
            $table->string('status', 20)->default('installing');
            $table->text('error')->nullable();
            $table->string('admin_user', 60)->nullable();
            $table->string('admin_path', 200)->default('/');
            // The start command of a Node.js or Python app.
            $table->string('start', 1000)->nullable();
            // The cron jobs of the app: [{schedule, command}]. The panel adds them to the website
            // after the install.
            $table->json('cron');
            // The commands of a backup and of a restore of the files.
            $table->json('backup');
            $table->json('restore');
            // The secrets of the placeholders, encrypted: {secret, named: {NAME: value}}.
            $table->text('secrets');
            // The install job that waits for the website and the database. It has the passwords,
            // encrypted. The panel removes it when it sends the install job.
            $table->text('pending_install')->nullable();
            $table->timestamp('installed_at')->nullable();
            $table->timestamps();
            $table->index(['slug', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('website_apps');
    }
};
