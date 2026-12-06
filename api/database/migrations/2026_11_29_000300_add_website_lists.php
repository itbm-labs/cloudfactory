<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Team roles: a member of a website owner can work on chosen websites only
 * (App\Http\Middleware\EnsureWebsiteList). With limited_websites, the member sees only the
 * websites in user_websites. With an empty list, the member sees no website.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('limited_websites')->default(false);
        });
        Schema::create('user_websites', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('website_id')->constrained()->cascadeOnDelete();
            $table->primary(['user_id', 'website_id']);
        });
    }
};
