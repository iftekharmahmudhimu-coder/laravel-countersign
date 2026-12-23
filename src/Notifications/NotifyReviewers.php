<?php

declare(strict_types=1);

namespace Countersign\Notifications;

use Countersign\Countersign;
use Countersign\Events\ApprovalEscalated;
use Countersign\Events\ApprovalRequested;
use Countersign\Events\StageCompleted;
use Countersign\Models\ApprovalRequest;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Notifications\AnonymousNotifiable;

/**
 * Tells the people who can sign next. A delivery problem never affects the request itself.
 */
final readonly class NotifyReviewers
{
    public function __construct(private Countersign $countersign, private Dispatcher $notifications) {}

    public function requested(ApprovalRequested $event): void
    {
        $this->notify($event->request, [$event->request->currentStage()->ability]);
    }

    public function stageCompleted(StageCompleted $event): void
    {
        $this->notify($event->request, $event->request->signingAbilities());
    }

    public function escalated(ApprovalEscalated $event): void
    {
        $this->notify($event->request, [(string) $event->request->escalate_to], escalated: true);
    }

    /**
     * @param  list<string>  $abilities
     */
    private function notify(ApprovalRequest $request, array $abilities, bool $escalated = false): void
    {
        rescue(function () use ($request, $abilities, $escalated): void {
            $this->notifications->send(
                [...$this->countersign->recipientsFor($request, $abilities), ...$this->sharedInboxes()],
                new ApprovalNeeded($request, $escalated),
            );
        });
    }

    /**
     * @return list<AnonymousNotifiable>
     */
    private function sharedInboxes(): array
    {
        $mail = array_values(array_filter(array_map(trim(...), explode(',', (string) config('countersign.notifications.mail')))));
        $slack = config('countersign.notifications.slack');

        return array_values(array_filter([
            $mail === [] ? null : (new AnonymousNotifiable)->route('mail', $mail),
            blank($slack) ? null : (new AnonymousNotifiable)->route(SlackWebhookChannel::class, $slack),
        ]));
    }
}
