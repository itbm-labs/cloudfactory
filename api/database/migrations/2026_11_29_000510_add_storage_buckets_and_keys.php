<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The S3 buckets and keys of the storage instances (docs/storage.md). A bucket and a key are
 * in one storage instance. A key can use only the buckets that it has a grant for.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storage_buckets', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('customer_id')->constrained();
            $table->foreignUlid('storage_instance_id')->constrained()->cascadeOnDelete();
            // The names are unique in the panel: the edge proxy of a storage server finds the
            // storage instance of a request from the name of the bucket.
            $table->string('name', 63)->unique();
            $table->string('status')->default('creating');
            $table->timestamps();
        });

        Schema::create('storage_keys', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('customer_id')->constrained();
            $table->foreignUlid('storage_instance_id')->constrained()->cascadeOnDelete();
            // The name of the key in the panel, for example "Backup tool".
            $table->string('name', 100);
            $table->string('access_key', 20)->unique();
            // Encrypted. The agent needs the secret each time that it writes the keys.
            $table->text('secret_key');
            $table->string('status')->default('pending');
            // The keys version of the storage instance at the last change of the key.
            $table->unsignedBigInteger('version')->default(0);
            $table->timestamps();
            $table->unique(['storage_instance_id', 'name']);
        });

        Schema::create('storage_key_grants', function (Blueprint $table) {
            $table->foreignUlid('storage_key_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('storage_bucket_id')->constrained()->cascadeOnDelete();
            // "read" or "write".
            $table->string('access');
            $table->primary(['storage_key_id', 'storage_bucket_id']);
        });
    }
};
