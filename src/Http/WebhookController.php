<?php

namespace Devium\Assistant\Http;

use Devium\Assistant\Channels\Channel;
use Devium\Assistant\Channels\Conversation;
use Devium\Assistant\Channels\Links;
use Illuminate\Http\Request;

class WebhookController
{
    public function __invoke(Request $request, string $channel)
    {
        $channel = Channel::enabled()[$channel] ?? abort(404);
        abort_unless($channel->verify($request), 403);

        if ($answer = $channel->handshake($request)) {
            return response()->json($answer);
        }

        $links = new Links;
        $message = $channel->read($request);

        if ($message && $links->firstTime($channel->name(), $message->eventId)) {
            // The app wants an answer within seconds; the AI takes longer. So work after answering.
            app()->terminating(function () use ($channel, $links, $message) {
                ignore_user_abort(true);
                set_time_limit(0);
                (new Conversation($channel, $links))->handle($message);
            });
        }

        return response()->json(['ok' => true]);
    }
}
