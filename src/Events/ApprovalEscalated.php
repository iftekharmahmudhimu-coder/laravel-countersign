<?php

declare(strict_types=1);

namespace Countersign\Events;

use Countersign\Models\ApprovalRequest;

/**
 * The request waited too long, so holders of the escalation ability may now sign it too.
 */
final readonly class ApprovalEscalated
{
    public function __construct(public ApprovalRequest $request) {}
}
