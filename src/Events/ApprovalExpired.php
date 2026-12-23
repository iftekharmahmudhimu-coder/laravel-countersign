<?php

declare(strict_types=1);

namespace Countersign\Events;

use Countersign\Models\ApprovalRequest;

/**
 * Nobody finished approving the action in time, or the approval was not used in time.
 */
final readonly class ApprovalExpired
{
    public function __construct(public ApprovalRequest $request) {}
}
