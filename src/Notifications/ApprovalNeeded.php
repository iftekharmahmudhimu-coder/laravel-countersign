<?php

declare(strict_types=1);

namespace Countersign\Notifications;

use Countersign\Models\ApprovalRequest;
use Countersign\Support\VisibleText;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * Links to the review page. It never approves by link, because mail scanners open links on their own.
 */
class ApprovalNeeded extends Notification implements ShouldQueue
{
    use Queueable;
    use SerializesModels;

    public function __construct(public readonly ApprovalRequest $request, public readonly bool $escalated = false) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return $notifiable instanceof AnonymousNotifiable
            ? array_keys($notifiable->routes)
            : array_values((array) config('countersign.notifications.channels', ['mail']));
    }

    /**
     * Skip the message if the request was decided while it was queued.
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return $this->request->fresh()?->isPending() ?? false;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject(($this->escalated ? 'Overdue approval: ' : 'Approval needed: ').Str::limit($this->line($this->headline()), 120))
            ->greeting($this->escalated ? 'This approval is overdue' : 'An AI agent needs your approval')
            ->line(VisibleText::markdown($this->headline()));

        if ($this->request->reason !== null) {
            $mail->line(VisibleText::markdown($this->request->reason));
        }

        if ($this->request->expires_at !== null) {
            $mail->line('It expires '.$this->request->expires_at->toDayDateTimeString().' ('.$this->request->expires_at->tzName.').');
        }

        return $this->url() === null ? $mail : $mail->action('Review the request', $this->url());
    }

    /**
     * @return array<string, mixed>
     */
    public function toSlackWebhook(object $notifiable): array
    {
        $escape = fn (string $text): string => str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $this->line($text));

        $lines = array_filter([
            '*'.($this->escalated ? 'Overdue approval' : 'Approval needed').'*',
            $escape($this->headline()),
            $this->request->reason === null ? null : $escape($this->request->reason),
            $this->url() === null ? null : '<'.$this->url().'|Review the request>',
        ]);

        return ['text' => implode("\n", $lines)];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'approval_request_id' => $this->request->id,
            'summary' => $this->headline(),
            'reason' => $this->request->reason,
            'escalated' => $this->escalated,
            'url' => $this->url(),
        ];
    }

    private function headline(): string
    {
        return $this->request->summary ?? "Run the \"{$this->request->tool}\" tool";
    }

    private function line(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', VisibleText::of($text)));
    }

    private function url(): ?string
    {
        return Route::has('countersign.show') ? route('countersign.show', $this->request->id) : null;
    }
}
