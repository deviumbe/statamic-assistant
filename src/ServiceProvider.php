<?php

namespace Devium\Assistant;

use Devium\Assistant\Connection\ChatApps;
use Devium\Assistant\Connection\Connection;
use Devium\Assistant\Connection\Keychain;
use Statamic\Facades\Addon;
use Statamic\Facades\CP\Nav;
use Statamic\Facades\Permission;
use Statamic\Facades\User;
use Statamic\Providers\AddonServiceProvider;
use Statamic\Statamic;

class ServiceProvider extends AddonServiceProvider
{
    const PERMISSION = 'use devium assistant';

    protected $scripts = [__DIR__.'/../resources/js/assistant.js'];

    protected $stylesheets = [__DIR__.'/../resources/css/assistant.css'];

    protected $commands = [Commands\ConnectTelegram::class];

    public function register()
    {
        parent::register();

        $this->app->bind(Keychain::class);
        $this->app->bind(Connection::class);
        $this->app->bind(ChatApps::class);
    }

    public function bootAddon()
    {
        Permission::extend(fn () => Permission::register(self::PERMISSION)
            ->label(__('devium-assistant::messages.permission'))
            ->description(__('devium-assistant::messages.permission_help')));

        Nav::extend(fn ($nav) => $nav->create(__('devium-assistant::messages.title'))
            ->section('Content')
            ->route('devium-assistant.page')
            ->icon('ai-chat-spark')
            ->can(self::PERMISSION));

        // Texts and the address only. Whether a key exists is fetched by super users alone, the key itself by nobody.
        Statamic::provideToScript(['deviumAssistantConnection' => fn () => User::current() ? [
            'url' => User::current()->isSuper() ? cp_route('devium-assistant.connection.show') : null,
            'text' => __('devium-assistant::messages.connection.ui', [], app()->getLocale()),
        ] : null]);

        Statamic::provideToScript(['deviumAssistantChatApps' => fn () => User::current() ? [
            'url' => User::current()->isSuper() ? cp_route('devium-assistant.chat-apps.show') : null,
            'text' => __('devium-assistant::messages.chat_apps.ui', [], app()->getLocale()),
        ] : null]);

        Statamic::provideToScript(['deviumAssistant' => fn () => User::current()?->can(self::PERMISSION) ? [
            'url' => cp_route('devium-assistant.page'),
            'pdfMaxMb' => config('devium-assistant.pdf_max_mb'),
            'text' => __('devium-assistant::messages.ui', [], app()->getLocale()),
        ] : null]);
    }

    public static function settings(): array
    {
        return Addon::get('deviumbe/statamic-assistant')?->settings()->raw() ?? []; // raw: template code in these texts is never run
    }
}
