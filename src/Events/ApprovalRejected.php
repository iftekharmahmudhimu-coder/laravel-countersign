<?php

declare(strict_types=1);

namespace Countersign\Events;

use Countersign\Models\ApprovalRequest;

/**
 * A reviewer rejected the action.
 */
final readonly class ApprovalRejected
{
    public function __construct(public ApprovalRequest $request) {}
}
