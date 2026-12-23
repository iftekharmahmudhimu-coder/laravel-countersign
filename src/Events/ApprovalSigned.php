<?php

declare(strict_types=1);

namespace Countersign\Events;

use Countersign\Models\ApprovalRequest;
use Countersign\Support\Actor;

/**
 * One reviewer signed. More signatures may still be needed.
 */
final readonly class ApprovalSigned
{
    public function __construct(public ApprovalRequest $request, public Actor $reviewer) {}
}
