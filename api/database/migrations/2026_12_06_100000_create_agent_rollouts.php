<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** G20: the update of the agents of the servers in stages (App\Services\AgentRollouts). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_rollouts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('to_version');
            $table->string('state')->default('running');
            $table->unsignedTinyInteger('stage')->default(0);
            // One entry for each server, in the order of the update: the ID, the name, the
            // version before the update, the state, the job, the time of the last change and
            // the error.
            $table->json('servers');
            // The number of servers of each stage that is complete. A server that the rollout
            // skips later does not change it.
            $table->json('stage_sizes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_rollouts');
    }
};
