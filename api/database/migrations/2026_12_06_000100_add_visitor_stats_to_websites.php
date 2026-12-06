<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The visitor statistics of a website (docs/visitor-statistics.md). The agent of the server of
 * the website counts the requests of the edge proxy while the statistics are on. They are off
 * by default. The panel sets the column when the agent completes the job SetVisitorStats.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('websites', function (Blueprint $table) {
            $table->boolean('visitor_stats')->default(false);
        });
    }
};
