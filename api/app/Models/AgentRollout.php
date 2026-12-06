<?php

namespace App\Models;

use App\Enums\AgentRolloutState;
use App\Models\Concerns\GuardsState;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * G20: an update of the agents of the servers in the stages of a rollout (Rollout::STAGES).
 * Each entry of servers has the keys id, name, fromVersion, state (pending, updating,
 * waiting, done, failed or skipped), jobId, at and error.
 */
#[Fillable(['to_version', 'state', 'stage', 'servers', 'stage_sizes'])]
class AgentRollout extends Model
{
    use GuardsState, HasUlids;

    /** The table of the permitted changes is in App\Enums\AgentRolloutState. */
    public static function stateAttribute(): string
    {
        return 'state';
    }

    protected function casts(): array
    {
        return ['state' => AgentRolloutState::class, 'servers' => 'array', 'stage_sizes' => 'array', 'stage' => 'integer'];
    }

    /** True while the rollout can continue. */
    public function active(): bool
    {
        return ! $this->state->isFinal();
    }

    /**
     * The number of servers that must have the new agent, or a failure, at the end of a stage.
     * A skipped server does not count, so the next server takes its place. The rollout keeps
     * the number of a stage that is complete (stage_sizes).
     */
    public function stageTarget(int $stage): int
    {
        $total = count(array_filter($this->servers, fn (array $s) => $s['state'] !== 'skipped'));
        if ($total === 0) {
            return 0;
        }
        if ($stage === 0) {
            return 1;
        }

        return max(1, (int) ceil($total * Rollout::STAGES[$stage]['share']));
    }
}
