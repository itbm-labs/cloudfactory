<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Secret managers (docs/secret-managers.md). A secret account is an account of one customer at
 * HashiCorp Vault (or OpenBao), Infisical or Doppler. A secret reference is an environment
 * variable whose value the panel reads from a secret manager each time that it sends a job with
 * the website. The panel keeps no value.
 *
 * - "credentials" is the encrypted JSON of the token or of the client ID and secret.
 * - "settings" has the values that are not secret: the KV mount of Vault, the namespace, the
 *   project and the environment of Infisical, the project and the config of Doppler.
 * - "private_address" is true when an administrator set the address. Only then can the
 *   address be in a private network (adversarial review rule for customer URLs).
 * - A reference has one owner: a website, a project, an environment of a project, or the Git
 *   source of a website (a secret of the build commands). It goes with its owner.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('secret_accounts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('customer_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('name', 60);
            $table->string('address', 255);
            $table->text('credentials');
            $table->json('settings')->nullable();
            $table->boolean('private_address')->default(false);
            $table->timestamp('checked_at')->nullable();
            $table->string('check_error', 500)->nullable();
            $table->timestamps();
            $table->unique(['customer_id', 'name']);
        });
        Schema::create('secret_refs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('secret_account_id')->constrained();
            $table->foreignUlid('website_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignUlid('project_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignUlid('project_environment_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignUlid('git_source_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('name', 64);
            $table->string('path', 255)->default('');
            $table->string('key', 255);
            $table->timestamps();
            $table->unique(['website_id', 'name']);
            $table->unique(['project_id', 'name']);
            $table->unique(['project_environment_id', 'name']);
            $table->unique(['git_source_id', 'name']);
        });
    }
};
