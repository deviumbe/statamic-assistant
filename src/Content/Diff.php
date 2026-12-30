<?php

namespace Devium\Assistant\Content;

use Statamic\Fields\Field;
use Statamic\Fields\Fields;

/** Describes a change for people: which field, the old text and the new text. */
class Diff
{
    private array $rows = [];

    public function __construct(private FieldMap $map)
    {
    }

    public function between(Fields $fields, array $before, array $after, bool $top = true): array
    {
        $this->rows = [];
        $this->fields($fields, $this->map->simplifyAll($fields, $before, $top), $this->map->simplifyAll($fields, $after, $top), [], $top);

        return $this->rows;
    }

    private function fields(Fields $fields, array $a, array $b, array $trail, bool $top = false): void
    {
        foreach ($this->map->editable($fields, $top) as $handle => $field) {
            $old = $a[$handle] ?? null;
            $new = $b[$handle] ?? null;
            if ($old !== $new) {
                $this->field($field, $old, $new, [...$trail, $this->map->label($field->display())]);
            }
        }
    }

    private function field(Field $field, $old, $new, array $trail): void
    {
        $type = $field->type();

        if ($type === 'group') {
            $this->fields($field->fieldtype()->fields(), (array) $old, (array) $new, $trail);
        } elseif ($type === 'grid' || $type === 'replicator' || ($type === 'bard' && $this->map->sets($field) && is_array($old ?? []) && is_array($new ?? []))) {
            $this->items($field, (array) $old, (array) $new, $trail);
        } elseif (! (($old ?? false) === false && ($new ?? false) === false)) { // "off" and "not set" mean the same
            $this->rows[] = ['label' => implode(' › ', $trail), 'old' => $this->text($old), 'new' => $this->text($new)];
        }
    }

    private function items(Field $field, array $old, array $new, array $trail): void
    {
        $key = fn ($item, $i) => $item['id'] ?? (isset($item['html']) ? "html-{$i}" : "row-{$i}");
        $a = collect($old)->keyBy($key);
        $b = collect($new)->keyBy($key);

        foreach ($a as $id => $item) {
            if (! $b->has($id)) {
                $this->rows[] = ['label' => implode(' › ', [...$trail, $this->name($field, $item)]), 'old' => $this->itemText($field, $item), 'new' => null, 'kind' => 'removed'];
            }
        }
        foreach ($b as $id => $item) {
            $label = [...$trail, $this->name($field, $item)];
            if (! $a->has($id)) {
                $this->rows[] = ['label' => implode(' › ', $label), 'old' => null, 'new' => $this->itemText($field, $item), 'kind' => 'added'];
            } elseif ($a[$id] !== $item) {
                if (isset($item['html'])) {
                    $this->rows[] = ['label' => implode(' › ', $trail), 'old' => $this->text($a[$id]), 'new' => $this->text($item)];
                } else {
                    $fields = $field->type() === 'grid' ? $field->fieldtype()->fields() : $field->fieldtype()->fields($item['type']);
                    if (($a[$id]['hidden'] ?? false) !== ($item['hidden'] ?? false)) {
                        $this->rows[] = ['label' => implode(' › ', $label), 'old' => null, 'new' => null, 'kind' => ($item['hidden'] ?? false) ? 'hidden' : 'shown'];
                    }
                    $this->fields($fields, $a[$id], $item, $label);
                }
            }
        }

        $common = fn ($x, $y) => $x->keys()->filter(fn ($k) => $y->has($k))->values()->all();
        if ($common($a, $b) !== $common($b, $a)) {
            $this->rows[] = ['label' => implode(' › ', $trail), 'old' => null, 'new' => $b->map(fn ($i) => $this->name($field, $i))->implode(', '), 'kind' => 'moved'];
        }
    }

    private function name(Field $field, array $item): string
    {
        $set = isset($item['type']) ? $this->map->label($this->map->sets($field)[$item['type']]['display'] ?? $item['type']) : null;
        $fields = $field->type() === 'grid' ? $field->fieldtype()->fields() : (isset($item['type']) ? $field->fieldtype()->fields($item['type']) : null);
        $title = $fields?->all()->filter(fn ($f) => in_array($f->type(), ['text', 'textarea']))->map(fn ($f, $h) => $item[$h] ?? null)
            ->first(fn ($v) => is_string($v) && trim($v) !== '' && mb_strlen($v) < 70);

        return trim(($set ?? '').($title ? ($set ? ' “'.strip_tags($title).'”' : strip_tags($title)) : '')) ?: '…';
    }

    /** Only the words of a block, not its settings. */
    private function itemText(Field $field, array $item): ?string
    {
        if (isset($item['html'])) {
            return $this->text($item['html']);
        }
        $inner = $field->type() === 'grid' ? $field->fieldtype()->fields() : $field->fieldtype()->fields($item['type']);

        return $inner->all()->map(function ($f, $handle) use ($item) {
            $value = $item[$handle] ?? null;

            return match (true) {
                $value === null => null,
                in_array($f->type(), ['text', 'textarea', 'markdown', 'list']) => $this->text($value),
                $f->type() === 'bard' && is_string($value) => $this->text($value),
                in_array($f->type(), ['bard', 'grid', 'replicator']) => collect($value)->map(fn ($v) => $this->itemText($f, $v))->filter()->implode("\n"),
                default => null,
            };
        })->filter()->implode("\n") ?: null;
    }

    private function text($value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_bool($value)) {
            return $value ? '✓' : '✗';
        }
        if (is_array($value)) {
            $value = collect($value)->except(['id', 'type', 'hidden'])->map(fn ($v) => $this->text($v))->filter()->implode("\n");
        }
        $value = preg_replace('/<\/(p|h\d|li|blockquote|tr)>/i', "\n", (string) $value);

        return trim(html_entity_decode(strip_tags($value), ENT_QUOTES)) ?: null;
    }
}
