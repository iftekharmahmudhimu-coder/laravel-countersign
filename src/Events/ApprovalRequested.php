<?php

declare(strict_types=1);

namespace Countersign\Events;

use Countersign\Models\ApprovalRequest;

/**
 * An agent wants to do something that needs approval.
 */
final readonly class ApprovalRequested
{
    public function __construct(public ApprovalRequest $request) {}
}
