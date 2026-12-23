<?php

declare(strict_types=1);

namespace Countersign\Tests\Fixtures;

use Countersign\Contracts\ApprovalPolicy;
use Countersign\ProposedAction;
use Countersign\Requirement;

final class RefundPolicy implements ApprovalPolicy
{
    public function requirement(ProposedAction $action): ?Requirement
    {
        $amount = $action->number('amount');

        if ($amount > 0 && $amount < 100) {
            return null;
        }

        $requirement = Requirement::signedBy('approve-refunds')
            ->summarize("Refund {$amount} for order {$action->string('order')}")
            ->because('Refunds of 100 or more need approval.');

        return $amount >= 50_000 ? $requirement->thenSignedBy('approve-large-refunds') : $requirement;
    }
}
