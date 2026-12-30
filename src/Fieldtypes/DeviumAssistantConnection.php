<?php

namespace Devium\Assistant\Fieldtypes;

use Statamic\Fields\Fieldtype;

/** Shows the connection form in the settings. Holds no value itself, so nothing ends up in the settings file. */
class DeviumAssistantConnection extends Fieldtype
{
    protected static $handle = 'devium_assistant_connection';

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
