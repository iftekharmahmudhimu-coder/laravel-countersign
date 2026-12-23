<?php

declare(strict_types=1);

namespace Countersign\Events;

use Countersign\Models\ApprovalRequest;

/**
 * The request was withdrawn, or the conversation it belonged to moved on.
 */
final readonly class ApprovalCancelled
{
    public function __construct(public ApprovalRequest $request) {}
}
