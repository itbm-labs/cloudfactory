<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Servers at cloud providers. A plugin can offer a server provider, for example Hetzner Cloud
 * (contract cf-server-provider/1). A server provider account has the credentials for one
 * provider. The panel asks the plugin to make a new server with cloud-init user data that
 * installs Cloudfactory and joins the panel with a join token for one server.
 *
 * - "credentials" of an account has the values of the fields of the manifest. The model keeps
 *   them encrypted.
 * - "account" is the name of the account at the provider, as the plugin gives it.
 * - A row of "provider_servers" is a server that the panel made at a provider. It waits in the
 *   state "creating" (the panel has no ID at the provider yet) or "joining" (the provider has
 *   the server) until the agent joins with "join_token_id". Then the row has "server_id", and
 *   it goes with the server. A server that does not join before "expires_at" gets the state
 *   "failed" with an error.
 * - "spec" has the names and the sizes from the catalogue of the provider, for the pages.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('server_provider_accounts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('plugin_id')->constrained();
            // The ID of the provider in the manifest of the plugin, for example "hetzner".
            $table->string('provider', 40);
            $table->string('name', 60);
            $table->text('credentials');
            $table->string('account', 100)->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
        });
        Schema::create('provider_servers', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('server_provider_account_id')->constrained();
            $table->foreignId('join_token_id')->nullable()->constrained()->nullOnDelete();
            // The server of the panel after the join. It goes with the server.
            $table->foreignUlid('server_id')->nullable()->unique()->constrained()->cascadeOnDelete();
            $table->string('name', 31);
            $table->json('roles');
            $table->string('location', 100);
            $table->string('server_type', 100);
            $table->string('image', 100);
            // The names and sizes from the catalogue, for the pages.
            $table->json('spec');
            $table->string('state', 20)->default('creating');
            $table->string('provider_id', 100)->nullable();
            $table->string('provider_state', 20)->nullable();
            $table->json('addresses')->nullable();
            $table->string('console_url', 300)->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('joined_at')->nullable();
            $table->timestamps();
            $table->index('state');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_servers');
        Schema::dropIfExists('server_provider_accounts');
    }
};
