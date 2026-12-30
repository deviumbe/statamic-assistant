<?php

namespace Devium\Assistant\Connection;

use Devium\Assistant\Ai\AiClient;
use Devium\Assistant\Ai\AiProblem;
use Devium\Assistant\Ai\AnthropicClient;
use Devium\Assistant\Ai\SdkClient;
use SensitiveParameter;

/** Which AI is used. What is in .env always wins from what was chosen in the control panel. */
class Connection
{
    public function __construct(private Keychain $keys)
    {
    }

    /** @return array<string, array> without any key */
    public function providers(): array
    {
        return collect(config('devium-assistant.providers'))
            ->filter(fn ($p, $name) => ! ($p['env_only'] ?? false) || $name === config('devium-assistant.provider'))
            ->map(fn ($p) => collect($p)->except(['key', 'url', 'request'])->all())
            ->all();
    }

    public function provider(): string
    {
        $provider = config('devium-assistant.provider') ?: $this->keys->choice('provider') ?: 'anthropic';

        return isset($this->providers()[$provider]) ? $provider : 'anthropic';
    }

    public function providerIsFixed(): bool
    {
        return (bool) config('devium-assistant.provider');
    }

    public function model(?string $provider = null): string
    {
        $provider ??= $this->provider();
        $fixed = $provider === $this->provider() ? config('devium-assistant.model') : null;

        return (string) ($fixed ?: $this->keys->choice("model-{$provider}") ?: config("devium-assistant.providers.{$provider}.model"));
    }

    public function keyIsFixed(string $provider): bool
    {
        return (bool) config("devium-assistant.providers.{$provider}.key");
    }

    public function hasKey(string $provider): bool
    {
        return $this->keyIsFixed($provider) || $this->keys->has($provider);
    }

    private function key(string $provider): ?string
    {
        return config("devium-assistant.providers.{$provider}.key") ?: $this->keys->get($provider);
    }

    public function client(?string $provider = null, ?string $model = null, #[SensitiveParameter] ?string $key = null): AiClient
    {
        Redactor::stopRecorders();

        $provider ??= $this->provider();
        $model = $model ?: $this->model($provider);
        $key = $key ?: $this->key($provider);
        $config = config("devium-assistant.providers.{$provider}");

        if (! $key && ! ($config['env_only'] ?? false)) {
            throw new AiProblem(__('devium-assistant::messages.errors.no_key'));
        }

        $options = ['url' => $config['url'] ?? null, 'request' => $config['request'] ?? null, 'max_tokens' => config('devium-assistant.max_tokens'), 'effort' => config('devium-assistant.effort')];

        return $provider === 'anthropic'
            ? new AnthropicClient((string) $key, $model, $options)
            : new SdkClient($config['driver'], (string) $key, $model, $options);
    }
}
