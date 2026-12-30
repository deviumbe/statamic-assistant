<?php

namespace Devium\Assistant\Channels;

use Devium\Assistant\Ai\AiProblem;
use Devium\Assistant\Assistant;
use Devium\Assistant\Connection\Redactor;
use Devium\Assistant\Content\ContentProblem;
use Devium\Assistant\Refused;
use Devium\Assistant\ServiceProvider;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Statamic\Facades\User;

/** Handles one message from a chat app. Runs after the app has been answered. */
class Conversation
{
    public function __construct(private Channel $channel, private Links $links)
    {
    }

    public function handle(Message $message): void
    {
        Redactor::stopRecorders(); // the Telegram token is part of the address

        try {
            $link = $this->links->find($this->channel->name(), $message->sender);
            $link ? $this->continue($message, $link) : $this->introduce($message);
        } catch (Refused|AiProblem|ContentProblem $e) {
            // Keep the buttons when the conversation is only busy, so the person can try again.
            $busy = $e->getMessage() === __('devium-assistant::messages.errors.running');
            $message->button && ! $busy ? $this->channel->closeButtons($message, $e->getMessage()) : $this->channel->send($message->chat, $e->getMessage());
        } catch (\Throwable $e) {
            Redactor::report($e);
            rescue(fn () => $this->channel->send($message->chat, __('devium-assistant::messages.errors.unexpected')), report: false);
        }
    }

    private function say(Message $message, string $key, array $replace = []): void
    {
        $this->channel->send($message->chat, __("devium-assistant::messages.channels.{$key}", $replace));
    }

    private function introduce(Message $message): void
    {
        $code = strtoupper($message->text);
        if (! preg_match('/^[A-Z0-9]{10}$/', $code)) {
            $this->say($message, 'not_linked');

            return;
        }

        $key = "devium-assistant:{$this->channel->name()}:{$message->sender}";
        if (RateLimiter::tooManyAttempts($key, 10)) {
            $this->say($message, 'too_many');

            return;
        }
        RateLimiter::hit($key, 3600);

        $user = ($id = $this->links->connect($this->channel->name(), $message->sender, $code)) ? User::find($id) : null;
        $user ? $this->say($message, 'linked', ['name' => $user->name()]) : $this->say($message, 'bad_code');
    }

    private function continue(Message $message, array $link): void
    {
        $user = User::find($link['user']);

        // Rights are checked again for every message.
        if (! $user || ! $user->can(ServiceProvider::PERMISSION)) {
            $this->links->forget($this->channel->name(), $message->sender);
            $this->say($message, 'no_access');

            return;
        }

        Auth::guard(config('statamic.users.guards.cp', 'web'))->setUser($user);
        app()->setLocale(str_replace('-', '_', $user->getPreference('locale') ?? config('app.locale')));
        $assistant = new Assistant($user);

        if ($message->button) {
            $this->decide($message, $assistant);

            return;
        }

        $word = mb_strtolower(trim($message->text, " /!."));
        if (! $message->file && in_array($word, ['stop', 'unlink'])) {
            $this->links->forget($this->channel->name(), $message->sender);
            $this->say($message, 'unlinked');

            return;
        }
        if (! $message->file && in_array($word, ['nieuw', 'new', 'reset'])) {
            $this->links->conversation($this->channel->name(), $message->sender, null);
            $this->say($message, 'new');

            return;
        }

        $pdf = null;
        if ($message->file) {
            $max = $assistant->config['pdf_max_mb'];
            if ($message->file['type'] !== 'application/pdf') {
                $this->say($message, 'only_pdf');

                return;
            }
            $pdf = $message->file['size'] <= $max * 1048576 ? $this->channel->download($message->file, $max * 1048576) : null;
            if ($pdf === null || ! str_starts_with($pdf, '%PDF')) {
                throw new Refused(__('devium-assistant::messages.errors.pdf', ['mb' => $max]));
            }
        } elseif ($message->text === '') {
            return;
        }

        $this->channel->working($message->chat);
        [$id, $answer] = $assistant->accept(mb_substr($message->text, 0, 50000), $message->file['name'] ?? null, $pdf, null, $link['conversation']);
        $this->links->conversation($this->channel->name(), $message->sender, $id);

        $text = '';
        $changes = [];
        $last = time();
        try {
            $answer(function (string $type, $value) use (&$text, &$changes, &$last, $message) {
                if ($type === 'text') {
                    $text .= $value;
                } elseif ($type === 'change') {
                    $changes[] = $value;
                }
                if (time() - $last > 4) {
                    $last = time();
                    $this->channel->working($message->chat);
                }
            });
        } finally {
            if (trim($text) !== '') {
                $this->channel->send($message->chat, trim($text));
            }
            foreach ($changes as $change) {
                $this->show($message->chat, $change);
            }
        }
    }

    private function show(string $chat, array $change): void
    {
        $t = fn ($key) => __("devium-assistant::messages.ui.{$key}");
        $open = $change['status'] === 'open';
        $short = fn ($text) => mb_strimwidth((string) ($text ?? $t('empty')), 0, 400, '…');

        $lines = ["**{$change['title']}** — ".$t('mode.'.$change['mode']), $change['summary']];
        if ($change['mode'] !== 'created') {
            foreach (array_slice($change['diff'], 0, 5) as $row) {
                $kind = $row['kind'] ?? null;
                $lines[] = "\n".$row['label'].($kind ? ' · '.$t("kind.{$kind}") : '');
                if (! $kind || $kind === 'removed') {
                    $lines[] = $t('old').': '.$short($row['old']);
                }
                if (! $kind || in_array($kind, ['added', 'moved'])) {
                    $lines[] = $t('new_text').': '.$short($row['new']);
                }
            }
            if (($more = count($change['diff']) - 5) > 0) {
                $lines[] = "\n".str_replace(':count', $more, $t('more'));
            }
        }
        if ($open) {
            $lines[] = "\n".$t('apply').': '.lcfirst($t('apply_help'));
        }

        $buttons = match (true) {
            $open => [[$t('apply'), "apply:{$change['id']}"], [$t('dismiss'), "dismiss:{$change['id']}"]],
            $change['mode'] === 'created' => [],
            default => [[$t('undo'), "undo:{$change['id']}"]],
        };

        $this->channel->send($chat, implode("\n", $lines), $buttons, $open ? null : $change['edit_url']);
    }

    private function decide(Message $message, Assistant $assistant): void
    {
        [$action, $changeId] = explode(':', $message->button, 2) + [1 => ''];
        $conversation = $assistant->store->conversationOf($changeId);
        if (! in_array($action, ['apply', 'undo', 'dismiss']) || ! $conversation) {
            throw new Refused(__('devium-assistant::messages.errors.unexpected'), 404);
        }

        $change = $assistant->decide($conversation, $changeId, $action);
        $this->channel->closeButtons($message, __("devium-assistant::messages.ui.state.{$change['status']}"));
    }
}
