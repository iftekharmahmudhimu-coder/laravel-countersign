<?php

declare(strict_types=1);

namespace Countersign\Events;

use Countersign\Models\ApprovalRequest;
use Throwable;

/**
 * The approved action ran and failed. The approval is used up: trying again needs a new one.
 */
final readonly class ActionFailed
{
    public function __construct(public ApprovalRequest $request, public ?Throwable $exception = null) {}
}
