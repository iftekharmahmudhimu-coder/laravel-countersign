<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Default requirement
    |--------------------------------------------------------------------------
    |
    | Used when a guarded tool has no policy, or when its policy cannot read an
    | argument it needs. Reviewers must pass this Gate ability. If you have not
    | defined it, nobody can approve, which is the safe default.
    |
    */

    'ability' => 'approve-agent-actions',

    /*
    |--------------------------------------------------------------------------
    | Deadlines, in minutes
    |--------------------------------------------------------------------------
    |
    | "expires_after" is how long reviewers have, unless a policy says otherwise.
    | "grant_lifetime" is how long a finished approval stays usable. An approval
    | nobody uses should not remain valid forever.
    |
    | After a rejection, an MCP client that repeats the identical call is told it
    | was rejected, instead of asking your reviewers again, for this long.
    |
    */

    'expires_after' => 24 * 60,

    'grant_lifetime' => 60,

    'rejection_cooldown' => 60,

    /*
    |--------------------------------------------------------------------------
    | Resuming agents
    |--------------------------------------------------------------------------
    |
    | Once every paused call in a turn has been decided, the agent's conversation
    | is continued in a queued job. Turn this off to handle the BatchSettled event
    | yourself.
    |
    */

    'resume' => [
        'enabled' => true,
        'connection' => env('COUNTERSIGN_QUEUE_CONNECTION'),
        'queue' => env('COUNTERSIGN_QUEUE'),
        'timeout' => 300,
    ],

    /*
    |--------------------------------------------------------------------------
    | Notifications
    |--------------------------------------------------------------------------
    |
    | Send every request to a shared mailbox (comma separated) or a Slack incoming
    | webhook. To notify individual reviewers, use Countersign::notifyUsing().
    | Notifications contain the summary but never the arguments.
    |
    */

    'notifications' => [
        'channels' => ['mail'],
        'mail' => env('COUNTERSIGN_MAIL_TO'),
        'slack' => env('COUNTERSIGN_SLACK_WEBHOOK'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Review pages
    |--------------------------------------------------------------------------
    |
    | Reviewers see the requests they can sign. People who pass the
    | "viewCountersign" Gate can also see the full history. Consider adding
    | "password.confirm" to the middleware for high-value approvals.
    |
    */

    'ui' => [
        'enabled' => true,
        'path' => 'countersign',
        'domain' => null,
        'middleware' => ['web', 'auth'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Storage and signing
    |--------------------------------------------------------------------------
    |
    | Ledger entries are signed with this key, or with your application key when it
    | is empty. A separate key means a leaked APP_KEY cannot be used to forge
    | approvals. Keep old keys in "previous_keys" after rotating so that existing
    | entries still verify. APP_PREVIOUS_KEYS is honoured automatically.
    |
    */

    'connection' => env('COUNTERSIGN_DB_CONNECTION'),

    'key' => env('COUNTERSIGN_KEY'),

    'previous_keys' => array_filter(explode(',', (string) env('COUNTERSIGN_PREVIOUS_KEYS', ''))),

    /*
    |--------------------------------------------------------------------------
    | Scheduling
    |--------------------------------------------------------------------------
    |
    | Runs countersign:sweep every minute to expire and escalate requests. Expiry
    | is also checked whenever a request is used, so a stopped scheduler can delay
    | notifications but can never let an expired approval through.
    |
    */

    'schedule' => true,

];
