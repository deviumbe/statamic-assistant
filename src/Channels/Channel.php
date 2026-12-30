<?php

namespace Devium\Assistant\Channels;

use Illuminate\Http\Request;

abstract class Channel
{
    public function __construct(#[\SensitiveParameter] protected array $config)
    {
    }

    public function __debugInfo(): array
    {
        return ['channel' => $this->name()];
    }

    /** @return array<string, Channel> */
    public static function enabled(): array
    {
        return array_filter([
            'telegram' => config('devium-assistant.telegram.token') ? new Telegram(config('devium-assistant.telegram')) : null,
            'slack' => config('devium-assistant.slack.token') && config('devium-assistant.slack.signing_secret') ? new Slack(config('devium-assistant.slack')) : null,
        ]);
    }

    abstract public function name(): string;

    abstract public function label(): string;

    /** Proof that the request really comes from the chat app. */
    abstract public function verify(Request $request): bool;

    /** A direct answer the app needs while setting up. */
    public function handshake(Request $request): ?array
    {
        return null;
    }

    /** Null for everything that is not a private message from a person. */
    abstract public function read(Request $request): ?Message;

    /** @param array<int, array{0: string, 1: string}> $buttons text and value */
    abstract public function send(string $chat, string $text, array $buttons = [], ?string $url = null): void;

    abstract public function closeButtons(Message $message, string $text): void;

    abstract public function download(array $file, int $maxBytes): ?string;

    public function working(string $chat): void
    {
    }

    public function linkUrl(string $code): ?string
    {
        return null;
    }

    public function help(string $code): string
    {
        return __("devium-assistant::messages.channels.{$this->name()}_help", ['code' => $code]);
    }
}
