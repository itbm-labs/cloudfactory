<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The container images of the customers (docs/container-images.md). An image of a customer is
 * an image of the family "custom" with the ID of its customer. Only the websites of that
 * customer can use it. The digest of the image pins it: the agent pulls only that digest.
 *
 * - "registry_username" and "registry_password" are the sign-in to a private registry. The
 *   panel keeps the password encrypted and never shows it again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('images', function (Blueprint $table) {
            $table->foreignUlid('customer_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('registry_username')->nullable();
            $table->text('registry_password')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('images', function (Blueprint $table) {
            $table->dropConstrainedForeignId('customer_id');
            $table->dropColumn(['registry_username', 'registry_password']);
        });
    }
};
