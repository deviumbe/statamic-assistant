<?php

namespace Devium\Assistant\Ai;

use Devium\Assistant\Storage\Store;
use Devium\Assistant\Tools\Toolbox;

/** Lets the AI look things up and edit until it has an answer for the user. */
class Agent
{
    const TOTAL = 'site-tokens';

    public function __construct(private AiClient $client, private Toolbox $tools, private Store $store, private array $config)
    {
    }

    public function run(array &$conversation, array $system, callable $emit): void
    {
        $text = '';
        $changes = [];

        $onEvent = function (string $type, ?string $value) use (&$text, $emit) {
            if ($type === 'text') {
                $text .= $value;
            }
            $emit($type, $value);
        };

        try {
            for ($step = 0; ; $step++) {
                if ($step >= $this->config['max_steps']) {
                    throw new AiProblem(__('devium-assistant::messages.errors.too_many_steps'));
                }

                $turn = $this->client->turn($system, $this->hydrate($conversation['messages']), $this->tools->definitions(), $onEvent);
                $this->store->usage(self::TOTAL, $turn['usage']);

                $calls = $turn['stop_reason'] === 'tool_use' ? array_filter($turn['content'], fn ($b) => $b['type'] === 'tool_use') : [];
                $content = array_map(fn ($b) => collect($b)->except('broken')->all(), $turn['content']);

                if (! $calls) {
                    // A tool call that was cut off has no result, so it may not stay in the history.
                    $content = array_values(array_filter($content, fn ($b) => $b['type'] !== 'tool_use'));
                    if (collect($content)->contains('type', 'text')) {
                        $conversation['messages'][] = ['role' => 'assistant', 'content' => $content];
                    }
                    if ($turn['stop_reason'] === 'max_tokens') {
                        throw new AiProblem(__('devium-assistant::messages.errors.too_long'));
                    }
                    if ($turn['stop_reason'] === 'refusal') {
                        throw new AiProblem(__('devium-assistant::messages.errors.refused'));
                    }
                    break;
                }

                $results = [];
                foreach ($calls as $call) {
                    $emit('status', $call['name']);
                    [$result, $failed] = ($call['broken'] ?? false) ? ['The input was not valid JSON.', true] : $this->tools->run($call['name'], $call['input']);
                    $results[] = ['type' => 'tool_result', 'tool_use_id' => $call['id'], 'content' => $result] + ($failed ? ['is_error' => true] : []);

                    foreach ($this->tools->changes as $change) {
                        $conversation['changes'][$change['id']] = $change;
                        $changes[] = $change['id'];
                        $emit('change', $change);
                    }
                    $this->tools->changes = [];
                }

                $conversation['messages'][] = ['role' => 'assistant', 'content' => $content];
                $conversation['messages'][] = ['role' => 'user', 'content' => $results];
                $this->store->save($conversation);

                if ($text !== '' && ! str_ends_with($text, "\n\n")) {
                    $onEvent('text', "\n\n");
                }
            }
        } finally {
            if (trim($text) !== '' || $changes) {
                $conversation['log'][] = ['role' => 'assistant', 'text' => trim($text), 'changes' => $changes];
            }
            $this->store->save($conversation);
        }
    }

    /** PDFs are kept on disk and only added when talking to the AI. */
    private function hydrate(array $messages): array
    {
        foreach ($messages as &$message) {
            foreach ($message['content'] as &$block) {
                if ($block['type'] === 'pdf') {
                    $pdf = $this->store->pdf($block['file']);
                    $block = $pdf === null
                        ? ['type' => 'text', 'text' => '[The PDF is no longer available.]']
                        : ['type' => 'document', 'title' => $block['name'], 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => base64_encode($pdf)]];
                }
            }
            unset($block);
        }

        return $messages;
    }
}
