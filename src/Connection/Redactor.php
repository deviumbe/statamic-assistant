<?php

namespace Devium\Assistant\Connection;

use Illuminate\Support\Facades\Log;
use Throwable;

/** Takes secrets out of everything that is logged, shown or sent to an AI. */
class Redactor
{
    const PATTERN = '/\bsk-(?:ant|proj|svcacct|admin|or)-[A-Za-z0-9_-]{16,}|\bsk-[A-Za-z0-9]{32,}|\bxox[a-z]-[A-Za-z0-9-]{10,}|\bAIza[A-Za-z0-9_-]{30,}|\d{5,15}:[A-Za-z0-9_-]{30,}|\bBearer\s+[A-Za-z0-9._~+\/-]{12,}=*/';

    public static function clean(string $text): string
    {
        return preg_replace(self::PATTERN, '[hidden]', self::cleanKnown($text)) ?? '[hidden]';
    }

    /** Only the secrets of this site itself. Safe for content that may be saved again. */
    public static function cleanKnown(string $text): string
    {
        $known = [
            config('app.key'),
            config('devium-assistant.telegram.token'),
            config('devium-assistant.slack.token'),
            config('devium-assistant.slack.signing_secret'),
            ...(app()->bound(self::class.'.typed') ? app(self::class.'.typed') : []),
        ];
        $keys = app(Keychain::class);
        foreach (ChatApps::SECRETS as $secrets) {
            foreach ($secrets as $stored) {
                $known[] = $keys->get($stored);
            }
        }
        foreach (config('devium-assistant.providers') as $name => $provider) {
            $known[] = $provider['key'] ?? null;
            $known[] = $keys->get($name);
        }
        foreach (array_filter($known, fn ($k) => is_string($k) && strlen($k) >= 8) as $secret) {
            $text = str_replace([$secret, rawurlencode($secret), trim(json_encode($secret), '"')], '[hidden]', $text);
        }

        return $text;
    }

    /** Keys that were just typed in are not stored yet, but must stay out of the log as well. */
    public static function hide(#[\SensitiveParameter] array $secrets): void
    {
        app()->instance(self::class.'.typed', array_values($secrets));
    }

    /** Developer tools can store form input and request headers. Not while a key is in use. */
    public static function stopRecorders(): void
    {
        rescue(function () {
            foreach (['debugbar', 'Fruitcake\LaravelDebugbar\LaravelDebugbar', 'Barryvdh\Debugbar\LaravelDebugbar'] as $name) {
                if (app()->bound($name)) {
                    app($name)->disable();
                }
            }
            if (class_exists($telescope = 'Laravel\Telescope\Telescope')) {
                $telescope::stopRecording();
            }
        }, report: false);
    }

    public static function looksSecret(string $text): bool
    {
        return preg_match(self::PATTERN, $text) === 1;
    }

    public static function log(string $message): void
    {
        Log::warning('Devium Assistant: '.mb_substr(self::clean($message), 0, 1200));
    }

    /** No stack trace: its arguments and request details can hold keys. */
    public static function report(Throwable $e): void
    {
        Log::error('Devium Assistant: '.self::clean(get_class($e).': '.$e->getMessage()).' at '.$e->getFile().':'.$e->getLine());
    }
}
