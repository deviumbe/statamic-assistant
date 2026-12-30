<?php

return [

    // Provider, model and key can be set by a super user under Addons, or here. What is set here wins.
    'provider' => env('DEVIUM_ASSISTANT_PROVIDER'),
    'model' => env('DEVIUM_ASSISTANT_MODEL'),

    // "model" is the default choice, "models" are suggestions. Other models of the provider work as well.
    'providers' => [
        'anthropic' => [
            'label' => 'Claude (Anthropic)',
            'key' => env('ANTHROPIC_API_KEY'),
            'url' => env('DEVIUM_ASSISTANT_ANTHROPIC_URL'),
            'site' => 'https://platform.claude.com',
            'model' => 'claude-sonnet-5-6',
            'models' => ['claude-sonnet-5-6', 'claude-opus-5-6', 'claude-haiku-5-5'],
        ],
        'openai' => [
            'label' => 'OpenAI',
            'driver' => 'openai',
            'key' => env('OPENAI_API_KEY'),
            'url' => env('DEVIUM_ASSISTANT_OPENAI_URL'),
            'site' => 'https://platform.openai.com',
            'model' => 'gpt-6.2-sol',
            'models' => ['gpt-6.2-sol', 'gpt-6.2-astra', 'gpt-6-luna'],
        ],
        'gemini' => [
            'label' => 'Gemini (Google)',
            'driver' => 'gemini',
            'key' => env('GEMINI_API_KEY'),
            'url' => env('DEVIUM_ASSISTANT_GEMINI_URL'),
            'site' => 'https://aistudio.google.com',
            'model' => 'gemini-4-hydrogen',
            'models' => ['gemini-4-hydrogen', 'gemini-4-carbon', 'gemini-3.1-flash-lite'],
        ],
        'mistral' => [
            'label' => 'Mistral',
            'driver' => 'mistral',
            'key' => env('MISTRAL_API_KEY'),
            'url' => env('DEVIUM_ASSISTANT_MISTRAL_URL'),
            'site' => 'https://console.mistral.ai',
            'model' => 'mistral-large-4-0',
            'models' => ['mistral-large-4-0', 'mistral-small-2603'],
        ],
        'openrouter' => [
            'label' => 'OpenRouter',
            'driver' => 'openrouter',
            'key' => env('OPENROUTER_API_KEY'),
            'url' => env('DEVIUM_ASSISTANT_OPENROUTER_URL'),
            'site' => 'https://openrouter.ai/settings/keys',
            'model' => 'anthropic/claude-sonnet-5.6',
            'models' => ['anthropic/claude-sonnet-5.6', 'anthropic/claude-opus-5.6', 'openai/gpt-6.3-astra', 'google/gemini-helium'],
            // Only companies that do not keep or train on the texts, and that support everything we send.
            'request' => ['provider' => ['data_collection' => 'deny', 'require_parameters' => true]],
        ],
        // Any service that speaks the OpenAI format, or a local model. Only through .env on purpose:
        // whoever can change the address in a browser could have the key sent to themselves.
        'compatible' => [
            'label' => 'OpenAI-compatible',
            'driver' => 'openai-compatible',
            'env_only' => true,
            'key' => env('DEVIUM_ASSISTANT_COMPATIBLE_KEY'),
            'url' => env('DEVIUM_ASSISTANT_COMPATIBLE_URL'),
            'model' => env('DEVIUM_ASSISTANT_MODEL'),
        ],
    ],

    // low, medium, high. Leave null for the default of the model.
    'effort' => env('DEVIUM_ASSISTANT_EFFORT'),

    'max_tokens' => 32000,

    // How many times the AI may look something up or edit within one message.
    'max_steps' => 20,

    // Messages per user per day, and tokens for the whole site per day. 0 = no limit.
    'daily_messages' => env('DEVIUM_ASSISTANT_DAILY_MESSAGES', 50),
    'daily_tokens' => env('DEVIUM_ASSISTANT_DAILY_TOKENS', 3000000),

    'pdf_max_mb' => 10,

    // Handles the assistant can never see or edit, whoever is signed in.
    'excluded_collections' => [],
    'excluded_globals' => [],
    'excluded_asset_containers' => [],

    // Conversations and their PDFs are removed after this many days.
    'retention_days' => 30,

    // Chat apps can be connected by a super user under Addons, or here. What is set here wins.
    // "public_url" is only needed when the outside address differs from the site, such as with a tunnel.
    'public_url' => env('DEVIUM_ASSISTANT_PUBLIC_URL'),
    'telegram' => [
        'token' => env('DEVIUM_ASSISTANT_TELEGRAM_TOKEN'),
        'bot' => env('DEVIUM_ASSISTANT_TELEGRAM_BOT'), // the name of the bot, without @
        'api' => env('DEVIUM_ASSISTANT_TELEGRAM_API', 'https://api.telegram.org'),
    ],
    'slack' => [
        'token' => env('DEVIUM_ASSISTANT_SLACK_TOKEN'), // xoxb-…
        'signing_secret' => env('DEVIUM_ASSISTANT_SLACK_SIGNING_SECRET'),
        'api' => env('DEVIUM_ASSISTANT_SLACK_API', 'https://slack.com/api'),
    ],

];
