<?php

namespace Devium\Assistant;

use Devium\Assistant\Ai\Agent;
use Devium\Assistant\Ai\Prompt;
use Devium\Assistant\Connection\Connection;
use Devium\Assistant\Connection\Redactor;
use Devium\Assistant\Content\Editor;
use Devium\Assistant\Content\FieldMap;
use Devium\Assistant\Storage\Store;
use Devium\Assistant\Tools\Toolbox;

/** The assistant for one user, wherever the message comes from. */
class Assistant
{
    public array $config;

    public Store $store;

    public function __construct(private $user)
    {
        // Everything but the keys.
        $this->config = collect(config('devium-assistant'))->except(['providers', 'telegram', 'slack'])->all();
        $this->settings = ServiceProvider::settings();
        if (is_numeric($this->settings['daily_messages'] ?? null)) {
            $this->config['daily_messages'] = (int) $this->settings['daily_messages'];
        }
        $this->store = new Store((string) $user->id(), (int) $this->config['retention_days']);
    }

    private array $settings;

    public function editor(): Editor
    {
        $c = $this->config;

        return new Editor($this->user, new FieldMap($c['excluded_asset_containers'], $c['excluded_collections']), $c['excluded_collections'], $c['excluded_globals']);
    }

    /** Accepts a message and returns the conversation plus a function that lets the AI answer it. */
    public function accept(string $text, ?string $pdfName, ?string $pdf, ?string $path, ?string $conversationId): array
    {
        $store = $this->store;
        if (Redactor::looksSecret($text)) {
            throw new Refused(__('devium-assistant::messages.errors.secret'));
        }

        $limit = $this->config['daily_messages'];
        $userKey = 'user-'.$this->user->id();

        if ($limit > 0 && $store->usage($userKey) >= $limit) {
            throw new Refused(__('devium-assistant::messages.errors.daily_messages', ['count' => $limit]), 429);
        }
        if ($this->config['daily_tokens'] > 0 && $store->usage(Agent::TOTAL) >= $this->config['daily_tokens']) {
            throw new Refused(__('devium-assistant::messages.errors.daily_tokens'), 429);
        }

        $id = $store->find($conversationId)['id'] ?? null;
        $new = $id ? null : $store->start($text ?: (string) $pdfName);

        if (! $lock = $store->lock($id ?? $new['id'])) {
            throw new Refused(__('devium-assistant::messages.errors.running'), 409);
        }
        // Read again now that nobody else can write.
        $conversation = $new ?? $store->find($id);

        if (strlen(json_encode($conversation['messages'])) > 1500000) {
            throw new Refused(__('devium-assistant::messages.errors.conversation_full'));
        }

        $store->usage($userKey, 1);
        $editor = $this->editor();

        $content = [];
        if ($pdf !== null) {
            $pdfName = mb_substr((string) $pdfName, 0, 120);
            $content[] = ['type' => 'pdf', 'name' => $pdfName, 'file' => $store->savePdf($conversation['id'], $pdf)];
        }
        $content[] = ['type' => 'text', 'text' => Prompt::context($editor, $path)."\n\n".($text ?: 'Make a new page from this PDF.')];

        $conversation['messages'][] = ['role' => 'user', 'content' => $content];
        $conversation['log'][] = ['role' => 'user', 'text' => $text, 'pdf' => $pdf !== null ? $pdfName : null];
        $store->save($conversation);

        $system = Prompt::system($editor, (string) ($this->settings['guidelines'] ?? ''));

        $answer = function (callable $emit) use ($conversation, $system, $editor, $lock) {
            try {
                $tools = new Toolbox($editor, $this->user, $this->config['excluded_asset_containers']);
                (new Agent(app(Connection::class)->client(), $tools, $this->store, $this->config))->run($conversation, $system, $emit);
            } finally {
                flock($lock, LOCK_UN);
            }
        };

        return [$conversation['id'], $answer];
    }

    /** Apply, undo or dismiss. Returns the change as it is now. */
    public function decide(string $id, string $changeId, string $action): array
    {
        $this->store->find($id) ?? throw new Refused(__('devium-assistant::messages.errors.unexpected'), 404);
        $lock = $this->store->lock($id) ?? throw new Refused(__('devium-assistant::messages.errors.running'), 409);

        try {
            $conversation = $this->store->find($id);
            $change = $conversation['changes'][$changeId] ?? throw new Refused(__('devium-assistant::messages.errors.unexpected'), 404);

            [$from, $to, $note] = match ($action) {
                'apply' => ['open', 'applied', 'The user applied this proposal; it is live now'],
                'dismiss' => ['open', 'dismissed', 'The user rejected this proposal; nothing was changed'],
                'undo' => ['applied', 'undone', 'The user undid this change'],
            };
            if ($change['status'] !== $from) {
                throw new Refused(__('devium-assistant::messages.errors.decided'), 409);
            }
            if ($action !== 'dismiss') {
                $this->editor()->{$action}($change);
            }

            $change['status'] = $to;
            $conversation['changes'][$changeId] = $change;
            $conversation['messages'][] = ['role' => 'user', 'content' => [['type' => 'text', 'text' => "<context>\n{$note}: \"{$change['title']}\" — {$change['summary']}\n</context>"]]];
            $this->store->save($conversation);

            return $change;
        } finally {
            flock($lock, LOCK_UN);
        }
    }
}
