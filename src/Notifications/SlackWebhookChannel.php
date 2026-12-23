<?php

declare(strict_types=1);

namespace Countersign\Notifications;

use Illuminate\Http\Client\Factory;
use Illuminate\Notifications\Notification;

/**
 * Posts to a Slack incoming webhook without needing another package.
 */
final readonly class SlackWebhookChannel
{
    public function __construct(private Factory $http) {}

    public function send(object $notifiable, Notification $notification): void
    {
        $url = method_exists($notifiable, 'routeNotificationFor') ? $notifiable->routeNotificationFor(self::class, $notification) : null;

        if (is_string($url) && $url !== '' && method_exists($notification, 'toSlackWebhook')) {
            $this->http->timeout(10)->post($url, $notification->toSlackWebhook($notifiable))->throw();
        }
    }
}
