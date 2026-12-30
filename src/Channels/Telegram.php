<?php

namespace Devium\Assistant\Channels;

use Devium\Assistant\Connection\Redactor;
use Devium\Assistant\Refused;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class Telegram extends Channel
{
    public function name(): string
    {
        return 'telegram';
    }

    public function label(): string
    {
        return 'Telegram';
    }

    public function secret(): string
    {
        return hash_hmac('sha256', 'devium-assistant|'.$this->config['token'], (string) config('app.key'));
    }

    public function linkUrl(string $code): ?string
    {
        return $this->config['bot'] ? "https://t.me/{$this->config['bot']}?start={$code}" : null;
    }

    public function verify(Request $request): bool
    {
        return hash_equals($this->secret(), (string) $request->header('X-Telegram-Bot-Api-Secret-Token'));
    }

    public function read(Request $request): ?Message
    {
        $update = $request->json()->all();
        $query = $update['callback_query'] ?? null;
        $message = $query['message'] ?? $update['message'] ?? null;
        $from = $query['from'] ?? $message['from'] ?? null;

        if (! $from || ($from['is_bot'] ?? false) || ($message['chat']['type'] ?? '') !== 'private') {
            return null;
        }

        $document = $message['document'] ?? null;
        $other = $query ? false : array_intersect(['photo', 'voice', 'video', 'audio', 'sticker'], array_keys($message));

        return new Message(
            eventId: (string) ($update['update_id'] ?? ''),
            sender: (string) $from['id'],
            chat: (string) $message['chat']['id'],
            text: $query ? '' : trim(preg_replace('/^\/start\s*/', '', $message['text'] ?? $message['caption'] ?? '')),
            file: $query ? null : ($document
                ? ['name' => $document['file_name'] ?? 'document.pdf', 'type' => $document['mime_type'] ?? '', 'size' => $document['file_size'] ?? 0, 'ref' => $document['file_id']]
                : ($other ? ['name' => '', 'type' => 'other', 'size' => 0, 'ref' => ''] : null)),
            button: $query['data'] ?? null,
            origin: $query ? ['id' => $query['id'], 'message' => $message['message_id'], 'text' => $message['text'] ?? ''] : null,
        );
    }

    public function send(string $chat, string $text, array $buttons = [], ?string $url = null): void
    {
        $row = array_map(fn ($b) => ['text' => $b[0], 'callback_data' => $b[1]], $buttons);
        if ($url && str_starts_with($url, 'https://')) {
            $row[] = ['text' => __('devium-assistant::messages.ui.view_plain'), 'url' => $url];
        }

        foreach (mb_str_split($this->plain($text), 4000) ?: [] as $i => $part) {
            $this->call('sendMessage', ['chat_id' => $chat, 'text' => $part, 'link_preview_options' => ['is_disabled' => true]]
                + ($row && $i === 0 ? ['reply_markup' => ['inline_keyboard' => [$row]]] : []));
        }
    }

    public function closeButtons(Message $message, string $text): void
    {
        $this->call('answerCallbackQuery', ['callback_query_id' => $message->origin['id'], 'text' => mb_substr($text, 0, 190)]);
        $this->call('editMessageText', ['chat_id' => $message->chat, 'message_id' => $message->origin['message'], 'text' => mb_substr($message->origin['text'], 0, 3800)."\n\n→ {$text}"]);
    }

    public function working(string $chat): void
    {
        $this->call('sendChatAction', ['chat_id' => $chat, 'action' => 'typing']);
    }

    public function download(array $file, int $maxBytes): ?string
    {
        $path = $this->call('getFile', ['file_id' => $file['ref']])['result']['file_path'] ?? null;
        $response = $path ? Http::timeout(60)->get("{$this->config['api']}/file/bot{$this->config['token']}/{$path}") : null;

        return $response?->successful() && strlen($response->body()) <= $maxBytes ? $response->body() : null;
    }

    /** Checks the token and tells Telegram where to deliver messages. Returns the name of the bot. */
    public function register(string $url): string
    {
        $bot = $this->call('getMe', [])['result']['username'] ?? throw new Refused(__('devium-assistant::messages.chat_apps.telegram_bad_token'));
        $result = $this->call('setWebhook', ['url' => $url, 'secret_token' => $this->secret(), 'allowed_updates' => ['message', 'callback_query']]);

        if (! ($result['ok'] ?? false)) {
            throw new Refused(__('devium-assistant::messages.chat_apps.telegram_refused', ['reason' => Redactor::clean((string) ($result['description'] ?? '?'))]));
        }

        return $bot;
    }

    public function call(string $method, array $data): array
    {
        $response = Http::timeout(20)->post("{$this->config['api']}/bot{$this->config['token']}/{$method}", $data);
        if (! $response->json('ok')) {
            Redactor::log("Telegram {$method}: ".$response->json('description', 'HTTP '.$response->status()));
        }

        return $response->json() ?? [];
    }

    private function plain(string $text): string
    {
        $text = preg_replace(['/\*\*(.+?)\*\*/s', '/^#{1,6}\s+/m', '/`([^`]+)`/'], ['$1', '', '$1'], $text);

        return preg_replace('/\[([^\]]+)\]\((https?:[^)]+)\)/', '$1 ($2)', $text);
    }
}
