<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Team roles: the role of each user in the team of its account (App\Enums\TeamRole), and the
 * kind of each token: a sign-in session or an API token (App\Models\AccessToken).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('team_role', 20)->default('manager');
        });
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->string('kind', 10)->default('api');
        });
    }
};
