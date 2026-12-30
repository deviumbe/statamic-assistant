<?php

namespace Devium\Assistant\Channels;

use Devium\Assistant\Connection\Redactor;
use Devium\Assistant\Refused;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class Slack extends Channel
{
    public function name(): string
    {
        return 'slack';
    }

    public function label(): string
    {
        return 'Slack';
    }

    public function verify(Request $request): bool
    {
        $time = (string) $request->header('X-Slack-Request-Timestamp');
        $signature = 'v0='.hash_hmac('sha256', "v0:{$time}:".$request->getContent(), $this->config['signing_secret']);

        return ctype_digit($time) && abs(time() - (int) $time) <= 300 && hash_equals($signature, (string) $request->header('X-Slack-Signature'));
    }

    public function handshake(Request $request): ?array
    {
        return $request->json('type') === 'url_verification' ? ['challenge' => $request->json('challenge')] : null;
    }

    public function read(Request $request): ?Message
    {
        if ($payload = json_decode((string) $request->input('payload'), true)) {
            $action = $payload['actions'][0] ?? null;
            if (($payload['type'] ?? '') !== 'block_actions' || ! isset($action['value'])) {
                return null;
            }

            return new Message(
                eventId: ($action['action_ts'] ?? '').$action['value'],
                sender: ($payload['team']['id'] ?? '').'-'.$payload['user']['id'],
                chat: $payload['channel']['id'] ?? '',
                button: $action['value'],
                origin: ['message' => $payload['message']['ts'] ?? '', 'text' => $payload['message']['text'] ?? ''],
            );
        }

        $event = $request->json('event');
        if (($event['type'] ?? '') !== 'message' || ($event['channel_type'] ?? '') !== 'im' || isset($event['bot_id']) || ! isset($event['user'])
            || ! in_array($event['subtype'] ?? null, [null, 'file_share'], true)) {
            return null;
        }
        $file = $event['files'][0] ?? null;

        return new Message(
            eventId: (string) $request->json('event_id'),
            sender: $request->json('team_id').'-'.$event['user'],
            chat: $event['channel'],
            // Slack escapes these and writes links as <url|text>.
            text: trim(html_entity_decode(preg_replace('/<([^|>]+)(\|[^>]*)?>/', '$1', $event['text'] ?? ''), ENT_QUOTES)),
            file: $file ? ['name' => $file['name'] ?? 'document.pdf', 'type' => $file['mimetype'] ?? '', 'size' => $file['size'] ?? 0, 'ref' => $file['url_private_download'] ?? ''] : null,
        );
    }

    public function send(string $chat, string $text, array $buttons = [], ?string $url = null): void
    {
        $elements = array_map(fn ($b, $i) => ['type' => 'button', 'action_id' => "choice-{$i}", 'text' => ['type' => 'plain_text', 'text' => $b[0]], 'value' => $b[1]] + ($i === 0 && str_starts_with($b[1], 'apply') ? ['style' => 'primary'] : []), $buttons, array_keys($buttons));
        if ($url) {
            $elements[] = ['type' => 'button', 'action_id' => 'open', 'text' => ['type' => 'plain_text', 'text' => __('devium-assistant::messages.ui.view_plain')], 'url' => $url];
        }

        foreach (mb_str_split($this->mrkdwn($text), 2900) ?: [] as $i => $part) {
            $this->call('chat.postMessage', ['channel' => $chat, 'text' => $part, 'unfurl_links' => false]
                + ($elements && $i === 0 ? ['blocks' => [
                    ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => $part]],
                    ['type' => 'actions', 'elements' => $elements],
                ]] : []));
        }
    }

    public function closeButtons(Message $message, string $text): void
    {
        $body = mb_substr($message->origin['text'], 0, 2700)."\n\n→ {$text}";
        $this->call('chat.update', ['channel' => $message->chat, 'ts' => $message->origin['message'], 'text' => $body, 'blocks' => [['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => $body]]]]);
    }

    public function download(array $file, int $maxBytes): ?string
    {
        $host = (string) parse_url($file['ref'], PHP_URL_HOST);
        // Only ever send the token to Slack itself.
        if ($host !== 'slack.com' && ! str_ends_with($host, '.slack.com') && ! str_starts_with($file['ref'], $this->config['api'].'/')) {
            return null;
        }
        $response = Http::timeout(60)->withToken($this->config['token'])->get($file['ref']);

        return $response->successful() && strlen($response->body()) <= $maxBytes ? $response->body() : null;
    }

    /** Checks the token and its rights. Returns the name of the workspace. */
    public function check(array $scopes): string
    {
        $response = Http::timeout(20)->withToken($this->config['token'])->post("{$this->config['api']}/auth.test");

        if (! $response->json('ok')) {
            throw new Refused(__('devium-assistant::messages.chat_apps.slack_bad_token'));
        }
        $granted = array_map('trim', explode(',', (string) $response->header('X-OAuth-Scopes')));
        if (array_filter($granted) && $missing = array_diff($scopes, $granted)) {
            throw new Refused(__('devium-assistant::messages.chat_apps.slack_scopes', ['scopes' => implode(', ', $missing)]));
        }

        return (string) $response->json('team', 'Slack');
    }

    private function call(string $method, array $data): void
    {
        $response = Http::timeout(20)->withToken($this->config['token'])->post("{$this->config['api']}/{$method}", $data);
        if (! $response->json('ok')) {
            Redactor::log("Slack {$method}: ".$response->json('error', 'HTTP '.$response->status()));
        }
    }

    private function mrkdwn(string $text): string
    {
        $text = str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);

        return preg_replace(['/\*\*(.+?)\*\*/s', '/^#{1,6}\s+(.+)$/m', '/\[([^\]]+)\]\((https?:[^)]+)\)/'], ['*$1*', '*$1*', '<$2|$1>'], $text);
    }
}
