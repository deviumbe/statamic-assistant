<?php

namespace Devium\Assistant\Ai;

use Devium\Assistant\Connection\Redactor;
use Laravel\Ai\Ai;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Files\Base64Document;
use Laravel\Ai\Gateway\StepContext;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Gateway\TextGenerationOptions;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;
use Laravel\Ai\Streaming\Events\Error;
use Laravel\Ai\Streaming\Events\TextDelta;
use SensitiveParameter;

/** Every other provider, through the Laravel AI SDK. One step at a time, so our own checks stay in charge. */
class SdkClient implements AiClient
{
    public function __construct(private string $driver, #[SensitiveParameter] private string $key, private string $model, private array $options)
    {
    }

    public function __debugInfo(): array
    {
        return ['driver' => $this->driver, 'model' => $this->model];
    }

    public function turn(array $system, array $messages, array $tools, callable $onEvent): array
    {
        try {
            $provider = Ai::build(array_filter([
                'name' => 'devium-assistant-'.$this->driver,
                'driver' => $this->driver,
                'key' => $this->key,
                'url' => $this->options['url'],
            ]) + ['key' => '', 'store' => false]); // do not keep conversations at the provider

            $stream = $provider->textGateway()->generateStreamStep(
                bin2hex(random_bytes(8)),
                $provider,
                $this->model,
                collect($system)->pluck('text')->implode("\n\n"),
                $this->messages($messages),
                array_map(fn ($tool) => new SdkTool($tool), $tools),
                null,
                new TextGenerationOptions(maxTokens: $this->options['max_tokens'], providerOptions: $this->options['request'] ?? null),
                600,
                new StepContext,
            );

            $error = null;
            foreach ($stream as $event) {
                if ($event instanceof TextDelta) {
                    $onEvent('text', $event->delta);
                } else {
                    $error = $event instanceof Error ? $event : $error;
                    $onEvent('tick', null);
                }
            }
            $response = $stream->getReturn();
        } catch (AiProblem|Stopped $e) {
            throw $e;
        } catch (\Throwable $e) {
            Redactor::log(get_class($e).': '.$e->getMessage());
            $status = $e instanceof \Illuminate\Http\Client\RequestException ? $e->response?->status() : null;

            // The original is not passed on: it holds the request, with the key.
            throw new AiProblem(__('devium-assistant::messages.errors.'.match (true) {
                $e instanceof InvalidApiKeyException, $status === 403 => 'bad_key',
                $e instanceof InsufficientCreditsException => 'no_credit',
                $e instanceof RateLimitedException, $e instanceof ProviderOverloadedException => 'busy',
                $e instanceof ProviderConnectionException => 'unreachable',
                $status === 404 => $this->driver === 'openrouter' ? 'no_route' : 'bad_model',
                $status === 413 => 'too_large',
                default => 'ai_failed',
            }));
        }

        if (! $response instanceof StepResponse) {
            Redactor::log('stream error: '.($error?->message ?? 'no answer'));
            throw new AiProblem(__('devium-assistant::messages.errors.unreachable'));
        }

        return $this->result($response, $tools);
    }

    private function result(StepResponse $response, array $tools): array
    {
        $schemas = collect($tools)->pluck('input_schema', 'name');
        $content = trim($response->text) !== '' ? [['type' => 'text', 'text' => $response->text]] : [];

        foreach ($response->toolCalls as $call) {
            $content[] = [
                'type' => 'tool_use',
                'id' => $call->id,
                'name' => $call->name,
                'input' => SdkTool::decode($call->arguments, $schemas[$call->name] ?? ['properties' => []]),
                'sdk' => collect($call->toArray())->except(['id', 'name'])->filter()->all(),
            ];
        }
        if ($response->replayBlocks) {
            $content[] = ['type' => 'replay', 'from' => $this->origin(), 'blocks' => $response->replayBlocks];
        }

        return [
            'content' => $content,
            'stop_reason' => match (true) {
                $response->finishReason === FinishReason::Length => 'max_tokens',
                $response->finishReason === FinishReason::ContentFilter => 'refusal',
                $response->toolCalls !== [] => 'tool_use',
                default => 'end_turn',
            },
            'usage' => $response->usage->totalTokens(),
        ];
    }

    private function origin(): string
    {
        return "{$this->driver}:{$this->model}";
    }

    /** Our history, which follows the Claude format, in the words of the SDK. */
    private function messages(array $messages): array
    {
        $out = [];
        $calls = [];

        foreach ($messages as $message) {
            $blocks = collect($message['content']);

            if ($message['role'] === 'assistant') {
                $toolCalls = $blocks->where('type', 'tool_use')->map(function ($b) use (&$calls) {
                    return $calls[$b['id']] = ToolCall::fromArray(array_merge(
                        ['arguments' => $this->encode($b['input']), 'result_id' => $b['id']],
                        $b['sdk'] ?? [],
                        ['id' => $b['id'], 'name' => $b['name']],
                    ));
                })->values();
                $replay = $blocks->first(fn ($b) => $b['type'] === 'replay' && $b['from'] === $this->origin());
                $out[] = new AssistantMessage($blocks->where('type', 'text')->pluck('text')->implode("\n\n"), $toolCalls, $replay['blocks'] ?? [], $replay ? $this->driver : null);

                continue;
            }

            $results = $blocks->where('type', 'tool_result');
            if ($results->isNotEmpty()) {
                $out[] = new ToolResultMessage($results->map(fn ($b) => new ToolResult(
                    $b['tool_use_id'], $calls[$b['tool_use_id']]->name ?? '', $calls[$b['tool_use_id']]->arguments ?? [], $b['content'],
                    $calls[$b['tool_use_id']]->resultId ?? $b['tool_use_id'], failed: $b['is_error'] ?? false,
                ))->values());
            }

            $text = $blocks->where('type', 'text')->pluck('text')->implode("\n\n");
            $files = $blocks->where('type', 'document')->map(fn ($b) => (new Base64Document($b['source']['data'], 'application/pdf'))->as($b['title'] ?? 'document.pdf'))->values()->all();
            if ($text === '' && ! $files) {
                continue;
            }

            // Not every provider accepts two user messages in a row, or one straight after a tool result.
            $last = end($out);
            if ($last instanceof ToolResultMessage) {
                $out[] = new AssistantMessage('(interrupted)');
            } elseif ($last instanceof UserMessage) {
                array_pop($out);
                $text = $last->content."\n\n".$text;
                $files = [...$last->attachments->all(), ...$files];
            }
            $out[] = new UserMessage($text, $files);
        }

        return $out;
    }

    private function encode(array $input): array
    {
        foreach (['value', 'fields'] as $free) {
            if (array_key_exists($free, $input)) {
                $input[$free] = json_encode($input[$free], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }
        if (is_array($input['operations'] ?? null)) {
            $input['operations'] = array_map(fn ($op) => is_array($op) ? $this->encode($op) : $op, $input['operations']);
        }

        return $input;
    }
}
