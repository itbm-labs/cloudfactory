<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The enforcement of the website limits (App\Services\BandwidthBlocks):
 *
 * - "bandwidth_blocked": true while the edge proxy blocks the public web traffic of the website,
 *   because its traffic of the calendar month reached its bandwidth limit.
 * - "limits_not_applied": the limits that the server of the website does not apply now, from
 *   the last report of the agent, for example ["inodes"]. Null when the agent did not report
 *   the website yet.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('websites', function (Blueprint $table) {
            $table->boolean('bandwidth_blocked')->default(false);
            $table->json('limits_not_applied')->nullable();
        });
    }
};
