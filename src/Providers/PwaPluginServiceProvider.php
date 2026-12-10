<?php

namespace PwaPlugin\Providers;

use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use PwaPlugin\Listeners\SendPwaPushOnDatabaseNotification;

class PwaPluginServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Event::listen(NotificationSent::class, SendPwaPushOnDatabaseNotification::class);

        $this->restartQueueWorkersAfterPluginUpdate();
    }

    private function restartQueueWorkersAfterPluginUpdate(): void
    {
        // This runs on HTTP requests, so it can signal workers that were already
        // running when a plugin install or update replaced the files on disk.
        if ($this->app->runningInConsole()) {
            return;
        }

        $manifestPath = plugin_path('pwa-plugin', 'plugin.json');
        if (!is_file($manifestPath)) {
            return;
        }

        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        $version = $manifest['version'] ?? null;
        if (!is_string($version) || $version === '') {
            return;
        }

        $cacheKey = 'pwa-plugin.queue-worker-version';

        try {
            if (Cache::get($cacheKey) === $version) {
                return;
            }

            Artisan::call('queue:restart');
            Cache::forever($cacheKey, $version);
            Log::info('PWA plugin version changed; requested a queue worker restart.', [
                'version' => $version,
            ]);
        } catch (\Throwable $exception) {
            Log::warning('PWA plugin could not request a queue worker restart after an update.', [
                'version' => $version,
                'exception' => $exception::class,
            ]);
        }
    }
}
