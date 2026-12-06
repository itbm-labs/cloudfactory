<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The texts of the pages of a reseller that the visitors of its websites see in place of the
 * website (App\Services\EdgePages). The column has only the texts that the reseller changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->json('edge_pages')->nullable();
        });
    }
};
