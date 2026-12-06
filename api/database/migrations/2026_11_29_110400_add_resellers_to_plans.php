<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The plans that resellers make. A plan with a reseller_id belongs to that reseller, and only
 * the customers below the reseller can have it. Null: a plan of the provider, which an
 * administrator makes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->ulid('reseller_id')->nullable()->index();
        });
    }
};
