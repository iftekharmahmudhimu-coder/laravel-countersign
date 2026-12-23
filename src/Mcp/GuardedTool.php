<?php

declare(strict_types=1);

namespace Countersign\Mcp;

use Closure;
use Countersign\Contracts\ApprovalPolicy;
use Countersign\Enums\Status;
use Countersign\Ledger\Signer;
use Countersign\Lifecycle;
use Countersign\Models\ApprovalRequest;
use Countersign\Policies;
use Countersign\ProposedAction;
use Countersign\Requirement;
use Countersign\Support\Actor;
use Countersign\Support\Canonical;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

/**
 * Wraps an MCP server tool so that it cannot run without the approvals its policy asks for.
 *
 * MCP has no way to pause a call. The first call opens a request and says so; once people have signed,
 * the client repeats the same call and it runs, once.
 *
 * @phpstan-import-type PolicyLike from Policies
 */
final class GuardedTool extends Tool
{
    /**
     * @param  PolicyLike  $policy
     */
    public function __construct(
        private readonly Tool $tool,
        private readonly ApprovalPolicy|Closure|string|null $policy,
        private readonly Policies $policies,
        private readonly Lifecycle $lifecycle,
        private readonly Signer $signer,
        private readonly Container $container,
    ) {}

    public function name(): string
    {
        return $this->tool->name();
    }

    public function title(): string
    {
        return $this->tool->title();
    }

    public function description(): string
    {
        return $this->tool->description();
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return $this->tool->schema($schema);
    }

    /**
     * @return array<string, mixed>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return $this->tool->outputSchema($schema);
    }

    /**
     * @return array<string, mixed>
     */
    public function annotations(): array
    {
        return $this->tool->annotations();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function meta(): ?array
    {
        return $this->tool->meta();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->tool->toArray();
    }

    public function eligibleForRegistration(): bool
    {
        return $this->tool->eligibleForRegistration();
    }

    public function handle(Request $request): mixed
    {
        $action = new ProposedAction($this->name(), $request->toArray(), $this->tool::class);
        $requester = Actor::from($request->user());
        $fingerprints = $this->fingerprints($action, $requester);

        $existing = $this->existingRequest($fingerprints);

        if ($existing?->status === Status::Approved) {
            return $this->lifecycle->execute($existing, $action, $this->run(...), $this->isFailure(...));
        }

        if ($existing?->status === Status::Rejected) {
            return $this->notPerformed("A reviewer rejected it. Reason: {$existing->outcomeReason()} Do not try again unless the user asks you to.");
        }

        if ($existing === null) {
            $requirement = $this->policies->evaluate($this->policy, $action);

            if ($requirement === null) {
                return $this->run();
            }

            $existing = $this->open($action, $requirement, $fingerprints[0], $requester);
        }

        return $this->notPerformed(implode(' ', array_filter([
            'It needs approval from a person first.',
            $existing->reason,
            "The request has been sent to the reviewers (reference {$existing->id}).",
            'Tell the user it is waiting for approval. Once it is approved, call this tool again with exactly the same arguments to perform it.',
        ])));
    }

    private function run(): mixed
    {
        return $this->container->call([$this->tool, 'handle']); // @phpstan-ignore argument.type
    }

    private function open(ProposedAction $action, Requirement $requirement, string $fingerprint, ?Actor $requester): ApprovalRequest
    {
        return $this->lifecycle->open($action, $requirement, $fingerprint, $requester, [
            'batch_id' => (string) Str::uuid7(),
            'source' => 'mcp',
        ]);
    }

    /**
     * Find the open request for this exact call, or a rejection recent enough that reviewers should not be asked again.
     *
     * @param  non-empty-list<string>  $fingerprints
     */
    private function existingRequest(array $fingerprints): ?ApprovalRequest
    {
        $open = ApprovalRequest::query()->whereIn('open_fingerprint', $fingerprints)->first();

        if ($open !== null && $this->lifecycle->expireIfOverdue($open)->status->isOpen()) {
            return $open;
        }

        $latest = ApprovalRequest::query()->whereIn('fingerprint', $fingerprints)->orderByDesc('id')->first();

        return $latest?->status === Status::Rejected
            && $latest->decided_at?->addMinutes((int) config('countersign.rejection_cooldown', 60))->isFuture()
                ? $latest
                : null;
    }

    /**
     * Identify the same call from the same person, so that nobody can use someone else's approval.
     *
     * @return non-empty-list<string>
     */
    private function fingerprints(ProposedAction $action, ?Actor $requester): array
    {
        return $this->signer->candidates('mcp:'.Canonical::json([
            $requester?->type, $requester?->id, Signer::actionPayload($action),
        ]));
    }

    /**
     * Sent as a tool error so that no client or model can mistake it for the action having succeeded.
     */
    private function notPerformed(string $explanation): Response
    {
        return Response::error("This action has NOT been performed. {$explanation}");
    }

    private function isFailure(mixed $result): bool
    {
        return match (true) {
            $result instanceof Response => $result->isError(),
            $result instanceof ResponseFactory => $result->responses()->contains(fn (Response $response): bool => $response->isError()),
            is_array($result) => collect($result)->contains($this->isFailure(...)),
            default => false,
        };
    }
}
