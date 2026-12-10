<?php

namespace PwaPlugin\Listeners;

use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PwaPlugin\Jobs\SendPwaPush;
use PwaPlugin\Models\PwaPushSubscription;
use PwaPlugin\Services\PwaNotificationPreferences;
use PwaPlugin\Services\PwaPushService;
use PwaPlugin\Services\PwaSettingsRepository;

class SendPwaPushOnDatabaseNotification
{
    private PwaSettingsRepository $settings;

    private PwaPushService $push;

    public function __construct(PwaSettingsRepository $settings, PwaPushService $push)
    {
        $this->settings = $settings;
        $this->push = $push;
    }

    public function handle(NotificationSent $event): void
    {
        if (!in_array($event->channel, ['database', 'mail'], true)) {
            return;
        }

        if (!$this->settings->get('push_enabled', config('pwa-plugin.push_enabled', false))) {
            return;
        }

        if (
            $event->channel === 'database'
            && !$this->settings->get('push_send_on_database_notifications', config('pwa-plugin.push_send_on_database_notifications', true))
        ) {
            return;
        }

        if (
            $event->channel === 'mail'
            && !$this->settings->get('push_send_on_mail_notifications', config('pwa-plugin.push_send_on_mail_notifications', false))
        ) {
            return;
        }

        $notifiable = $event->notifiable;
        if (!$notifiable || !method_exists($notifiable, 'getMorphClass')) {
            return;
        }

        $vapid = [
            'subject' => $this->settings->get('vapid_subject', config('pwa-plugin.vapid_subject', '')),
            'publicKey' => $this->settings->get('vapid_public_key', config('pwa-plugin.vapid_public_key', '')),
            'privateKey' => $this->settings->get('vapid_private_key', config('pwa-plugin.vapid_private_key', '')),
        ];

        if (!$this->push->canSend() || !$vapid['publicKey'] || !$vapid['privateKey'] || !$vapid['subject']) {
            return;
        }

        if (!Schema::hasTable('pwa_push_subscriptions')) {
            return;
        }

        $payload = $this->buildPayload($event);
        if (!$payload) {
            return;
        }

        $channel = $payload['channel'] ?? $this->guessChannelFromNotification($event);
        if (!PwaNotificationPreferences::shouldDeliver($notifiable, $channel)) {
            return;
        }

        $subscriptions = PwaPushSubscription::query()
            ->where('notifiable_type', $notifiable->getMorphClass())
            ->where('notifiable_id', $notifiable->getKey())
            ->get();

        $queued = 0;
        foreach ($subscriptions as $subscription) {
            SendPwaPush::dispatch((int) $subscription->getKey(), $payload)
                ->afterCommit();
            $queued++;
        }

        if ($queued > 0) {
            PwaNotificationPreferences::markDelivered($notifiable, $channel);
        }
    }

    private function guessChannelFromNotification(NotificationSent $event): string
    {
        $notificationClass = $event->notification::class;

        if (str_contains($notificationClass, 'Account')) {
            return 'account';
        }

        if (str_contains($notificationClass, 'Server') || str_contains($notificationClass, 'AddedToServer') || str_contains($notificationClass, 'RemovedFromServer')) {
            return 'server';
        }

        if (str_contains($notificationClass, 'Backup')) {
            return 'backup';
        }

        if (str_contains($notificationClass, 'Mail')) {
            return 'mail';
        }

        return 'other';
    }

    private function buildPayload(NotificationSent $event): ?array
    {
        if (method_exists($event->notification, 'toPwaPush')) {
            $custom = $event->notification->toPwaPush($event->notifiable);
            if (is_array($custom)) {
                return $this->normalizePayload($custom, $event->notifiable, $this->guessChannelFromNotification($event));
            }
        }

        $data = [];

        if (is_array($event->notification)) {
            $data = $event->notification;
        } elseif (method_exists($event->notification, 'toArray')) {
            $data = (array) $event->notification->toArray($event->notifiable);
        }

        if (!empty($data)) {
            return $this->normalizePayload($data, $event->notifiable, $this->guessChannelFromNotification($event));
        }

        if ($event->channel === 'mail' && method_exists($event->notification, 'toMail')) {
            $mail = $event->notification->toMail($event->notifiable);
            if ($mail instanceof MailMessage) {
                return $this->normalizePayload($this->payloadFromMailMessage($mail), $event->notifiable, $this->guessChannelFromNotification($event));
            }
        }

        return null;
    }

    private function payloadFromMailMessage(MailMessage $mail): array
    {
        $greeting = $mail->greeting;
        $introLines = $mail->introLines ?? [];
        $outroLines = $mail->outroLines ?? [];
        $subject = $mail->subject;

        $title = $subject ?: ($greeting ?: config('app.name', 'Pelican'));
        $body = '';

        if (!empty($introLines)) {
            $body = implode(' ', $introLines);
        } elseif (!empty($outroLines)) {
            $body = implode(' ', $outroLines);
        } elseif ($greeting) {
            $body = $greeting;
        }

        $payload = [
            'title' => $title,
            'body' => $body,
            'url' => $mail->actionUrl ?: url('/'),
        ];

        if ($mail->actionText && $mail->actionUrl) {
            $payload['actions'] = [
                [
                    'action' => 'open',
                    'title' => $mail->actionText,
                ],
            ];
        }

        return $payload;
    }

    private function normalizePayload(array $data, mixed $notifiable = null, string $fallbackChannel = 'other'): array
    {
        $defaultTitle = config('app.name', 'Pelican');
        $defaultBody = trans('pwa-plugin::pwa-plugin.messages.new_notification');

        $title = $data['title'] ?? $data['subject'] ?? $defaultTitle;
        $body = $data['body'] ?? $data['message'] ?? $defaultBody;
        $url = $data['url'] ?? $data['action_url'] ?? url('/');
        $channel = $data['channel'] ?? $data['category'] ?? $fallbackChannel;

        $icon = $this->assetOrUrl($this->settings->get('default_notification_icon', config('pwa-plugin.default_notification_icon', '/pelican.svg')));
        $badge = $this->assetOrUrl($this->settings->get('default_notification_badge', config('pwa-plugin.default_notification_badge', '/pelican.svg')));

        return [
            'title' => $title,
            'body' => $body,
            'icon' => $data['icon'] ?? $icon,
            'badge' => $data['badge'] ?? $badge,
            'url' => $url,
            'tag' => $data['tag'] ?? null,
            'channel' => PwaNotificationPreferences::normalizeChannel((string) $channel),
            'requireInteraction' => $data['require_interaction'] ?? false,
            'actions' => $data['actions'] ?? [],
        ];
    }

    private function assetOrUrl(string $value): string
    {
        if ($value === '') {
            return asset('pelican.svg');
        }

        if (str_starts_with($value, 'http://') || str_starts_with($value, 'https://')) {
            return $value;
        }

        if (!str_starts_with($value, '/') && Storage::disk('public')->exists($value)) {
            return Storage::disk('public')->url($value);
        }

        return asset(ltrim($value, '/'));
    }

}
