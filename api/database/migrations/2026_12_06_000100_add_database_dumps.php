<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Database dumps (docs/databases.md): the export of one database as a dump file, and the
 * import of a dump file into one database. The agent sends the file of an export to the panel
 * in parts. A user sends the file of an import to the panel in parts. The panel keeps each
 * file on its own disk for some days.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('database_dumps', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('database_id')->constrained()->cascadeOnDelete();
            // "export" or "import".
            $table->string('direction', 10);
            // App\Models\DatabaseDump: "uploading", "uploaded", "running", "ready", "imported",
            // "failed" or "expired".
            $table->string('status', 20);
            // The name of the file: the name of the download, or the name of the upload.
            $table->string('file_name');
            // The size of the file. For an export, it is known when the dump is ready.
            $table->unsignedBigInteger('size_bytes')->default(0);
            // The bytes that the panel has now.
            $table->unsignedBigInteger('received_bytes')->default(0);
            // The SHA-256 hash of the file of an export, from the result of the job.
            $table->string('sha256', 64)->nullable();
            // Import only: true empties the database before the load ("Replace"), false loads
            // the dump into the database as it is ("Add").
            $table->boolean('replace')->nullable();
            // The file in the directory of the exports of the panel. Null when the panel removed it.
            $table->string('path')->nullable();
            // The job of the agent that makes or loads the dump.
            $table->foreignUlid('job_id')->nullable()->constrained('agent_jobs')->nullOnDelete();
            $table->string('error', 4000)->nullable();
            // The panel removes the file at this time.
            $table->timestamp('expires_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['database_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('database_dumps');
    }
};
