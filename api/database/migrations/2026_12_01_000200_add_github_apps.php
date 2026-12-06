<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The GitHub App of the panel and the GitHub accounts of the customers (docs/github-app.md).
 * The private key, the client secret and the webhook secret of the app are encrypted. A Git
 * source can deploy from a repository of an installation, with a short-lived token and no
 * deploy key.
 */
return new class extends Migration
{
    public function up(): void
    {
        // At most one row: the app of the panel.
        Schema::create('github_apps', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->unsignedBigInteger('app_id')->unique();
            $table->string('slug', 100)->unique();
            $table->string('name', 100);
            // The GitHub user or organisation that owns the app: "User" or "Organization".
            $table->string('owner_login', 100);
            $table->string('owner_type', 20);
            $table->string('html_url', 300);
            $table->string('client_id', 100);
            // Encrypted with APP_KEY.
            $table->text('client_secret');
            $table->text('private_key');
            $table->text('webhook_secret');
            // The permissions and the events that GitHub gave with the app.
            $table->json('permissions');
            $table->json('events');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // A GitHub account of a customer: an installation of the app on a GitHub user or
        // organisation. One installation belongs to one customer.
        Schema::create('github_installations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('github_app_id')->constrained('github_apps')->cascadeOnDelete();
            $table->foreignUlid('customer_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('installation_id')->unique();
            $table->unsignedBigInteger('account_id');
            $table->string('account_login', 100);
            $table->string('account_type', 20);
            // "all" or "selected": the repositories that the app can read.
            $table->string('repository_selection', 10);
            // "active", "suspended" or "removed" (the webhook events "installation").
            $table->string('state', 10)->default('active');
            $table->foreignId('connected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['customer_id', 'account_id']);
        });

        Schema::table('git_sources', function (Blueprint $table) {
            // A source with an installation deploys "https://github.com/<github_repository>.git"
            // with a token of the app, and gets its events from the app webhook.
            $table->foreignUlid('github_installation_id')->nullable()->constrained('github_installations')->nullOnDelete();
            $table->unsignedBigInteger('github_repository_id')->nullable();
            // "owner/name", as GitHub gives it.
            $table->string('github_repository', 200)->nullable();
            $table->index(['github_installation_id', 'github_repository_id']);
        });

        Schema::table('previews', function (Blueprint $table) {
            // The comment of the panel on the pull request (ReportPreviewComment).
            $table->unsignedBigInteger('github_comment_id')->nullable();
        });

        Schema::table('releases', function (Blueprint $table) {
            // The commit that got the status "pending" of this deploy (ReportCommitStatus).
            $table->string('github_status_commit', 64)->nullable();
            // The GitHub deployment of this deploy (ReportCommitStatus).
            $table->unsignedBigInteger('github_deployment_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('releases', fn (Blueprint $table) => $table->dropColumn(['github_status_commit', 'github_deployment_id']));
        Schema::table('previews', fn (Blueprint $table) => $table->dropColumn('github_comment_id'));
        Schema::table('git_sources', function (Blueprint $table) {
            $table->dropIndex(['github_installation_id', 'github_repository_id']);
            $table->dropConstrainedForeignId('github_installation_id');
            $table->dropColumn(['github_repository_id', 'github_repository']);
        });
        Schema::dropIfExists('github_installations');
        Schema::dropIfExists('github_apps');
    }
};
