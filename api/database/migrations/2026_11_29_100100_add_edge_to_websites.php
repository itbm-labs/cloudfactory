<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The settings of each website in the edge proxy that are not its protection
 * (App\Services\WebsiteEdge): the maintenance mode, its allowed addresses and its message.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('websites', function (Blueprint $table) {
            $table->json('edge')->nullable();
        });
    }
};
