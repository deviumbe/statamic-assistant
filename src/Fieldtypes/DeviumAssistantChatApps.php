<?php

namespace Devium\Assistant\Fieldtypes;

use Statamic\Fields\Fieldtype;

/** Shows the Telegram and Slack form in the settings. Holds no value itself. */
class DeviumAssistantChatApps extends Fieldtype
{
    protected static $handle = 'devium_assistant_chat_apps';

    protected $selectable = false;

    protected $selectableInForms = false;

    public function preProcess($data)
    {
        return null;
    }

    public function process($data)
    {
        return null;
    }
}
