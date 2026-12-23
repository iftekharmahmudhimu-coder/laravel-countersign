<?php

declare(strict_types=1);

namespace Countersign\Events;

use Countersign\Models\ApprovalRequest;

/**
 * Everyone required has signed. The action may now run once.
 */
final readonly class ApprovalGranted
{
    public function __construct(public ApprovalRequest $request) {}
}
