<?php

namespace Devium\Assistant\Channels;

/** Something a person did in a chat app. */
class Message
{
    public function __construct(
        public string $eventId,
        public string $sender,
        public string $chat,
        public string $text = '',
        public ?array $file = null,      // ['name', 'type', 'size', 'ref']
        public ?string $button = null,   // "apply:<change id>"
        public ?array $origin = null,    // what is needed to update the message with the button
    ) {
    }
}
