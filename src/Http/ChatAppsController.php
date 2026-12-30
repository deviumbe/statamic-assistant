<?php

namespace Devium\Assistant\Http;

use Devium\Assistant\Channels\Links;
use Devium\Assistant\Channels\Slack;
use Devium\Assistant\Channels\Telegram;
use Devium\Assistant\Connection\ChatApps;
use Devium\Assistant\Connection\Redactor;
use Devium\Assistant\Refused;
use Illuminate\Http\Request;
use Statamic\Facades\User;
use Statamic\Http\Controllers\CP\CpController;

/** Only for super users. Keys can go in, never out. */
class ChatAppsController extends CpController
{
    public function __construct(Request $request, private ChatApps $apps)
    {
        parent::__construct($request);
    }

    private function guard(string $app = 'telegram'): void
    {
        Redactor::stopRecorders();
        abort_unless(User::current()?->isSuper(), 403);
        abort_unless(isset(ChatApps::SECRETS[$app]), 404);
    }

    private function state(): array
    {
        return ['apps' => collect(['telegram', 'slack'])->map(fn ($app) => [
            'app' => $app,
            'status' => $this->apps->settings($app) ? ($this->apps->isFixed($app) ? 'env' : 'saved') : 'none',
            'name' => $this->apps->name($app),
            'public' => $this->apps->isPublic($app),
            'create' => $app === 'slack' && $this->apps->isPublic('slack') ? $this->apps->slackLink() : null,
        ])->all()];
    }

    public function show()
    {
        $this->guard();

        return $this->state();
    }

    public function update(Request $request, string $app)
    {
        $this->guard($app);

        $rules = $app === 'telegram'
            ? ['token' => ['nullable', 'string', 'regex:/^\d{5,15}:[A-Za-z0-9_-]{30,60}$/']]
            : ['token' => ['nullable', 'string', 'regex:/^xoxb-[A-Za-z0-9-]{10,200}$/'], 'signing_secret' => ['nullable', 'string', 'regex:/^[A-Za-z0-9]{16,100}$/']];
        $given = $request->validate($rules, [
            'token.*' => __("devium-assistant::messages.chat_apps.{$app}_token_format"),
            'signing_secret.*' => __('devium-assistant::messages.chat_apps.slack_secret_format'),
        ]);
        Redactor::hide(array_filter($given));
        foreach (array_keys($rules) as $name) {
            $request->request->remove($name);
            $request->json()->remove($name);
        }

        try {
            if (! $this->apps->isPublic($app)) {
                throw new Refused(__('devium-assistant::messages.chat_apps.not_public'));
            }
            $message = $this->connect($app, array_filter($given));
        } catch (Refused $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            Redactor::report($e);

            return response()->json(['message' => __('devium-assistant::messages.chat_apps.unreachable')], 422);
        }

        return ['message' => $message, 'state' => $this->state()];
    }

    /** Checks the keys with the app itself, so wrong ones are never stored. */
    private function connect(string $app, #[\SensitiveParameter] array $given): string
    {
        $fixed = $this->apps->isFixed($app);
        $settings = array_merge(config("devium-assistant.{$app}"), $this->apps->settings($app) ?? [], $fixed ? [] : $given);

        foreach (array_keys(ChatApps::SECRETS[$app]) as $name) {
            if (empty($settings[$name])) {
                throw new Refused(__('devium-assistant::messages.chat_apps.incomplete'));
            }
        }

        if ($app === 'telegram') {
            $bot = (new Telegram($settings))->register($this->apps->webhook('telegram'));
            $notes = ['telegram-bot' => $bot];
            $message = __('devium-assistant::messages.chat_apps.telegram_ok', ['bot' => $bot]);
        } else {
            $team = (new Slack($settings))->check(ChatApps::SLACK_SCOPES);
            $notes = ['slack-team' => $team];
            $message = __('devium-assistant::messages.chat_apps.slack_ok', ['team' => $team]);
        }

        if (! $fixed) {
            $this->apps->store($app, $settings, $notes);
        }

        return $message;
    }

    public function destroy(string $app)
    {
        $this->guard($app);

        if ($app === 'telegram' && ! $this->apps->isFixed($app) && $settings = $this->apps->settings($app)) {
            // Telegram stops delivering. If it cannot be reached, the key still goes.
            rescue(fn () => (new Telegram($settings))->call('deleteWebhook', []), report: false);
        }
        $this->apps->forget($app);
        (new Links)->forgetChannel($app);

        return $this->state();
    }
}
