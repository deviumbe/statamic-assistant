<?php

namespace Devium\Assistant\Content;

/** A problem the AI can read and correct, or that can be shown to the user. */
class ContentProblem extends \RuntimeException
{
    public static function list(array $problems): self
    {
        return new self(implode("\n", array_unique($problems)));
    }
}
