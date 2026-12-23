<?php

declare(strict_types=1);

namespace Countersign;

use Closure;
use Countersign\Contracts\ApprovalPolicy;
use Countersign\Exceptions\UnreadableArgument;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

/**
 * Evaluates policies, falling back to the default requirement whenever a policy cannot decide.
 *
 * @phpstan-type PolicyLike ApprovalPolicy|(Closure(ProposedAction): ?Requirement)|class-string<ApprovalPolicy>|null
 */
final readonly class Policies
{
    public function __construct(private Container $container) {}

    /**
     * @param  PolicyLike  $policy
     */
    public function evaluate(ApprovalPolicy|Closure|string|null $policy, ProposedAction $action): ?Requirement
    {
        if ($policy === null) {
            return $this->default();
        }

        if (is_string($policy)) {
            $policy = $this->container->make($policy);

            if (! $policy instanceof ApprovalPolicy) {
                throw new InvalidArgumentException('An approval policy must implement '.ApprovalPolicy::class.'.');
            }
        }

        try {
            return $policy instanceof ApprovalPolicy ? $policy->requirement($action) : $policy($action);
        } catch (UnreadableArgument $exception) {
            return $this->default()->because($exception->getMessage().' A person needs to check this action.');
        }
    }

    public function default(): Requirement
    {
        return Requirement::signedBy((string) config('countersign.ability', 'approve-agent-actions'));
    }
}
