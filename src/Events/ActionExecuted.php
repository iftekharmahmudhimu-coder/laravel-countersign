<?php

declare(strict_types=1);

namespace Countersign\Events;

use Countersign\Models\ApprovalRequest;

/**
 * The approved action ran successfully.
 */
final readonly class ActionExecuted
{
    public function __construct(public ApprovalRequest $request) {}
}
