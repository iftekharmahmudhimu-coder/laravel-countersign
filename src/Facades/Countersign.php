<?php

declare(strict_types=1);

namespace Countersign\Facades;

use Countersign\Countersign as Manager;
use Illuminate\Support\Facades\Facade;

/**
 * @method static \Countersign\Ai\GuardedTool tool(\Laravel\Ai\Contracts\Tool|\Laravel\Mcp\Server\Tool $tool, \Countersign\Contracts\ApprovalPolicy|\Closure|string|null $policy = null)
 * @method static \Countersign\Mcp\GuardedTool mcp(\Laravel\Mcp\Server\Tool $tool, \Countersign\Contracts\ApprovalPolicy|\Closure|string|null $policy = null)
 * @method static \Countersign\Models\ApprovalRequest approve(\Countersign\Models\ApprovalRequest $request, \Illuminate\Contracts\Auth\Authenticatable $reviewer, ?string $note = null)
 * @method static \Countersign\Models\ApprovalRequest reject(\Countersign\Models\ApprovalRequest $request, \Illuminate\Contracts\Auth\Authenticatable $reviewer, string $reason)
 * @method static \Countersign\Models\ApprovalRequest cancel(\Countersign\Models\ApprovalRequest $request, string $reason, ?\Illuminate\Contracts\Auth\Authenticatable $by = null)
 * @method static bool canSign(\Countersign\Models\ApprovalRequest $request, \Illuminate\Contracts\Auth\Authenticatable $reviewer)
 * @method static bool canReject(\Countersign\Models\ApprovalRequest $request, \Illuminate\Contracts\Auth\Authenticatable $reviewer)
 * @method static bool canView(\Countersign\Models\ApprovalRequest $request, \Illuminate\Contracts\Auth\Authenticatable $viewer)
 * @method static bool canAudit(\Illuminate\Contracts\Auth\Authenticatable $viewer)
 * @method static \Illuminate\Support\Collection<int, \Countersign\Models\ApprovalRequest> waitingFor(\Illuminate\Contracts\Auth\Authenticatable $reviewer, int $limit = 100)
 * @method static \Countersign\Countersign notifyUsing(\Closure $recipients)
 * @method static \Countersign\Countersign describePeopleUsing(\Closure $describer)
 * @method static string describe(?\Countersign\Support\Actor $actor)
 * @method static \Countersign\Countersign resolveAgentUsing(string $agent, \Closure $resolver)
 * @method static \Countersign\Ledger\Verification verifyLedger(?string $anchor = null)
 *
 * @see Manager
 */
final class Countersign extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return Manager::class;
    }
}
