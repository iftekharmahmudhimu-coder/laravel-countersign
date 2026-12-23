<?php

declare(strict_types=1);

namespace Countersign;

use Closure;
use Countersign\Ai\AgentFactory;
use Countersign\Ai\GuardedTool as GuardedAiTool;
use Countersign\Contracts\ApprovalPolicy;
use Countersign\Enums\Status;
use Countersign\Exceptions\ReviewNotAllowed;
use Countersign\Ledger\Verification;
use Countersign\Ledger\Verifier;
use Countersign\Mcp\GuardedTool as GuardedMcpTool;
use Countersign\Models\ApprovalRequest;
use Countersign\Support\Actor;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Collection;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Tool as AiTool;
use Laravel\Ai\Tools\McpServerTool;
use Laravel\Mcp\Server\Tool as McpTool;

/**
 * The package's public API.
 *
 * @phpstan-import-type PolicyLike from Policies
 */
final class Countersign
{
    /** @var (Closure(ApprovalRequest, list<string>): iterable<mixed>)|null */
    private ?Closure $recipients = null;

    /** @var (Closure(Actor): ?string)|null */
    private ?Closure $describer = null;

    public function __construct(private readonly Container $container) {}

    /**
     * Guard a tool used by a Laravel AI agent. MCP server tools handed to an agent work too.
     *
     * @param  PolicyLike  $policy
     */
    public function tool(AiTool|McpTool $tool, ApprovalPolicy|Closure|string|null $policy = null): GuardedAiTool
    {
        return $this->container->make(GuardedAiTool::class, [
            'tool' => $tool instanceof McpTool ? new McpServerTool($tool) : $tool,
            'policy' => $policy,
            'toolClass' => $tool::class,
        ]);
    }

    /**
     * Guard a tool exposed by a Laravel MCP server.
     *
     * @param  PolicyLike  $policy
     */
    public function mcp(McpTool $tool, ApprovalPolicy|Closure|string|null $policy = null): GuardedMcpTool
    {
        return $this->container->make(GuardedMcpTool::class, ['tool' => $tool, 'policy' => $policy]);
    }

    /**
     * @throws ReviewNotAllowed
     */
    public function approve(ApprovalRequest $request, Authenticatable $reviewer, ?string $note = null): ApprovalRequest
    {
        return $this->lifecycle()->approve($request, $reviewer, $note);
    }

    /**
     * @throws ReviewNotAllowed
     */
    public function reject(ApprovalRequest $request, Authenticatable $reviewer, string $reason): ApprovalRequest
    {
        return $this->lifecycle()->reject($request, $reviewer, $reason);
    }

    /**
     * Withdraw a request or revoke an unused approval. Decide for yourself who may call this.
     */
    public function cancel(ApprovalRequest $request, string $reason, ?Authenticatable $by = null): ApprovalRequest
    {
        return $this->lifecycle()->cancel($request, $reason, $by);
    }

    public function canSign(ApprovalRequest $request, Authenticatable $reviewer): bool
    {
        return $this->lifecycle()->signingObjection($request, $reviewer) === null;
    }

    public function canReject(ApprovalRequest $request, Authenticatable $reviewer): bool
    {
        return $this->lifecycle()->reviewObjection($request, $reviewer) === null;
    }

    /**
     * The requests this person can sign right now, most urgent first.
     *
     * @return Collection<int, ApprovalRequest>
     */
    public function waitingFor(Authenticatable $reviewer, int $limit = 100): Collection
    {
        return ApprovalRequest::query()
            ->with('entries')
            ->where('status', Status::Pending)
            ->orderBy('expires_at')
            ->orderBy('id')
            ->lazy()
            ->filter(fn (ApprovalRequest $request): bool => $this->canSign($request, $reviewer))
            ->take($limit)
            ->collect()
            ->values();
    }

    /**
     * Whether this person may open the request's page.
     */
    public function canView(ApprovalRequest $request, Authenticatable $viewer): bool
    {
        $actor = Actor::from($viewer);

        return $this->canAudit($viewer)
            || $actor?->is($request->requester())
            || $request->entries->contains(fn ($entry): bool => $actor?->is($entry->actor()) ?? false)
            || $this->canReject($request, $viewer);
    }

    /**
     * Whether this person may see every request.
     */
    public function canAudit(Authenticatable $viewer): bool
    {
        return $this->container->make(Gate::class)->forUser($viewer)->allows('viewCountersign');
    }

    /**
     * Choose who is notified when a request needs signatures from holders of the given abilities.
     *
     * @param  Closure(ApprovalRequest, list<string>): iterable<mixed>  $recipients
     */
    public function notifyUsing(Closure $recipients): self
    {
        $this->recipients = $recipients;

        return $this;
    }

    /**
     * @param  list<string>  $abilities
     * @return Collection<int, object>
     */
    public function recipientsFor(ApprovalRequest $request, array $abilities): Collection
    {
        if ($this->recipients === null) {
            return new Collection;
        }

        $done = [$request->requester(), ...$request->signatures()->map->actor()->all()];

        // Do not ask people who cannot help: the requester, and anyone who has already signed...
        return Collection::make(($this->recipients)($request, $abilities))
            ->filter(fn (mixed $person): bool => is_object($person)
                && ! collect($done)->contains(fn (?Actor $actor): bool => $actor !== null && $actor->is(Actor::from($person))))
            ->values();
    }

    /**
     * Choose how people are named on the review pages. By default their name or email address is used.
     *
     * @param  Closure(Actor): ?string  $describer
     */
    public function describePeopleUsing(Closure $describer): self
    {
        $this->describer = $describer;

        return $this;
    }

    public function describe(?Actor $actor): string
    {
        if ($actor === null) {
            return 'System';
        }

        $name = $this->describer === null ? null : ($this->describer)($actor);

        if ($name === null) {
            $person = $actor->resolve();
            $name = $person?->getAttribute('name') ?? $person?->getAttribute('email');
        }

        return is_string($name) && $name !== '' ? $name : class_basename($actor->type).' #'.$actor->id;
    }

    /**
     * Rebuild an agent that needs constructor arguments, so that it can continue after approval.
     *
     * @param  class-string  $agent
     * @param  Closure(ApprovalRequest): Agent  $resolver
     */
    public function resolveAgentUsing(string $agent, Closure $resolver): self
    {
        $this->container->make(AgentFactory::class)->using($agent, $resolver);

        return $this;
    }

    public function verifyLedger(?string $anchor = null): Verification
    {
        return $this->container->make(Verifier::class)->verify($anchor);
    }

    private function lifecycle(): Lifecycle
    {
        return $this->container->make(Lifecycle::class);
    }
}
