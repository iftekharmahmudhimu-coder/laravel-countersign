<?php

declare(strict_types=1);

namespace Countersign\Ai;

use Closure;
use Countersign\Exceptions\CountersignException;
use Countersign\Models\ApprovalRequest;
use Illuminate\Contracts\Container\Container;
use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Contracts\Agent;

/**
 * Rebuilds an agent so that its conversation can continue in another process.
 */
final class AgentFactory
{
    /** @var array<class-string, Closure(ApprovalRequest): Agent> */
    private array $resolvers = [];

    public function __construct(private readonly Container $container) {}

    /**
     * @param  class-string  $agent
     * @param  Closure(ApprovalRequest): Agent  $resolver
     */
    public function using(string $agent, Closure $resolver): void
    {
        $this->resolvers[$agent] = $resolver;
    }

    public function make(ApprovalRequest $request): Agent
    {
        $class = (string) $request->agent;

        if (! is_subclass_of($class, Agent::class)) {
            throw new CountersignException("The agent [{$class}] no longer exists.");
        }

        $agent = isset($this->resolvers[$class]) ? $this->resolvers[$class]($request) : $this->container->make($class);

        if (! in_array(RemembersConversations::class, class_uses_recursive($agent), true)) {
            throw new CountersignException("The agent [{$class}] must use the RemembersConversations trait to be resumed.");
        }

        return $agent->continue((string) $request->conversation_id, as: $request->requester()?->resolve());
    }
}
