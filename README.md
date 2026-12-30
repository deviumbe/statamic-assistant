# Devium Assistant for Statamic

An AI chat for editors. "Change this title on that page", "add a question to the FAQ" or "make a page from this PDF". It prepares the change; a person decides what goes live.

![An editor asks for a new heading and gets a reviewable change](art/01-chat.png)

- Full chat screen under **Content › Assistant** and a bubble on every page of the control panel
- Reads the blueprints of the site, so it knows every block and field without setup
- Old and new text side by side, with undo
- Also in Telegram and Slack, with buttons to apply or dismiss
- Works with Claude, OpenAI, Gemini, Mistral and OpenRouter, with your own API key
- English and Dutch
- No database, queue or build step needed

## Requirements

Statamic 6.31 or higher, PHP 8.3 or higher, and an API key of one of the supported AI services. Usage is billed by that service. Statamic Pro is recommended: with revisions, changes to live pages wait as an unpublished version.

## Install

```
composer require deviumbe/statamic-assistant
```

Then, as a super user, open **Addons › Devium Assistant**, choose a service and model, and paste the API key. *Test and save* only stores a key that works, and tells whether the model can edit pages and read PDFs. Set a monthly spending limit at the AI service too.

![Connection settings](art/05-connection.png)

| Service | Key in `.env` instead |
|---|---|
| Claude (Anthropic) | `ANTHROPIC_API_KEY` |
| OpenAI | `OPENAI_API_KEY` |
| Gemini (Google) | `GEMINI_API_KEY` |
| Mistral | `MISTRAL_API_KEY` |
| OpenRouter | `OPENROUTER_API_KEY` |

With OpenRouter, only companies that do not store or train on the texts are used. Change `request` in the published config to lift that.

What is in `.env` always wins. `DEVIUM_ASSISTANT_PROVIDER` and `DEVIUM_ASSISTANT_MODEL` fix the choice for the whole site.

For another service that speaks the OpenAI format, or a local model, use `DEVIUM_ASSISTANT_PROVIDER=compatible` with `DEVIUM_ASSISTANT_COMPATIBLE_URL`, `DEVIUM_ASSISTANT_COMPATIBLE_KEY` and `DEVIUM_ASSISTANT_MODEL`. The address can only be set in `.env`, so nobody can redirect a stored key from the browser.

Give roles the permission **Use the assistant**. Super users always have it. Writing style and the daily limit are under **Addons › Devium Assistant**.

## What happens with a change

![A proposal for a FAQ answer with Apply and Dismiss](art/04-proposal.png)

| Content | Result |
|---|---|
| Live entry, collection with revisions | Unpublished version, live site unchanged |
| Draft entry | Saved in the draft |
| Live entry without revisions, or a global | Proposal; live only after **Apply** |
| New entry | Unpublished draft |

The AI has no tools to publish, delete, or reach users, form submissions or settings. It has the rights of the user who is signed in. All values are checked against the blueprint before saving.

## Telegram

1. Create a bot with @BotFather.
2. Fill in `DEVIUM_ASSISTANT_TELEGRAM_TOKEN` and `DEVIUM_ASSISTANT_TELEGRAM_BOT` (the name without @).
3. Deploy, or run `php artisan config:cache`. Then run `php please devium-assistant:telegram` on the server. This needs a public https address in `APP_URL`.
4. Every user connects their own account on the chat screen.

## Slack

1. Create an app at api.slack.com/apps ("From scratch") for your workspace.
2. Under **OAuth & Permissions**, add the bot scopes `chat:write`, `im:history` and `files:read`.
3. Under **App Home**, turn on the Messages tab and allow people to send messages from it.
4. Install the app in the workspace. Copy the bot token (`xoxb-…`) to `DEVIUM_ASSISTANT_SLACK_TOKEN`, and the signing secret under **Basic Information** to `DEVIUM_ASSISTANT_SLACK_SIGNING_SECRET`. Deploy, or run `php artisan config:cache`.
5. Only now fill in `https://YOUR-SITE/!/devium-assistant/webhook/slack` under both **Event Subscriptions** (with the bot event `message.im`) and **Interactivity & Shortcuts**. Slack checks the address straight away, so the site needs the keys first.
6. Reinstall the app if Slack asks for it. Every user connects their own account on the chat screen.

Only private messages are answered. Both need PHP-FPM or FrankenPHP, because the answer is made after the webhook has been confirmed.

## Keys

- Stored encrypted with the `APP_KEY` of the site, in `storage/statamic/addons/devium-assistant/secrets`. Only the web server can read the file and the folder keeps itself out of Git. After changing `APP_KEY`, enter the key again.
- Only super users can change the connection, after confirming their password. The control panel shows whether there is a key, never the key.
- Keys are removed from log messages and errors. The AI has no access to them, and a chat message that looks like it holds a key is refused.
- Someone with full access to the server can read both the file and the `APP_KEY`. Encryption does not change that, so keep backups private.

## Privacy

Texts and PDFs go to the AI provider and, when connected, to Telegram or Slack. Conversations and PDFs are kept as private files in `storage/statamic/addons/devium-assistant` and removed after 30 days.

## Configuration

`php artisan vendor:publish --tag=devium-assistant-config` publishes the model, limits, excluded collections and more.

## Good to know

- AI can make mistakes. That is why a person reviews every change.
- Entries that inherit from another site (localisations) cannot be edited yet.
- To lift or tighten limits, publish the config: messages per user, tokens per day, maximum PDF size, excluded collections and more.

## Tests

```
composer install
composer test
```

## Licence

Commercial software. Free to try on a local or test site; every live site needs a licence from the [Statamic Marketplace](https://statamic.com/addons). See [LICENSE.md](LICENSE.md).

## Support

Questions and bugs: [GitHub issues](https://github.com/deviumbe/statamic-assistant/issues). Never put API keys in an issue. Security problems: please mail alessio@devium.be instead of opening an issue.
