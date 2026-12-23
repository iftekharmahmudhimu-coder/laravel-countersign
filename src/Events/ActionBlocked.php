<?php

declare(strict_types=1);

namespace Countersign\Events;

use Countersign\Models\ApprovalRequest;
use Countersign\ProposedAction;

/**
 * Something tried to run a guarded action without valid approval, and was stopped. Worth alerting on.
 */
final readonly class ActionBlocked
{
    public function __construct(
        public ProposedAction $action,
        public string $reason,
        public ?ApprovalRequest $request = null,
    ) {}
}
