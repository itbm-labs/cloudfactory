<?php

namespace App\Enums;

/**
 * G20: the states of an update of the agents in stages (App\Models\AgentRollout). A rollout
 * that stopped or is complete does not change.
 */
enum AgentRolloutState: string implements State
{
    use ChecksChanges;

    case Running = 'running';
    case Paused = 'paused';
    case Done = 'done';
    case Stopped = 'stopped';

    public static function changes(): array
    {
        return [
            'running' => [self::Paused, self::Done, self::Stopped],
            'paused' => [self::Running, self::Stopped],
            'done' => [],
            'stopped' => [],
        ];
    }

    public static function what(): string
    {
        return 'update of the agents';
    }

    /**
     * The values of the states of a rollout that can continue, for a query. Only one such
     * rollout exists at a time.
     *
     * @return list<string>
     */
    public static function activeValues(): array
    {
        return [self::Running->value, self::Paused->value];
    }
}
