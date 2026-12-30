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
        $name = $channel;
        $channel = Channel::enabled()[$channel] ?? null;

        // Slack checks the address while the app is being made, before its keys can be entered here.
        if (! $channel && $name === 'slack' && $request->json('type') === 'url_verification') {
            $challenge = (string) $request->json('challenge');
            abort_unless(preg_match('/^[A-Za-z0-9._-]{1,200}$/', $challenge), 400);

            return response()->json(['challenge' => $challenge]);
        }

        abort_unless($channel, 404);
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
