<?php

namespace Devium\Assistant\Ai;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

/** Describes one of our tools to the Laravel AI SDK. It is never executed there. */
class SdkTool implements Tool
{
    public function __construct(private array $definition)
    {
    }

    public function name(): string
    {
        return $this->definition['name'];
    }

    public function description(): string
    {
        return $this->definition['description'];
    }

    public function handle(Request $request): string
    {
        throw new \LogicException('Tools are run by the assistant itself.');
    }

    public function schema(JsonSchema $schema): array
    {
        return $this->properties($schema, $this->definition['input_schema']);
    }

    private function properties(JsonSchema $schema, array $object): array
    {
        $out = [];
        foreach ((array) $object['properties'] as $name => $property) {
            $type = $this->type($schema, $property);
            $out[$name] = in_array($name, $object['required'] ?? []) ? $type->required() : $type;
        }

        return $out;
    }

    private function type(JsonSchema $schema, array $property): Type
    {
        $type = match (true) {
            self::isFree($property) => $schema->string(),
            $property['type'] === 'array' => $schema->array()->items($this->type($schema, $property['items'])),
            $property['type'] === 'object' => $schema->object($this->properties($schema, $property)),
            default => $schema->string(),
        };
        if (isset($property['enum'])) {
            $type->enum($property['enum']);
        }
        $description = ($property['description'] ?? '').(self::isFree($property) ? ' Pass this as a JSON-encoded string, also for plain text: "\"text\"".' : '');

        return $description !== '' ? $type->description($description) : $type;
    }

    /** Values of any shape. Not every provider accepts those, so they travel as JSON text. */
    public static function isFree(array $property): bool
    {
        return ! isset($property['type']) || ($property['type'] === 'object' && empty((array) ($property['properties'] ?? [])));
    }

    public static function decode(array $input, array $object): array
    {
        foreach ((array) $object['properties'] as $name => $property) {
            if (! array_key_exists($name, $input)) {
                continue;
            }
            if ($input[$name] === null && ! in_array($name, $object['required'] ?? [])) {
                unset($input[$name]);
            } elseif (self::isFree($property) && is_string($input[$name])) {
                $value = json_decode($input[$name], true);
                $input[$name] = json_last_error() === JSON_ERROR_NONE ? $value : $input[$name];
            } elseif (($property['type'] ?? '') === 'array' && ($property['items']['type'] ?? '') === 'object' && is_array($input[$name])) {
                $input[$name] = array_map(fn ($row) => is_array($row) ? self::decode($row, $property['items']) : $row, $input[$name]);
            }
        }

        return $input;
    }
}
