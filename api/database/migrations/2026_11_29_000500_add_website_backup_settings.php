<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * G18: the backup settings of a website. With backups_enabled off, the panel makes no
 * scheduled backups of the website. backup_excludes is the list of the paths in the website
 * that the backups leave out.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('websites', function (Blueprint $table) {
            $table->boolean('backups_enabled')->default(true);
            $table->json('backup_excludes')->nullable();
        });
    }
};
