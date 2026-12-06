<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * G05: the backups of the panel. Each row is one restic snapshot in the repository of the
 * panel backups ("<target>/panel"). The recovery key of the panel server encrypts the
 * repository. The panel does not have the key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('panel_snapshots', function (Blueprint $table) {
            $table->ulid('id')->primary();
            // "scheduled", "manual" or "update" (the backup before an update of the panel).
            $table->string('kind', 16);
            $table->string('restic_id', 64)->unique();
            $table->unsignedBigInteger('size_bytes')->default(0);
            // The repository of the backup. The backup target can change later.
            $table->string('target');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('panel_snapshots');
    }
};
