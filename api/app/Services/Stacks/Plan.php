<?php

namespace App\Services\Stacks;

use App\Models\Network;
use App\Models\Project;
use App\Models\ProjectEnvironment;

/**
 * What an apply of a stack file does (docs/stacks.md): the project, the environment and a row
 * for each member, in the order of the work. The preview shows it. The plan has the names of
 * the variables, never the values.
 */
final class Plan
{
    /** @var list<Member> */
    public array $members = [];

    /** The network of the previous file that the members leave, or null. Never in the answer. */
    public ?Network $previousNetwork = null;

    public function __construct(
        public string $projectName,
        public ?Project $project,
        public string $environmentName,
        public ?ProjectEnvironment $environment,
        public bool $prune,
        public Errors $errors,
    ) {}

    public function add(Member $member): Member
    {
        $this->members[] = $member;

        return $member;
    }

    /** The row of a member, or null. */
    public function member(string $type, string $name): ?Member
    {
        foreach ($this->members as $member) {
            if ($member->type === $type && $member->name === $name) {
                return $member;
            }
        }

        return null;
    }

    /** @return list<Member> */
    public function withAction(string ...$actions): array
    {
        return array_values(array_filter($this->members, fn (Member $m) => in_array($m->action, $actions, true)));
    }

    /** @return array<string, int> */
    public function counts(): array
    {
        $counts = array_fill_keys(Member::ACTIONS, 0);
        foreach ($this->members as $member) {
            $counts[$member->action]++;
        }

        return $counts;
    }

    public function toArray(): array
    {
        return [
            'valid' => ! $this->errors->any(),
            'project' => ['id' => $this->project?->id, 'name' => $this->projectName, 'action' => $this->project ? Member::UNCHANGED : Member::ADD],
            'environment' => ['id' => $this->environment?->id, 'name' => $this->environmentName, 'action' => $this->environment ? Member::UNCHANGED : Member::ADD],
            'prune' => $this->prune,
            'members' => array_map(fn (Member $m) => $m->toArray(), $this->members),
            'counts' => $this->counts(),
            'errors' => (object) $this->errors->all(),
        ];
    }
}
