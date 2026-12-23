<?php

declare(strict_types=1);

namespace Countersign\Exceptions;

/**
 * A guarded action was about to run without a valid, unused approval for exactly these arguments.
 */
class ActionNotAuthorized extends CountersignException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct("This action was not performed: {$reason}");
    }
}
