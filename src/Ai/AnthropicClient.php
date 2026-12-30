<?php

namespace Devium\Assistant\Ai;

use Devium\Assistant\Connection\Redactor;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use SensitiveParameter;

class AnthropicClient implements AiClient
{
    public function __construct(#[SensitiveParameter] private string $key, private string $model, private array $options)
    {
    }

    public function __debugInfo(): array
    {
        return ['model' => $this->model];
    }

    public function turn(array $system, array $messages, array $tools, callable $onEvent): array
    {
        $body = [
            'model' => $this->model,
            'max_tokens' => $this->options['max_tokens'],
            'stream' => true,
            'system' => $system,
            'tools' => $tools,
            'messages' => $this->prepare($messages),
        ];
        if ($this->options['effort']) {
            $body['output_config'] = ['effort' => $this->options['effort']];
        }

        for ($try = 1; ; $try++) {
            try {
                $response = (new Client)->post(rtrim($this->options['url'] ?: 'https://api.anthropic.com', '/').'/v1/messages', [
                    'headers' => ['x-api-key' => $this->key, 'anthropic-version' => '2023-06-01', 'content-type' => 'application/json'],
                    'body' => json_encode($body, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
                    'stream' => true,
                    'http_errors' => false,
                    'allow_redirects' => false, // the key never follows to another address
                    'connect_timeout' => 15,
                    'read_timeout' => 180,
                ]);
            } catch (GuzzleException $e) {
                Redactor::log($e->getMessage());
                throw new AiProblem(__('devium-assistant::messages.errors.unreachable'));
            }

            $status = $response->getStatusCode();
            if ($status === 200) {
                return $this->read($response->getBody(), $onEvent);
            }
            if (in_array($status, [429, 500, 502, 503, 529]) && $try < 3) {
                $onEvent('tick', null);
                sleep($try * 2);

                continue;
            }

            Redactor::log("Claude HTTP {$status} ".substr((string) $response->getBody()->getContents(), 0, 1000));
            throw new AiProblem(match (true) {
                in_array($status, [401, 403]) => __('devium-assistant::messages.errors.bad_key'),
                in_array($status, [429, 503, 529]) => __('devium-assistant::messages.errors.busy'),
                $status === 404 => __('devium-assistant::messages.errors.bad_model'),
                $status === 402 => __('devium-assistant::messages.errors.no_credit'),
                $status === 413 => __('devium-assistant::messages.errors.too_large'),
                default => __('devium-assistant::messages.errors.ai_failed'),
            });
        }
    }

    private function prepare(array $messages): array
    {
        foreach ($messages as &$message) {
            // Notes for other providers do not belong here.
            $message['content'] = array_values(array_filter($message['content'], fn ($b) => $b['type'] !== 'replay'));
            foreach ($message['content'] as &$block) {
                unset($block['sdk']);
                if ($block['type'] === 'tool_use') {
                    $block['input'] = (object) $block['input'];
                }
            }
            unset($block);
        }
        unset($message);

        // Cache everything up to the newest message, so long conversations stay cheap.
        $last = array_key_last($messages);
        $block = array_key_last($messages[$last]['content']);
        $messages[$last]['content'][$block]['cache_control'] = ['type' => 'ephemeral'];

        return $messages;
    }

    private function read($stream, callable $onEvent): array
    {
        $blocks = $json = [];
        $stop = null;
        $usage = 0;
        $buffer = '';
        $finished = false;

        try {
            while (! $stream->eof() && ! $finished) {
                $buffer .= $stream->read(4096);
                while (($pos = strpos($buffer, "\n")) !== false) {
                    $line = rtrim(substr($buffer, 0, $pos), "\r");
                    $buffer = substr($buffer, $pos + 1);
                    if (! str_starts_with($line, 'data:')) {
                        continue;
                    }
                    $event = json_decode(trim(substr($line, 5)), true) ?? [];
                    $i = $event['index'] ?? 0;

                    switch ($event['type'] ?? '') {
                        case 'message_start':
                            $u = $event['message']['usage'] ?? [];
                            $usage += ($u['input_tokens'] ?? 0) + ($u['cache_creation_input_tokens'] ?? 0) + (int) (($u['cache_read_input_tokens'] ?? 0) / 10);
                            break;
                        case 'content_block_start':
                            $blocks[$i] = $event['content_block'];
                            $json[$i] = '';
                            $onEvent('tick', null);
                            break;
                        case 'content_block_delta':
                            $delta = $event['delta'];
                            match ($delta['type']) {
                                'text_delta' => [$blocks[$i]['text'] = ($blocks[$i]['text'] ?? '').$delta['text'], $onEvent('text', $delta['text'])],
                                'input_json_delta' => [$json[$i] .= $delta['partial_json'], $onEvent('tick', null)],
                                'thinking_delta' => [$blocks[$i]['thinking'] = ($blocks[$i]['thinking'] ?? '').$delta['thinking'], $onEvent('tick', null)],
                                'signature_delta' => $blocks[$i]['signature'] = ($blocks[$i]['signature'] ?? '').$delta['signature'],
                                default => null,
                            };
                            break;
                        case 'message_delta':
                            $stop = $event['delta']['stop_reason'] ?? $stop;
                            $usage += $event['usage']['output_tokens'] ?? 0;
                            break;
                        case 'message_stop':
                            $finished = true;
                            break;
                        case 'ping':
                            $onEvent('tick', null);
                            break;
                        case 'error':
                            Redactor::log((string) json_encode($event));
                            throw new AiProblem(__('devium-assistant::messages.errors.busy'));
                    }
                }
            }
        } catch (AiProblem|Stopped $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            Redactor::log($e->getMessage());
            throw new AiProblem(__('devium-assistant::messages.errors.unreachable'));
        }

        if (! $finished) {
            throw new AiProblem(__('devium-assistant::messages.errors.unreachable'));
        }

        ksort($blocks);
        foreach ($blocks as $i => &$block) {
            if ($block['type'] === 'tool_use') {
                $input = $json[$i] === '' ? [] : json_decode($json[$i], true);
                $block['input'] = is_array($input) ? $input : [];
                $block['broken'] = ! is_array($input);
            }
        }
        unset($block);

        // Empty text blocks are not accepted when sent back.
        $blocks = array_values(array_filter($blocks, fn ($b) => $b['type'] !== 'text' || trim($b['text'] ?? '') !== ''));

        return ['content' => $blocks, 'stop_reason' => $stop, 'usage' => $usage];
    }
}
