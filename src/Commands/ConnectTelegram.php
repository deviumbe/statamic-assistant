<?php

namespace Devium\Assistant\Commands;

use Devium\Assistant\Channels\Channel;
use Devium\Assistant\Connection\ChatApps;
use Illuminate\Console\Command;
use Statamic\Console\RunsInPlease;

class ConnectTelegram extends Command
{
    use RunsInPlease;

    protected $signature = 'statamic:devium-assistant:telegram';

    protected $description = 'Tells Telegram where to deliver messages for the assistant';

    public function handle()
    {
        $telegram = Channel::enabled()['telegram'] ?? null;
        $url = app(ChatApps::class)->webhook('telegram');

        if (! $telegram) {
            $this->error('Connect Telegram under Addons > Devium Assistant, or fill in DEVIUM_ASSISTANT_TELEGRAM_TOKEN first.');

            return 1;
        }
        if (! str_starts_with($url, 'https://')) {
            $this->error("Telegram needs a public https address, but the site gives {$url}");

            return 1;
        }

        $result = $telegram->call('setWebhook', ['url' => $url, 'secret_token' => $telegram->secret(), 'allowed_updates' => ['message', 'callback_query']]);
        ($result['ok'] ?? false) ? $this->info("Telegram now delivers messages to {$url}") : $this->error($result['description'] ?? 'Telegram did not answer.');

        return ($result['ok'] ?? false) ? 0 : 1;
    }
}
