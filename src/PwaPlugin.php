<?php

declare(strict_types=1);

namespace PwaPlugin;

use App\Contracts\Plugins\HasPluginSettings;
use App\Enums\TabPosition;
use App\Filament\Pages\Auth\EditProfile;
use App\Traits\EnvironmentWriterTrait;
use Filament\Contracts\Plugin as PluginContract;
use Filament\Notifications\Notification;
use Filament\Panel;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use PwaPlugin\Filament\Pages\PwaBroadcast;
use PwaPlugin\Filament\Pages\PwaSettings;
use PwaPlugin\Services\PwaActions;
use PwaPlugin\Services\PwaSettingsRepository;

class PwaPlugin implements HasPluginSettings, PluginContract
{
    use EnvironmentWriterTrait;

    public function getId(): string
    {
        return 'pwa-plugin';
    }

    public function register(Panel $panel): void
    {
        $this->registerHeadHook($panel);

        if ($panel->getId() === 'admin') {
            $panel->pages([
                PwaBroadcast::class,
            ]);
        }
    }

    public function boot(Panel $panel): void
    {
        $this->registerProfileCustomizationTab();
    }

    public function getSettingsForm(): array
    {
        return PwaSettings::getPluginSettingsForm();
    }

    public function getSettingsFormData(): array
    {
        return PwaSettings::loadPluginSettings(app(PwaSettingsRepository::class));
    }

    public function saveSettings(array $data): void
    {
        $invalidPngFields = PwaSettings::validatePngFields($data);

        if ($invalidPngFields !== []) {
            Notification::make()
                ->title(trans('pwa-plugin::pwa-plugin.errors.png_required'))
                ->body(implode(', ', $invalidPngFields))
                ->warning()
                ->send();
        }

        $this->writeToEnvironment(PwaSettings::toEnvironmentVariables($data));

        Notification::make()
            ->title(trans('pwa-plugin::pwa-plugin.notifications.saved'))
            ->success()
            ->send();
    }

    private function registerHeadHook(Panel $panel): void
    {
        $panel->renderHook(
            'panels::head.end',
            fn (): HtmlString => $this->getPwaHeadHtml(),
        );
    }

    private function getPwaHeadHtml(): HtmlString
    {
        $settings = app(PwaSettingsRepository::class);
        $settings->ensureVapidKeys();
        $appName = config('app.name', 'Pelican Panel');

        $themeColor = $settings->get('theme_color', config('pwa-plugin.theme_color', '#0ea5e9'));

        $appleDefault = $this->assetOrUrl($settings->get('apple_touch_icon', config('pwa-plugin.apple_touch_icon', '/pelican.svg')));
        $apple152 = $this->assetOrUrl($settings->get('apple_touch_icon_152', config('pwa-plugin.apple_touch_icon_152', $appleDefault)));
        $apple167 = $this->assetOrUrl($settings->get('apple_touch_icon_167', config('pwa-plugin.apple_touch_icon_167', $appleDefault)));
        $apple180 = $this->assetOrUrl($settings->get('apple_touch_icon_180', config('pwa-plugin.apple_touch_icon_180', $appleDefault)));

        $appNameEsc = e($appName);
        $themeColorEsc = e($themeColor);
        $appleDefaultEsc = e($appleDefault);
        $apple152Esc = e($apple152);
        $apple167Esc = e($apple167);
        $apple180Esc = e($apple180);

        $vapidPublicKey = json_encode($settings->get('vapid_public_key', config('pwa-plugin.vapid_public_key')));
        $pushEnabled = json_encode($settings->get('push_enabled', config('pwa-plugin.push_enabled', false)));

        $langUpdateAvailable = json_encode(trans('pwa-plugin::pwa-plugin.messages.update_available'));
        $langInstallAlready = json_encode(trans('pwa-plugin::pwa-plugin.errors.install_already'));
        $deviceStrings = json_encode([
            'loading' => trans('pwa-plugin::pwa-plugin.devices.loading'),
            'empty' => trans('pwa-plugin::pwa-plugin.devices.empty'),
            'lastActivity' => trans('pwa-plugin::pwa-plugin.devices.last_activity', ['time' => ':time']),
            'neverActive' => trans('pwa-plugin::pwa-plugin.devices.never_active'),
            'current' => trans('pwa-plugin::pwa-plugin.devices.current'),
            'installedPwa' => trans('pwa-plugin::pwa-plugin.devices.installed_pwa'),
            'browser' => trans('pwa-plugin::pwa-plugin.devices.browser'),
            'rename' => trans('pwa-plugin::pwa-plugin.devices.rename'),
            'remove' => trans('pwa-plugin::pwa-plugin.devices.remove'),
            'renamePrompt' => trans('pwa-plugin::pwa-plugin.devices.rename_prompt'),
            'removeConfirm' => trans('pwa-plugin::pwa-plugin.devices.remove_confirm'),
            'loadFailed' => trans('pwa-plugin::pwa-plugin.devices.load_failed'),
        ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);

        $html = <<<HTML
        <meta name="application-name" content="{$appNameEsc}">
        <meta name="apple-mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
        <meta name="apple-mobile-web-app-title" content="{$appNameEsc}">
        <meta name="mobile-web-app-capable" content="yes">
        <meta name="theme-color" content="{$themeColorEsc}">

        <link rel="manifest" href="/manifest.json">
        <link rel="apple-touch-icon" href="{$appleDefaultEsc}">
        <link rel="apple-touch-icon" sizes="152x152" href="{$apple152Esc}">
        <link rel="apple-touch-icon" sizes="180x180" href="{$apple180Esc}">
        <link rel="apple-touch-icon" sizes="167x167" href="{$apple167Esc}">

        <script>
        window.pwaConfig = {
            vapidPublicKey: {$vapidPublicKey},
            pushEnabled: {$pushEnabled},
            routes: {
                subscribe: "/pwa/subscribe",
                unsubscribe: "/pwa/unsubscribe",
                test: "/pwa/test",
                sync: "/pwa/sync",
                devices: "/pwa/devices",
            },
            deviceStrings: {$deviceStrings},
            lang: {
                updateAvailable: {$langUpdateAvailable},
                installAlready: {$langInstallAlready}
            }
        };

        function pwaCsrfToken() {
            const tokenElement = document.querySelector('meta[name="csrf-token"]');
            return tokenElement ? (tokenElement.getAttribute('content') || '') : '';
        }

        function pwaDeviceElement(tag, text, className) {
            const element = document.createElement(tag);
            element.textContent = text;
            if (className) element.className = className;
            return element;
        }

        async function pwaCurrentEndpointHash() {
            try {
                if (!('serviceWorker' in navigator) || !window.crypto?.subtle) return '';
                const registration = await navigator.serviceWorker.getRegistration();
                if (!registration) return '';
                const subscription = await registration.pushManager.getSubscription();
                if (!subscription) return '';
                const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(subscription.endpoint));
                return Array.from(new Uint8Array(digest), byte => byte.toString(16).padStart(2, '0')).join('');
            } catch (_e) {
                return '';
            }
        }

        let pwaDeviceListElement = null;
        let pwaDeviceLoadSequence = 0;

        window.pwaLoadDevices = async function() {
            const list = document.getElementById('pwa-device-management');
            const sequence = ++pwaDeviceLoadSequence;
            if (!list || !window.pwaConfig?.routes?.devices) return;
            pwaDeviceListElement = list;
            const strings = window.pwaConfig.deviceStrings;
            list.replaceChildren(pwaDeviceElement('p', strings.loading));

            try {
                const endpointHash = await pwaCurrentEndpointHash();
                const response = await fetch(window.pwaConfig.routes.devices + (endpointHash ? '?endpoint_hash=' + encodeURIComponent(endpointHash) : ''), {
                    headers: { 'Accept': 'application/json' },
                    credentials: 'same-origin',
                });
                if (!response.ok) throw new Error('Request failed');
                const result = await response.json();
                if (sequence !== pwaDeviceLoadSequence || !list.isConnected || document.getElementById('pwa-device-management') !== list) return;
                list.replaceChildren();
                if (!result.devices?.length) {
                    list.append(pwaDeviceElement('p', strings.empty));
                    return;
                }

                for (const device of result.devices) {
                    const card = pwaDeviceElement('div', null, 'flex flex-wrap items-center justify-between gap-3 rounded-lg border border-gray-200 p-3 dark:border-gray-700');
                    const details = pwaDeviceElement('div', null, 'min-w-0');
                    const title = pwaDeviceElement('div', device.name, 'font-medium');
                    if (device.client_type) title.append(' · ' + (device.client_type === 'installed_pwa' ? strings.installedPwa : strings.browser));
                    if (device.current) title.append(' · ' + strings.current);
                    const activity = device.last_activity
                        ? strings.lastActivity.replace(':time', new Date(device.last_activity).toLocaleString())
                        : strings.neverActive;
                    details.append(title, pwaDeviceElement('div', activity, 'text-sm text-gray-500'));

                    const actions = pwaDeviceElement('div', null, 'flex gap-2');
                    const rename = pwaDeviceElement('button', strings.rename, 'fi-btn fi-btn-size-sm');
                    rename.type = 'button';
                    rename.addEventListener('click', async () => {
                        const name = window.prompt(strings.renamePrompt, device.name);
                        if (name === null || !name.trim()) return;
                        const update = await fetch(window.pwaConfig.routes.devices + '/' + encodeURIComponent(device.id), {
                            method: 'PATCH',
                            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': pwaCsrfToken(), 'Accept': 'application/json' },
                            body: JSON.stringify({ name: name.trim() }),
                        });
                        if (!update.ok) {
                            window.alert((await update.json().catch(() => ({}))).message || strings.loadFailed);
                            return;
                        }
                        window.pwaLoadDevices();
                    });

                    const remove = pwaDeviceElement('button', strings.remove, 'fi-btn fi-btn-size-sm fi-color-danger');
                    remove.type = 'button';
                    remove.addEventListener('click', async () => {
                        if (!window.confirm(strings.removeConfirm)) return;
                        const deletion = await fetch(window.pwaConfig.routes.devices + '/' + encodeURIComponent(device.id), {
                            method: 'DELETE',
                            headers: { 'X-CSRF-TOKEN': pwaCsrfToken(), 'Accept': 'application/json' },
                        });
                        if (!deletion.ok) {
                            window.alert((await deletion.json().catch(() => ({}))).message || strings.loadFailed);
                            return;
                        }
                        if (device.current) {
                            const registration = await navigator.serviceWorker.ready;
                            const subscription = await registration.pushManager.getSubscription();
                            if (subscription) await subscription.unsubscribe();
                        }
                        window.pwaLoadDevices();
                    });
                    actions.append(rename, remove);
                    card.append(details, actions);
                    list.append(card);
                }
            } catch (_e) {
                if (sequence === pwaDeviceLoadSequence && list.isConnected && document.getElementById('pwa-device-management') === list) {
                    list.replaceChildren(pwaDeviceElement('p', strings.loadFailed));
                }
            }
        };

        function pwaRefreshDeviceList(force = false) {
            const list = document.getElementById('pwa-device-management');
            if (list !== pwaDeviceListElement) {
                pwaDeviceListElement = list;
                if (list) window.pwaLoadDevices();
                return;
            }

            if (force && list) window.pwaLoadDevices();
        }

        const pwaDeviceListObserver = new MutationObserver(() => pwaRefreshDeviceList());
        pwaDeviceListObserver.observe(document.documentElement, { childList: true, subtree: true });
        pwaRefreshDeviceList();
        document.addEventListener('livewire:navigated', () => pwaRefreshDeviceList(true));

        window.pwaRequestNotifications = function() {
            if (!('Notification' in window)) return Promise.resolve('unsupported');
            return Notification.requestPermission();
        };

        function pwaUrlBase64ToUint8Array(base64String) {
            const padding = '='.repeat((4 - (base64String.length % 4)) % 4);
            const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
            const rawData = window.atob(base64);
            const outputArray = new Uint8Array(rawData.length);
            for (let i = 0; i < rawData.length; ++i) outputArray[i] = rawData.charCodeAt(i);
            return outputArray;
        }

        function pwaNormalizeApplicationServerKey(key) {
            if (!key) return null;
            if (key instanceof ArrayBuffer) return new Uint8Array(key);
            if (ArrayBuffer.isView(key)) return new Uint8Array(key.buffer, key.byteOffset, key.byteLength);
            return null;
        }

        function pwaUint8ArrayEquals(a, b) {
            if (!a || !b) return false;
            if (a.length !== b.length) return false;
            for (let i = 0; i < a.length; i += 1) {
                if (a[i] !== b[i]) return false;
            }
            return true;
        }

        window.pwaRegisterPush = async function() {
            if (!window.pwaConfig || !window.pwaConfig.pushEnabled || !window.pwaConfig.vapidPublicKey) return null;
            const subscription = await window.pwaSubscribePush(window.pwaConfig.vapidPublicKey);
            if (!subscription) return null;

            const response = await fetch(window.pwaConfig.routes.subscribe, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': pwaCsrfToken() },
                body: JSON.stringify(pwaSubscriptionPayload(subscription)),
            });
            return response.ok ? subscription : null;
        };

        window.pwaUnregisterPush = async function() {
            const reg = await navigator.serviceWorker.ready;
            const sub = await reg.pushManager.getSubscription();
            if (!sub) return false;
            await sub.unsubscribe();
            await fetch(window.pwaConfig.routes.unsubscribe, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': pwaCsrfToken() },
                body: JSON.stringify({ endpoint: sub.endpoint }),
            });
            return true;
        };

        window.pwaSendTestPush = () => {
            return fetch(window.pwaConfig.routes.test, {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': pwaCsrfToken() }
            });
        };

        function pwaSubscriptionPayload(subscription) {
            const standalone = window.matchMedia?.('(display-mode: standalone)').matches || window.navigator.standalone === true;
            return {
                ...subscription.toJSON(),
                client_type: standalone ? 'installed_pwa' : 'browser',
            };
        }

        function pwaShouldRefreshSubscription() {
            try {
                const key = 'pwa_last_subscribe_refresh_at';
                const previous = Number(window.localStorage.getItem(key) || '0');
                const now = Date.now();
                const sixHours = 6 * 60 * 60 * 1000;

                return !previous || (now - previous) > sixHours;
            } catch (_e) {
                return true;
            }
        }

        function pwaMarkSubscriptionRefreshed() {
            try {
                window.localStorage.setItem('pwa_last_subscribe_refresh_at', String(Date.now()));
            } catch (_e) {
                // Ignore storage errors.
            }
        }

        window.pwaEnsurePushRegistration = async function(force = false) {
            if (!window.pwaConfig || !window.pwaConfig.pushEnabled || !window.pwaConfig.vapidPublicKey) return null;
            if (!('serviceWorker' in navigator) || !('PushManager' in window)) return null;
            if (!force && !pwaShouldRefreshSubscription()) return null;

            try {
                const reg = await navigator.serviceWorker.ready;
                const targetKey = pwaUrlBase64ToUint8Array(window.pwaConfig.vapidPublicKey);
                let subscription = await reg.pushManager.getSubscription();

                // If the active subscription was created with a different VAPID key,
                // recreate it so server-side sends keep working after updates/key changes.
                if (subscription && subscription.options && subscription.options.applicationServerKey) {
                    const currentKey = pwaNormalizeApplicationServerKey(subscription.options.applicationServerKey);
                    if (currentKey && !pwaUint8ArrayEquals(currentKey, targetKey)) {
                        await subscription.unsubscribe();
                        subscription = null;
                    }
                }

                // Don't prompt users unexpectedly. Only subscribe if permission is already granted.
                if (!subscription && Notification.permission === 'granted') {
                    subscription = await reg.pushManager.subscribe({
                        userVisibleOnly: true,
                        applicationServerKey: targetKey
                    });
                }

                if (!subscription) return null;

                const response = await fetch(window.pwaConfig.routes.subscribe, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': pwaCsrfToken() },
                    body: JSON.stringify(pwaSubscriptionPayload(subscription)),
                });

                if (response.ok) {
                    pwaMarkSubscriptionRefreshed();
                    return subscription;
                }
            } catch (_e) {
                // Ignore and retry on later lifecycle events.
            }

            return null;
        };

        async function pwaRegisterSync(registration) {
            if (!registration) return;

            if ('sync' in registration) {
                try {
                    await registration.sync.register('sync-notifications');
                } catch (_e) {
                    // Ignore unsupported/blocked one-off background sync.
                }
            }

            if ('periodicSync' in registration && 'permissions' in navigator) {
                try {
                    const status = await navigator.permissions.query({ name: 'periodic-background-sync' });
                    if (status.state === 'granted') {
                        await registration.periodicSync.register('sync-notifications', {
                            minInterval: 15 * 60 * 1000,
                        });
                    }
                } catch (_e) {
                    // Ignore unsupported/blocked periodic sync.
                }
            }
        }

        function pwaTriggerSync(registration) {
            if (!registration || !registration.active) return;

            registration.active.postMessage({
                type: 'PWA_SYNC_NOTIFICATIONS'
            });
        }

        if ('serviceWorker' in navigator) {
            window.addEventListener('load', () => {
                navigator.serviceWorker.register('/service-worker.js').then(reg => {
                    pwaRegisterSync(reg);
                    if (navigator.onLine) pwaTriggerSync(reg);
                    window.pwaEnsurePushRegistration(false);

                    reg.addEventListener('updatefound', () => {
                        const newWorker = reg.installing;
                        newWorker.addEventListener('statechange', () => {
                            if (newWorker.state === 'installed' && navigator.serviceWorker.controller) {
                                // Silent update: let the new service worker activate in the background.
                                window.pwaEnsurePushRegistration(true);
                            }
                        });
                    });
                });
            });

            navigator.serviceWorker.ready.then(reg => {
                pwaRegisterSync(reg);
                window.pwaEnsurePushRegistration(false);
            });

            window.addEventListener('online', async () => {
                const reg = await navigator.serviceWorker.ready;
                await pwaRegisterSync(reg);
                pwaTriggerSync(reg);
                window.pwaEnsurePushRegistration(true);
            });
        }

        window.addEventListener('load', () => {
            window.pwaEnsurePushRegistration(false);
        });

        // Filament/Livewire often navigates without full page reload.
        document.addEventListener('livewire:navigated', () => {
            window.pwaEnsurePushRegistration(false);
        });

        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'visible') {
                window.pwaEnsurePushRegistration(false);
            }
        });


        let deferredPrompt;
        window.addEventListener('beforeinstallprompt', e => {
            e.preventDefault();
            deferredPrompt = e;
            window.pwaCanInstall = true;
        });

        window.addEventListener('appinstalled', () => {
            deferredPrompt = null;
            window.pwaCanInstall = false;
        });

        window.triggerPwaInstall = () => {
            const mediaQuery = typeof window.matchMedia === 'function' ? window.matchMedia('(display-mode: standalone)') : null;
            const isStandalone = (mediaQuery && mediaQuery.matches) || navigator.standalone;
            if (isStandalone) {
                const installAlready = window.pwaConfig && window.pwaConfig.lang ? window.pwaConfig.lang.installAlready : null;
                if (installAlready) {
                    alert(installAlready);
                }
                return true;
            }
            if (deferredPrompt) {
                deferredPrompt.prompt();
                deferredPrompt.userChoice.then(() => { deferredPrompt = null; });
                return true;
            }
            return false;
        };

        window.pwaSubscribePush = async function(publicKey) {
            if (!('serviceWorker' in navigator) || !('PushManager' in window)) return null;
            const reg = await navigator.serviceWorker.ready;
            const permission = await window.pwaRequestNotifications();
            if (permission !== 'granted') return null;
            return await reg.pushManager.subscribe({
                userVisibleOnly: true,
                applicationServerKey: pwaUrlBase64ToUint8Array(publicKey)
            });
        };
        </script>
HTML;

        return new HtmlString($html);
    }

    private function registerProfileCustomizationTab(): void
    {
        if (!class_exists(EditProfile::class)) {
            return;
        }

        if (!enum_exists(TabPosition::class) || !class_exists(Tab::class) || !class_exists(Section::class)) {
            return;
        }

        EditProfile::registerCustomTabs(
            TabPosition::After,
            Tab::make('pwa')
                ->label(fn (): string => trans('pwa-plugin::pwa-plugin.profile.tab_label'))
                ->icon('heroicon-o-device-phone-mobile')
                ->schema([
                    Section::make(fn (): string => trans('pwa-plugin::pwa-plugin.profile.section_heading'))
                        ->description(fn (): string => trans('pwa-plugin::pwa-plugin.profile.section_description'))
                        ->schema([
                            PwaActions::make(),
                        ]),
                ]),
        );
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
