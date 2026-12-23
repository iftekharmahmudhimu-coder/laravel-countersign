<?php

declare(strict_types=1);

namespace Countersign\Contracts;

use Countersign\ProposedAction;
use Countersign\Requirement;

interface ApprovalPolicy
{
    /**
     * Decide who must sign before the action runs. Return null to let it run without approval.
     *
     * This may be called several times for one action, so it must not have side effects.
     */
    public function requirement(ProposedAction $action): ?Requirement;
}
