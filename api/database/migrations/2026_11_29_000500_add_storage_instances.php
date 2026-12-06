<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The storage instances (docs/storage.md). A storage instance is one SeaweedFS process of one
 * customer on one storage server, in its own gVisor sandbox, with its own Unix user and its
 * own disk limit. A customer has one storage instance on each storage server that it uses.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storage_instances', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('customer_id')->constrained();
            $table->foreignUlid('server_id')->constrained();
            // The port of the S3 API on the private service address of the server. Only root
            // and the edge proxy can connect to it.
            $table->unsignedInteger('port');
            // "vcpus", "memoryBytes" and "diskBytes".
            $table->json('limits');
            $table->string('status')->default('starting');
            // The version of the S3 keys of the storage instance. Each change of a key or of a
            // bucket makes it larger. The agent does not write keys that are older than the
            // keys on the server (docs/storage.md#the-keys).
            $table->unsignedBigInteger('keys_version')->default(0);
            // The S3 key of the panel (docs/storage.md#the-panel-key). The panel uses it for the
            // bucket browser and the links. The secret key is encrypted.
            $table->string('panel_access_key', 20)->unique();
            $table->text('panel_secret_key');
            $table->timestamps();
            $table->unique(['customer_id', 'server_id']);
            $table->unique(['server_id', 'port']);
        });
    }
};
