<?php

namespace PwaPlugin\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use PwaPlugin\Models\PwaPushSubscription;
use PwaPlugin\Services\PwaPushService;
use PwaPlugin\Services\PwaSettingsRepository;
use RuntimeException;

class SendPwaPush implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 4;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 180];

    /** @param array<string, mixed> $payload */
    public function __construct(
        private readonly int $subscriptionId,
        private readonly array $payload,
    ) {}

    public function handle(PwaPushService $push, PwaSettingsRepository $settings): void
    {
        if (!$push->canSend()) {
            Log::error('Queued PWA push could not run because the Web Push library is unavailable.', [
                'subscription_id' => $this->subscriptionId,
            ]);

            return;
        }

        if (!Schema::hasTable('pwa_push_subscriptions')) {
            Log::error('Queued PWA push could not run because the subscriptions table is missing.', [
                'subscription_id' => $this->subscriptionId,
            ]);

            return;
        }

        $subscription = PwaPushSubscription::query()->find($this->subscriptionId);
        if (!$subscription) {
            Log::notice('Queued PWA push was skipped because its subscription no longer exists.', [
                'subscription_id' => $this->subscriptionId,
            ]);

            return;
        }

        $vapid = [
            'subject' => $settings->get('vapid_subject', config('pwa-plugin.vapid_subject', '')),
            'publicKey' => $settings->get('vapid_public_key', config('pwa-plugin.vapid_public_key', '')),
            'privateKey' => $settings->get('vapid_private_key', config('pwa-plugin.vapid_private_key', '')),
        ];

        if (!$vapid['publicKey'] || !$vapid['privateKey'] || !$vapid['subject']) {
            Log::error('Queued PWA push could not run because VAPID settings are incomplete.', [
                'subscription_id' => $this->subscriptionId,
            ]);

            return;
        }

        if (!$push->sendToSubscription($subscription, $this->payload, $vapid)
            && PwaPushSubscription::query()->whereKey($this->subscriptionId)->exists()) {
            throw new RuntimeException('PWA push delivery failed; retrying queued job.');
        }
    }
}
