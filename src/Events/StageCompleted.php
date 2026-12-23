<?php

declare(strict_types=1);

namespace Countersign\Events;

use Countersign\Models\ApprovalRequest;

/**
 * A stage was fully signed and the next one is now open.
 */
final readonly class StageCompleted
{
    public function __construct(public ApprovalRequest $request) {}
}
