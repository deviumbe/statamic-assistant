<?php

namespace Devium\Assistant\Content;

use Illuminate\Support\Str;
use Statamic\Facades\Asset;
use Statamic\Facades\Entry;
use Statamic\Facades\Term;
use Statamic\Fields\Field;
use Statamic\Fields\Fields;
use Statamic\Fieldtypes\Bard\Augmentor;

/**
 * Translates between stored Statamic data and a simple form the AI can read and write.
 * Everything is driven by the blueprint, so nothing outside it can ever be written.
 */
class FieldMap
{
    const STRUCTURAL = ['section', 'html', 'spacer', 'hidden', 'revealer', 'users', 'user_groups', 'user_roles', 'template', 'width'];

    const SEPARATE = ['slug', 'date', 'parent', 'blueprint', 'author', 'published'];

    private array $problems = [];

    public function __construct(private array $excludedContainers = [], private array $excludedCollections = [])
    {
    }

    /** @return array<string, Field> */
    public function editable(Fields $fields, bool $top = false): array
    {
        return $fields->all()->filter(function (Field $field) use ($top) {
            return ! in_array($field->type(), self::STRUCTURAL)
                && ! in_array($field->get('visibility', 'visible'), ['read_only', 'computed', 'hidden'])
                && ! $field->get('read_only')
                && ! ($top && in_array($field->handle(), self::SEPARATE));
        })->all();
    }

    // ---------------------------------------------------------------- describe

    /** Fields as text. Blocks are listed by name; ask for their fields with $blocks. */
    public function describe(Fields $fields, bool $top = false, int $depth = 0): string
    {
        $lines = [];

        foreach ($this->editable($fields, $top) as $handle => $field) {
            $pad = str_repeat('  ', $depth);
            $line = "{$pad}- {$handle} ({$this->typeName($field)}): ".$this->label($field->display());

            if ($help = $field->instructions()) {
                $line .= ' — '.Str::limit(strip_tags((string) $help), 200);
            }
            if ($field->isRequired()) {
                $line .= ' [required]';
            }
            if ($options = $this->options($field)) {
                $line .= ' Options: '.collect($options)->map(fn ($l, $v) => (string) $l === (string) $v ? $v : "{$v} = {$l}")->implode(', ').'.';
            }
            if (($default = $field->get('default')) !== null && is_scalar($default)) {
                $line .= ' Default: '.var_export($default, true).'.';
            }
            if (in_array($field->type(), ['entries', 'terms'])) {
                $line .= ' From: '.implode(', ', (array) ($field->get('collections') ?? $field->get('taxonomies') ?? [])).'.';
            }
            if ($max = $field->get('max_items') ?? $field->get('max_files') ?? $field->get('max_rows') ?? $field->get('max_sets')) {
                $line .= " Max {$max}.";
            }
            $lines[] = $line;

            if (in_array($field->type(), ['grid', 'group'])) {
                $lines[] = $this->describe($field->fieldtype()->fields(), false, $depth + 1);
            }
            foreach ($this->sets($field) as $set => $config) {
                $help = strip_tags((string) ($config['instructions'] ?? ''));
                $lines[] = "{$pad}    * block \"{$set}\": ".$this->label($config['display'] ?? $set).($help ? " — {$help}" : '');
            }
        }

        return implode("\n", array_filter($lines));
    }

    /** Full field list of the given block types, wherever they occur in the blueprint. */
    public function describeBlocks(Fields $fields, array $types, array &$found = []): array
    {
        foreach ($this->editable($fields) as $field) {
            foreach ($this->sets($field) as $set => $config) {
                $inner = $field->fieldtype()->fields($set);
                if (in_array($set, $types) && ! isset($found[$set])) {
                    $found[$set] = "Block \"{$set}\" (".$this->label($config['display'] ?? $set).") in field {$field->handle()}:\n".($this->describe($inner, false, 1) ?: '  (no fields)');
                }
                if (count($found) < count($types)) {
                    $this->describeBlocks($inner, array_diff($types, [$set]), $found);
                }
            }
            if (in_array($field->type(), ['grid', 'group'])) {
                $this->describeBlocks($field->fieldtype()->fields(), $types, $found);
            }
        }

        return $found;
    }

    private function typeName(Field $field): string
    {
        return match ($field->type()) {
            'replicator' => 'blocks',
            'grid' => 'rows',
            'bard' => $this->sets($field) ? 'rich text: list of {"html": "..."} and {"type": "<block>", ...}' : 'rich text: html string',
            'assets' => 'asset path',
            'entries' => 'entry id',
            'terms' => 'term slug',
            'link' => 'link: "entry::<id>", "/path", "https://…", "mailto:…" or "tel:…"',
            default => $field->type(),
        };
    }

    public function label($label): string
    {
        return strip_tags((string) __($label));
    }

    public function sets(Field $field): array
    {
        if (! in_array($field->type(), ['replicator', 'bard'])) {
            return [];
        }

        return collect($field->fieldtype()->flattenedSetsConfig())->reject(fn ($set) => $set['hide'] ?? false)->all();
    }

    private function options(Field $field): array
    {
        if (! in_array($field->type(), ['select', 'radio', 'button_group', 'checkboxes'])) {
            return [];
        }

        return collect($field->get('options') ?? [])->mapWithKeys(function ($label, $key) use ($field) {
            if (is_array($label) && array_key_exists('key', $label)) {
                return [$label['key'] => $label['value'] ?? $label['key']];
            }

            return array_is_list($field->get('options')) ? [$label => $label] : [$key => $label ?? $key];
        })->all();
    }

    // ---------------------------------------------------------------- simplify

    public function simplifyAll(Fields $fields, array $data, bool $top = false): array
    {
        $out = [];

        foreach ($this->editable($fields, $top) as $handle => $field) {
            $value = $this->simplify($field, $data[$handle] ?? null);
            if ($value !== null && $value !== '' && $value !== []) {
                $out[$handle] = $value;
            }
        }

        return $out;
    }

    public function simplify(Field $field, $value)
    {
        if ($value === null) {
            return null;
        }

        return match ($field->type()) {
            'replicator' => array_map(fn ($row) => $this->simplifyBlock($field, (array) $row), array_values((array) $value)),
            'grid' => array_map(fn ($row) => array_filter(['id' => $row['id'] ?? null], fn ($v) => $v !== null)
                + $this->simplifyAll($field->fieldtype()->fields(), (array) $row), array_values((array) $value)),
            'group' => $this->simplifyAll($field->fieldtype()->fields(), (array) $value),
            'bard' => $this->simplifyBard($field, $value),
            default => $value,
        };
    }

    private function simplifyBlock(Field $field, array $row): array
    {
        $type = $row['type'] ?? '';
        $base = ['id' => $row['id'] ?? null, 'type' => $type];

        if (($row['enabled'] ?? true) === false) {
            $base['hidden'] = true;
        }
        if (! isset($field->fieldtype()->flattenedSetsConfig()[$type])) {
            return $base + ['note' => 'unknown block, leave as is'];
        }

        return $base + $this->simplifyAll($field->fieldtype()->fields($type), $row);
    }

    private function simplifyBard(Field $field, $value)
    {
        $hasSets = (bool) $this->sets($field);

        if (is_string($value)) {
            return $hasSets ? [['html' => $value]] : $value;
        }

        $parts = [];
        foreach ($this->bardParts($value) as $part) {
            $parts[] = isset($part['set'])
                ? $this->simplifyBlock($field, ['id' => $part['set']['attrs']['id'] ?? null, 'enabled' => $part['set']['attrs']['enabled'] ?? true] + ($part['set']['attrs']['values'] ?? []))
                : ['html' => $this->toHtml($field, $part['nodes'])];
        }

        return $hasSets ? $parts : ($parts[0]['html'] ?? '');
    }

    private function bardParts($nodes): array
    {
        $parts = [];
        $text = [];
        foreach ((array) $nodes as $node) {
            if (($node['type'] ?? null) === 'set') {
                if ($text) {
                    $parts[] = ['nodes' => $text];
                }
                $text = [];
                $parts[] = ['set' => $node];
            } else {
                $text[] = $node;
            }
        }
        if ($text) {
            $parts[] = ['nodes' => $text];
        }

        return $parts;
    }

    private function toHtml(Field $field, array $nodes): string
    {
        return (new Augmentor($field->fieldtype()))->renderProsemirrorToHtml(['type' => 'doc', 'content' => $nodes]);
    }

    // ------------------------------------------------------------------ expand

    /** Turns simple values back into stored data. Parts that did not change keep their stored form. */
    public function expandAll(Fields $fields, array $simple, array $stored, string $path = '', bool $top = false, bool $new = false): array
    {
        $editable = $this->editable($fields, $top);
        $out = $stored;

        foreach (array_diff(array_keys($simple), array_keys($editable), ['id', 'type', 'hidden']) as $unknown) {
            $this->problems[] = "{$path}{$unknown}: this field does not exist here. Existing fields: ".implode(', ', array_keys($editable)).'.';
        }

        foreach ($editable as $handle => $field) {
            if (array_key_exists($handle, $simple)) {
                $value = $this->expand($field, $simple[$handle], $stored[$handle] ?? null, $path.$handle);
                if ($value === null) {
                    unset($out[$handle]);
                } else {
                    $out[$handle] = $value;
                }
            } elseif ($new) {
                if (($default = $field->get('default')) !== null && ! isset($out[$handle])) {
                    $out[$handle] = $default;
                }
            } else {
                unset($out[$handle]);
            }
        }

        return $out;
    }

    public function expand(Field $field, $value, $stored, string $path)
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }
        if ($stored !== null && $value === $this->simplify($field, $stored)) {
            return $stored;
        }

        $type = $field->type();

        return match (true) {
            $type === 'replicator' => $this->expandBlocks($field, $value, $stored, $path),
            $type === 'grid' => $this->expandRows($field, $value, $stored, $path),
            $type === 'group' => is_array($value) ? $this->expandAll($field->fieldtype()->fields(), $value, (array) $stored, $path.'.', false, ! $stored) : $this->fail($path, 'must be an object'),
            $type === 'bard' => $this->expandBard($field, $value, $stored, $path),
            $type === 'assets' => $this->expandAssets($field, $value, $path),
            $type === 'entries' => $this->expandEntries($field, $value, $path),
            $type === 'terms' => $this->expandTerms($field, $value, $path),
            $type === 'link' => $this->expandLink($value, $path),
            $type === 'toggle' => is_bool($value) ? $value : $this->fail($path, 'must be true or false'),
            in_array($type, ['integer', 'range']) => is_numeric($value) ? (int) $value : $this->fail($path, 'must be a number'),
            $type === 'float' => is_numeric($value) ? (float) $value : $this->fail($path, 'must be a number'),
            in_array($type, ['text', 'textarea', 'markdown', 'slug', 'video', 'color', 'time', 'date']) => is_scalar($value) ? $this->cleanText((string) $value) : $this->fail($path, 'must be text'),
            in_array($type, ['list', 'taggable']) => $this->expandList($value, $path),
            in_array($type, ['select', 'radio', 'button_group', 'checkboxes']) => $this->expandOptions($field, $value, $path),
            default => $value,
        };
    }

    private function expandBlocks(Field $field, $value, $stored, string $path): ?array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return $this->fail($path, 'must be a list of blocks');
        }

        $old = collect((array) $stored)->keyBy(fn ($row) => $row['id'] ?? '');

        return array_map(function ($row, $i) use ($field, $old, $path) {
            return $this->expandBlock($field, $row, is_array($row) && ! empty($row['id']) ? $old->get($row['id']) : null, "{$path}.{$i}");
        }, $value, array_keys($value));
    }

    private function expandBlock(Field $field, $row, ?array $old, string $path): ?array
    {
        if (! is_array($row) || ! is_string($row['type'] ?? null)) {
            return $this->fail($path, 'every block needs a "type"');
        }
        if ($old && $row === $this->simplifyBlock($field, $old)) {
            return $old;
        }

        $sets = $this->sets($field);
        $type = $row['type'];

        if (! isset($sets[$type])) {
            return $this->fail($path, "block \"{$type}\" does not exist. Existing blocks: ".implode(', ', array_keys($sets)));
        }
        if ($old && ($old['type'] ?? null) !== $type) {
            $old = null;
            unset($row['id']);
        }

        $fields = $field->fieldtype()->fields($type);
        $values = $this->expandAll($fields, $row, $old ?? [], $path.'.', false, ! $old);

        return ['id' => $old['id'] ?? Str::random(8), 'type' => $type, 'enabled' => ! ($row['hidden'] ?? false)]
            + collect($values)->except(['id', 'type', 'enabled'])->all();
    }

    private function expandRows(Field $field, $value, $stored, string $path): ?array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return $this->fail($path, 'must be a list of rows');
        }

        $stored = array_values((array) $stored);
        $old = collect($stored)->filter(fn ($row) => isset($row['id']))->keyBy('id');

        return array_map(function ($row, $i) use ($field, $old, $stored, $path) {
            if (! is_array($row)) {
                return $this->fail("{$path}.{$i}", 'must be an object');
            }
            $before = isset($row['id']) ? $old->get($row['id']) : ($old->isEmpty() ? ($stored[$i] ?? null) : null);

            return ['id' => $before['id'] ?? Str::random(8)]
                + $this->expandAll($field->fieldtype()->fields(), $row, $before ?? [], "{$path}.{$i}.", false, ! $before);
        }, $value, array_keys($value));
    }

    private function expandBard(Field $field, $value, $stored, string $path)
    {
        if (is_string($value)) {
            $value = [['html' => $value]];
        }
        if (! is_array($value) || ! array_is_list($value)) {
            return $this->fail($path, 'must be html or a list of {"html"} and blocks');
        }

        $oldSets = $oldText = [];
        if (is_array($stored)) {
            foreach ($this->bardParts($stored) as $part) {
                if (isset($part['set'])) {
                    $oldSets[$part['set']['attrs']['id'] ?? ''] = $part['set'];
                } else {
                    $oldText[$this->toHtml($field, $part['nodes'])] = $part['nodes'];
                }
            }
        }

        $nodes = [];
        foreach ($value as $i => $part) {
            if (is_array($part) && array_key_exists('html', $part)) {
                $html = (string) $part['html'];
                array_push($nodes, ...($oldText[$html] ?? $this->fromHtml($field, $html, "{$path}.{$i}")));

                continue;
            }

            $old = is_array($part) ? ($oldSets[$part['id'] ?? ''] ?? null) : null;
            $flat = $old ? ['id' => $old['attrs']['id'], 'enabled' => $old['attrs']['enabled'] ?? true] + $old['attrs']['values'] : null;
            if ($row = $this->expandBlock($field, $part, $flat, "{$path}.{$i}")) {
                $nodes[] = $flat === $row ? $old : ['type' => 'set', 'attrs' => [
                    'id' => $row['id'],
                    'enabled' => $row['enabled'] ?? true,
                    'values' => collect($row)->except(['id', 'enabled'])->all(),
                ]];
            }
        }

        // Fields that store html keep doing so.
        if (is_string($stored) || $field->get('save_html')) {
            return $this->toHtml($field, $nodes);
        }

        return $nodes;
    }

    private function fromHtml(Field $field, string $html, string $path): array
    {
        if (trim($html) === '') {
            return [];
        }
        if ($html === strip_tags($html)) {
            $html = collect(preg_split('/\n\s*\n/', trim($html)))->map(fn ($p) => '<p>'.nl2br($p, false).'</p>')->implode('');
        }
        $html = preg_replace('/<(script|style|iframe|object)\b.*?<\/\1\s*>/is', '', $html);

        $doc = json_decode(json_encode((new Augmentor($field->fieldtype()))->renderHtmlToProsemirror($html)), true);

        return $this->cleanNodes($doc['content'] ?? [], $path);
    }

    private function cleanNodes(array $nodes, string $path): array
    {
        return array_map(function ($node) use ($path) {
            foreach ($node['marks'] ?? [] as $mark) {
                if (($mark['type'] ?? '') === 'link') {
                    $this->expandLink(str_replace('statamic://', '', (string) ($mark['attrs']['href'] ?? '')), $path);
                }
            }
            if (isset($node['content'])) {
                $node['content'] = $this->cleanNodes($node['content'], $path);
            }

            return $node;
        }, $nodes);
    }

    private function expandAssets(Field $field, $value, string $path)
    {
        $container = $field->get('container') ?? $field->fieldtype()->config('container');
        $paths = array_values((array) $value);

        foreach ($paths as $asset) {
            if (! is_string($asset) || in_array($container, $this->excludedContainers) || ! Asset::find("{$container}::{$asset}")) {
                $this->fail($path, 'the file "'.(is_string($asset) ? $asset : '?').'" does not exist. Use list_assets to find existing files, or leave this field out');
            }
        }

        return (int) $field->get('max_files') === 1 ? $this->single($paths, $path) : $paths;
    }

    private function expandEntries(Field $field, $value, string $path)
    {
        $ids = array_values((array) $value);
        $allowed = (array) $field->get('collections');

        foreach ($ids as $id) {
            $entry = is_string($id) ? Entry::find($id) : null;
            if (! $entry || in_array($entry->collectionHandle(), $this->excludedCollections) || ($allowed && ! in_array($entry->collectionHandle(), $allowed))) {
                $this->fail($path, 'entry "'.(is_string($id) ? $id : '?').'" does not exist'.($allowed ? ' in '.implode(', ', $allowed) : '').'. Use list_content to find ids');
            }
        }

        return (int) $field->get('max_items') === 1 ? $this->single($ids, $path) : $ids;
    }

    private function expandTerms(Field $field, $value, string $path)
    {
        $taxonomies = (array) $field->get('taxonomies');
        $terms = array_values((array) $value);

        foreach ($terms as $term) {
            $id = is_string($term) && ! str_contains($term, '::') && count($taxonomies) === 1 ? "{$taxonomies[0]}::{$term}" : $term;
            if (! is_string($id) || ! Term::find($id)) {
                $this->fail($path, 'term "'.(is_string($term) ? $term : '?').'" does not exist. Use list_content with a taxonomy to find slugs');
            }
        }

        return (int) $field->get('max_items') === 1 ? $this->single($terms, $path) : $terms;
    }

    private function expandLink($value, string $path)
    {
        if (is_string($value) && preg_match('/^entry::(.+)$/', $value, $m)) {
            return Entry::find($m[1]) ? $value : $this->fail($path, "the linked entry \"{$m[1]}\" does not exist");
        }
        if (is_string($value) && preg_match('/^(asset::|@child$|\/(?!\/)|#|https?:\/\/|mailto:|tel:)/i', $value)) {
            return $value;
        }

        return $this->fail($path, 'is not a valid link');
    }

    private function expandOptions(Field $field, $value, string $path)
    {
        $options = $this->options($field);
        $multiple = $field->type() === 'checkboxes' || $field->get('multiple');

        foreach ((array) $value as $choice) {
            if (! is_scalar($choice) || (! array_key_exists((string) $choice, $options) && ! $field->get('taggable'))) {
                $this->fail($path, 'must be one of: '.implode(', ', array_keys($options)));
            }
        }

        return $multiple ? array_values((array) $value) : (is_array($value) ? $this->single($value, $path) : $value);
    }

    private function expandList($value, string $path): ?array
    {
        if (! is_array($value) || collect($value)->contains(fn ($v) => ! is_scalar($v))) {
            return $this->fail($path, 'must be a list of texts');
        }

        return array_values(array_map(fn ($v) => $this->cleanText((string) $v), $value));
    }

    private function single(array $values, string $path)
    {
        return count($values) > 1 ? $this->fail($path, 'allows only one value') : ($values[0] ?? null);
    }

    private function cleanText(string $value): string
    {
        return preg_replace('/<(script|style|iframe|object)\b.*?<\/\1\s*>/is', '', $value);
    }

    private function fail(string $path, string $message)
    {
        $this->problems[] = "{$path}: {$message}.";

        return null;
    }

    public function throwProblems(): void
    {
        if ($problems = $this->problems) {
            $this->problems = [];
            throw ContentProblem::list($problems);
        }
    }
}
