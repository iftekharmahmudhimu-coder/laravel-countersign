<?php

declare(strict_types=1);

namespace Countersign\Ai;

use Closure;
use Countersign\Contracts\ApprovalPolicy;
use Countersign\Exceptions\ActionNotAuthorized;
use Countersign\Lifecycle;
use Countersign\Models\ApprovalRequest;
use Countersign\Policies;
use Countersign\ProposedAction;
use Countersign\Requirement;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Ai\Approvals\Approval;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Ai\Tools\ToolNameResolver;
use LogicException;
use Stringable;

/**
 * Wraps a Laravel AI tool so that it cannot run without the approvals its policy asks for.
 *
 * The check happens in handle(), not only when the agent pauses. Application code that resumes the agent
 * with Decision::approveAll() therefore still cannot run a guarded action nobody signed.
 *
 * @phpstan-import-type PolicyLike from Policies
 */
final class GuardedTool implements Approvable, Tool
{
    private bool $alwaysRequired = false;

    private ?string $forcedReason = null;

    /**
     * @param  PolicyLike  $policy
     * @param  ?class-string  $toolClass
     */
    public function __construct(
        private readonly Tool $tool,
        private readonly ApprovalPolicy|Closure|string|null $policy,
        private readonly Policies $policies,
        private readonly Lifecycle $lifecycle,
        private readonly PausedCalls $pausedCalls,
        private readonly ?string $toolClass = null,
    ) {}

    public function name(): string
    {
        return ToolNameResolver::resolve($this->tool);
    }

    public function description(): Stringable|string
    {
        return $this->tool->description();
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return $this->tool->schema($schema);
    }

    public function requireApproval(?string $reason = null): static
    {
        $this->alwaysRequired = true;
        $this->forcedReason = $reason;

        return $this;
    }

    public function withoutApproval(): static
    {
        throw new LogicException('Approval for a guarded tool can only be waived by its policy.');
    }

    public function shouldRequestApproval(Request $request): ?Approval
    {
        $requirement = $this->requirement($request);

        if ($requirement === null) {
            return null;
        }

        if ($request->toolCallId() !== null) {
            $this->pausedCalls->remember($request->toolCallId(), $this->action($request), $requirement);
        }

        return Approval::required($requirement->reason);
    }

    public function handle(Request $request): Stringable|string
    {
        $action = $this->action($request);
        $approval = $this->approvalFor($request, $action);

        if ($approval !== null) {
            return $this->lifecycle->execute($approval, $action, fn (): Stringable|string => $this->tool->handle($request));
        }

        if ($this->requirement($request) !== null) {
            $reason = 'it needs approval, and none was requested.';

            rescue(fn () => $this->lifecycle->recordBlocked($action, $reason));

            throw new ActionNotAuthorized($reason);
        }

        return $this->tool->handle($request);
    }

    private function requirement(Request $request): ?Requirement
    {
        $requirement = $this->policies->evaluate($this->policy, $this->action($request));

        if ($requirement === null && ($this->alwaysRequired || $this->toolAsksForApproval($request))) {
            $requirement = $this->policies->default();
        }

        return $requirement !== null && $this->forcedReason !== null
            ? $requirement->because($this->forcedReason)
            : $requirement;
    }

    /**
     * A tool's own approval rule still applies when its policy does not ask for anything.
     */
    private function toolAsksForApproval(Request $request): bool
    {
        return $this->tool instanceof Approvable && $this->tool->shouldRequestApproval($request) !== null;
    }

    private function approvalFor(Request $request, ProposedAction $action): ?ApprovalRequest
    {
        return $request->toolCallId() === null ? null : ApprovalRequest::query()
            ->where('tool_call_id', $request->toolCallId())
            ->where('tool', $action->tool)
            ->where('tool_class', $action->toolClass)
            // Prefer a usable approval, in case a provider ever reuses a tool call ID...
            ->orderByRaw("case when status = 'approved' then 0 else 1 end")
            ->orderByDesc('id')
            ->first();
    }

    private function action(Request $request): ProposedAction
    {
        return new ProposedAction($this->name(), $request->toArray(), $this->toolClass ?? $this->tool::class);
    }
}
