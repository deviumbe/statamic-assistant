<?php

namespace Devium\Assistant;

/** A message that is not accepted, with a reason for the user. */
class Refused extends \RuntimeException
{
    public function __construct(string $message, public int $status = 422)
    {
        parent::__construct($message);
    }
}
