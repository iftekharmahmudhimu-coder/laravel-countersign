# Countersign

**Human approval for AI agent actions in Laravel.**

When an AI agent tries something risky, such as a refund, a loan status change or a deletion, Countersign holds the action until the right people sign it. Then it runs once, with exactly the arguments they approved.

Works with [`laravel/ai`](https://laravel.com/docs/ai-sdk) agents and [`laravel/mcp`](https://laravel.com/docs/mcp) servers.

## Why not just use Laravel's tool approval?

Laravel's AI SDK can pause an agent and ask for a yes or no. Countersign builds on that and adds what an organization needs:

| | Laravel AI SDK | Countersign |
|---|---|---|
| Pause a tool call | Yes | Yes |
| Who may approve | Any code that resumes the agent | People who pass a Gate you name |
| Several approvers, in stages | | Yes |
| Requesters cannot approve themselves | | Yes, administrators included |
| Deadlines and escalation | | Yes |
| Tamper-evident audit log | | Yes |
| Review pages and notifications | | Yes |
| MCP server tools | | Yes |

The check happens **when the tool runs**, not only when the agent pauses. Calling `$agent->prompt(Decision::approveAll())` cannot run a guarded action that nobody signed.

## Installation

Requires PHP 8.3+ and Laravel 12.62+ or 13.15+, with `laravel/ai` 1.4+, `laravel/mcp` 1.0+, or both.

```bash
composer require iftekharmahmudhimu-coder/laravel-countersign
php artisan migrate
```

You also need a queue worker (to continue agents after a decision) and the Laravel scheduler (for deadlines and escalation).

## Quick start

**1. Say who must sign.**

```php
use Countersign\Contracts\ApprovalPolicy;
use Countersign\ProposedAction;
use Countersign\Requirement;

class RefundPolicy implements ApprovalPolicy
{
    public function requirement(ProposedAction $action): ?Requirement
    {
        $amount = $action->number('amount');

        // Small refunds run straight away. Check both ends: an agent can send a negative number.
        if ($amount > 0 && $amount < 1_000) {
            return null;
        }

        $requirement = Requirement::signedBy('approve-refunds')
            ->summarize("Refund {$amount} for order {$action->string('order')}")
            ->because('Refunds of 1,000 or more need approval.')
            ->expiresAfter(hours(8))
            ->escalateAfter(hours(2), to: 'approve-large-refunds');

        return $amount >= 50_000
            ? $requirement->thenSignedBy('approve-large-refunds')
            : $requirement;
    }
}
```

`hours()` comes from `Illuminate\Support`. You can also pass a number of minutes.

**2. Define the abilities** with ordinary Laravel Gates. Permission packages that register with the Gate work too.

```php
Gate::define('approve-refunds', fn (User $user) => $user->isFinance());
Gate::define('approve-large-refunds', fn (User $user) => $user->isDirector());
```

An ability you have not defined is held by nobody, so a typo blocks the action instead of letting it through.

**3. Guard the tool.**

```php
use Countersign\Facades\Countersign;

class SupportAgent implements Agent, Conversational, HasTools
{
    use Promptable, RemembersConversations;

    public function tools(): iterable
    {
        return [
            Countersign::tool(new RefundOrder, RefundPolicy::class),
        ];
    }
}
```

Now prompt the agent as usual, for example `SupportAgent::make()->forUser($user)->prompt(...)`. Reviewers see the request at `/countersign`. When they decide, the conversation continues in the background and the agent is told the outcome.

**4. Show the agent's reply** when it arrives:

```php
Event::listen(function (Countersign\Events\AgentResumed $event) {
    // $event->response->text, $event->requests
});
```

## MCP servers

```php
class ShopServer extends Server
{
    protected function boot(): void
    {
        $this->tools[] = Countersign::mcp(new RefundOrder, RefundPolicy::class);
    }
}
```

MCP cannot pause a call. The first call opens a request and returns an error saying the action was **not** performed. After approval, the client repeats the same call and it runs once.

An approval belongs to the person who asked for it. **Authenticate your MCP server**: callers without a user cannot be told apart, so they share approvals, and "requesters cannot approve themselves" has nobody to check.

## Policies

- Return `null` to let an action run, or a `Requirement` to hold it.
- A policy can also be a closure: `Countersign::tool($tool, fn (ProposedAction $action) => ...)`.
- With no policy, every call needs one person with the `approve-agent-actions` ability.
- `number()`, `string()` and `boolean()` are strict. PHP reads `"50,000"` as `50`, which would slip under a limit, so unclear values send the action to a person instead.
- Policies can run several times per call. Keep them free of side effects.

| Method | Effect |
|---|---|
| `signedBy($ability, $count = 1)` | Who signs first, and how many of them |
| `thenSignedBy($ability, $count = 1)` | Adds a stage that opens after the previous one |
| `summarize($text)` | One plain sentence for reviewers |
| `because($text)` | Why approval is needed. The agent sees this too |
| `expiresAfter($time)` | Deadline. The default is 24 hours |
| `escalateAfter($time, to: $ability)` | Lets other people sign too if it takes too long |
| `conceal('card', ...)` | Hides values from reviewers |

Nobody can sign twice, even across stages. One rejection ends the request.

## Notifications

Set `COUNTERSIGN_MAIL_TO` or `COUNTERSIGN_SLACK_WEBHOOK` for a shared inbox, or notify individuals:

```php
Countersign::notifyUsing(fn (ApprovalRequest $request, array $abilities) =>
    User::permission($abilities)->get()
);
```

People who cannot help, such as the requester and anyone who has already signed, are skipped. Messages link to the review page. They never include the arguments, and never approve by link, because mail scanners open links.

## Review pages

Pages live at `/countersign`, behind `web` and `auth`. For high-value approvals, add `password.confirm` to `countersign.ui.middleware`. To let auditors see the full history:

```php
Gate::define('viewCountersign', fn (User $user) => $user->isAuditor());
```

To build your own interface, set `countersign.ui.enabled` to `false` and use:

```php
Countersign::waitingFor($user);
Countersign::canSign($request, $user);
Countersign::approve($request, $user, note: 'Checked the photos.');
Countersign::reject($request, $user, reason: 'Outside the return window.');
Countersign::cancel($request, reason: 'No longer needed.', by: $user);
```

`approve()` and `reject()` check permissions themselves. `cancel()` does not, so check who may call it.

## The audit ledger

Every step is written to an append-only ledger. Each entry is signed with a key that is not in the database, and includes the previous entry's signature.

Before an action runs, Countersign works out from those signed entries whether it was really approved. It does not trust the request's status column. Someone who can edit the database but does not have the key cannot approve an action, lower its requirements or reuse an approval.

```bash
php artisan countersign:verify
```

This reports changed, missing or reordered entries, and prints an **anchor**. Store it outside the database, then pass it next time:

```bash
php artisan countersign:verify --anchor="1042:9f2c..."
```

### What it cannot protect against

- **Someone who has the signing key** can forge entries. Set `COUNTERSIGN_KEY` to a separate secret so that a leaked `APP_KEY` is not enough.
- **Restoring an old copy of the whole database** looks valid on its own. Only an anchor kept elsewhere reveals it.
- **Code in your own application** can call the underlying service directly. Countersign guards tools, not your codebase.

Do not delete rows from the ledger, because verification will report them as missing. Arguments and summaries are encrypted at rest. The ledger stores user IDs, reviewer notes and rejection reasons, but not arguments.

## Good to know

- **Approvals are single use.** If an approved action fails, trying again needs a new approval.
- **If a process dies mid-action**, the request stays "Running, outcome not recorded yet" and is never retried automatically, because nobody can know whether it took effect. Check it by hand.
- **Do not wrap agent runs in a database transaction.** A rollback would also erase the record that the action ran.
- **Tools run in a queue worker** after approval, where `auth()->user()` is empty. Use the conversation's participant instead.
- **Agents with constructor arguments** need a resolver: `Countersign::resolveAgentUsing(SalesAgent::class, fn ($request) => new SalesAgent(...))`.
- **Tools set with `withTools()`** are not restored when a conversation resumes. Declare guarded tools in `tools()`.
- **Sub-agents** used as tools cannot resume on their own. Guard the tool on the top-level agent.
- **If the user keeps chatting** instead of waiting, the paused action is dropped and its request is closed when someone decides it.
- **If a queue failure** stops an agent from continuing, run `php artisan countersign:resume {request}`. Actions that already ran will not run again.

## Events

`ApprovalRequested`, `ApprovalSigned`, `StageCompleted`, `ApprovalGranted`, `ApprovalRejected`, `ApprovalExpired`, `ApprovalEscalated`, `ApprovalCancelled`, `ActionExecuted`, `ActionFailed`, `ActionBlocked`, `BatchSettled`, `AgentResumed`, `AgentResumeFailed`.

Consider alerting on `ActionBlocked`: something tried to run a guarded action without approval.

## Testing

```bash
composer check
```

The race-condition tests need a real database: set `DB_CONNECTION` to `mysql` or `pgsql`.

## Security

Please report vulnerabilities privately. See [SECURITY.md](SECURITY.md).

## License

MIT. See [LICENSE](LICENSE).
