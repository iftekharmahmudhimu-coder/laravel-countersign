<?php

declare(strict_types=1);

namespace Countersign\Events;

use Countersign\Models\ApprovalRequest;
use Illuminate\Support\Collection;

/**
 * Every request raised in the same agent turn has now been decided.
 */
final readonly class BatchSettled
{
    /**
     * @param  Collection<int, ApprovalRequest>  $requests
     */
    public function __construct(public Collection $requests) {}
}
