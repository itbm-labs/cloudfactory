<?php

namespace App\Plans\Features;

use App\Plans\PlanLimit;
use App\Validation\InputRules;

/** The number of log forwarders of each website (docs/log-forwarding.md). */
class LogForwarders extends PlanLimit
{
    public function key(): string
    {
        return 'log_forwarders';
    }

    public function label(): string
    {
        return 'Log forwarders';
    }

    public function description(): string
    {
        return 'The number of log forwarders of each website. 0 turns log forwarding off.';
    }

    public function default(): int
    {
        return 3;
    }

    /** The agent accepts this number of forwarders for each website. */
    public function max(): int
    {
        return InputRules::MAX_LOG_FORWARDERS;
    }
}
