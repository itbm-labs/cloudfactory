<?php

namespace App\Services\Stacks;

use App\Models\DatabaseServer;
use App\Models\Network;
use App\Models\Website;

/**
 * One row of the plan of a stack (docs/stacks.md): a website, a database server or a network,
 * and what an apply does with it.
 */
final class Member
{
    public const ADD = 'add';

    public const CHANGE = 'change';

    public const UNCHANGED = 'unchanged';

    public const RETRY = 'retry';

    public const REMOVE = 'remove';

    public const KEEP = 'keep';

    public const ACTIONS = [self::ADD, self::CHANGE, self::UNCHANGED, self::RETRY, self::REMOVE, self::KEEP];

    /**
     * @param  list<array{field: string, from: mixed, to: mixed}>  $changes
     * @param  array{set: list<string>, keep: list<string>, remove: list<string>}|null  $environment  the names of the variables, never the values
     * @param  array<string, mixed>  $work  what the apply needs, never in the answer
     */
    public function __construct(
        public string $type,
        public string $name,
        public string $action,
        public string $reason,
        public array $changes = [],
        public ?array $environment = null,
        public bool $restart = false,
        public Website|DatabaseServer|Network|null $resource = null,
        public array $work = [],
    ) {}

    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'name' => $this->name,
            'action' => $this->action,
            'reason' => $this->reason,
            'changes' => $this->changes,
            'environment' => $this->environment,
            'restart' => $this->restart,
            'resource' => match (true) {
                $this->resource instanceof Website => ['id' => $this->resource->id, 'name' => $this->resource->name, 'status' => $this->resource->status->value],
                $this->resource instanceof DatabaseServer => ['id' => $this->resource->id, 'name' => $this->resource->name, 'status' => $this->resource->status],
                $this->resource instanceof Network => ['id' => $this->resource->id, 'name' => $this->resource->name, 'status' => null],
                default => null,
            },
        ];
    }
}
