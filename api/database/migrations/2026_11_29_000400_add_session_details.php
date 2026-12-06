<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Session controls: the client address and the device of each sign-in session, for the list of
 * sessions of a user (SessionController). A support session also has the staff member who
 * started it (SupportSessionController).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->string('ip', 45)->nullable();
            $table->string('device', 100)->nullable();
            $table->foreignId('impersonator_id')->nullable()->constrained('users')->cascadeOnDelete();
        });
    }
};
