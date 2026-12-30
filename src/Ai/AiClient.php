<?php

namespace Devium\Assistant\Ai;

interface AiClient
{
    /**
     * Runs one turn and returns ['content' => [...blocks], 'stop_reason' => string, 'usage' => int].
     * $onEvent receives ('text', string) for visible text and ('tick', null) while the AI works.
     */
    public function turn(array $system, array $messages, array $tools, callable $onEvent): array;
}
