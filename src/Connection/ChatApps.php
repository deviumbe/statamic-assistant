<?php

namespace Devium\Assistant\Connection;

use SensitiveParameter;

/** Keys of the chat apps. What is in .env always wins from what was entered in the control panel. */
class ChatApps
{
    /** The name in the config and the name in the keychain. */
    const SECRETS = [
        'telegram' => ['token' => 'telegram'],
        'slack' => ['token' => 'slack', 'signing_secret' => 'slack-signing'],
    ];

    const SLACK_SCOPES = ['chat:write', 'im:history', 'files:read'];

    public function __construct(private Keychain $keys)
    {
    }

    /** Settings for the channel, or null while it is not connected. */
    public function settings(string $app): ?array
    {
        $settings = config("devium-assistant.{$app}");

        foreach (self::SECRETS[$app] as $name => $stored) {
            if (! $settings[$name] = $settings[$name] ?: $this->keys->get($stored)) {
                return null;
            }
        }
        if ($app === 'telegram') {
            $settings['bot'] = $settings['bot'] ?: $this->keys->choice('telegram-bot');
        }

        return $settings;
    }

    public function isFixed(string $app): bool
    {
        return collect(self::SECRETS[$app])->keys()->every(fn ($name) => (bool) config("devium-assistant.{$app}.{$name}"));
    }

    public function store(string $app, #[SensitiveParameter] array $secrets, array $notes = []): void
    {
        foreach (self::SECRETS[$app] as $name => $stored) {
            $this->keys->put($stored, $secrets[$name]);
        }
        foreach ($notes as $name => $value) {
            $this->keys->note($name, $value);
        }
    }

    public function forget(string $app): void
    {
        foreach (self::SECRETS[$app] as $stored) {
            $this->keys->forget($stored);
        }
        $this->keys->note("{$app}-bot", null);
        $this->keys->note("{$app}-team", null);
    }

    public function name(string $app): ?string
    {
        return $app === 'telegram'
            ? (config('devium-assistant.telegram.bot') ?: $this->keys->choice('telegram-bot'))
            : $this->keys->choice('slack-team');
    }

    /** The address the chat app calls. */
    public function webhook(string $app): string
    {
        $base = config('devium-assistant.public_url');

        return $base
            ? rtrim($base, '/').route('statamic.devium-assistant.webhook', $app, false)
            : route('statamic.devium-assistant.webhook', $app);
    }

    public function isPublic(string $app): bool
    {
        return str_starts_with($this->webhook($app), 'https://');
    }

    /** Opens Slack with a new app that has every setting filled in. */
    public function slackLink(): string
    {
        $url = $this->webhook('slack');
        $name = mb_substr(trim(config('app.name').' Assistant'), 0, 35);

        $manifest = [
            'display_information' => ['name' => $name, 'description' => 'Ask for changes to the website and approve them.'],
            'features' => [
                'app_home' => ['home_tab_enabled' => false, 'messages_tab_enabled' => true, 'messages_tab_read_only_enabled' => false],
                'bot_user' => ['display_name' => $name, 'always_online' => true],
            ],
            'oauth_config' => ['scopes' => ['bot' => self::SLACK_SCOPES]],
            'settings' => [
                'event_subscriptions' => ['request_url' => $url, 'bot_events' => ['message.im']],
                'interactivity' => ['is_enabled' => true, 'request_url' => $url],
                'org_deploy_enabled' => false,
                'socket_mode_enabled' => false,
            ],
        ];

        return 'https://api.slack.com/apps?new_app=1&manifest_json='.rawurlencode(json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
