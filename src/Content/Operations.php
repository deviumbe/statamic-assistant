<?php

namespace Devium\Assistant\Content;

/** Applies small edits to the simple form of an entry. */
class Operations
{
    public static function apply(array $data, array $operations): array
    {
        foreach ($operations as $n => $op) {
            if (! is_array($op) || ! is_string($op['path'] ?? null) || $op['path'] === '') {
                throw new ContentProblem('Operation '.($n + 1).': "path" is missing.');
            }

            $keys = explode('.', $op['path']);
            $where = "Operation ".($n + 1)." ({$op['path']})";

            match ($op['op'] ?? null) {
                'set' => self::at($data, $keys, $where, true, fn (&$value) => $value = $op['value'] ?? null),
                'replace_text' => self::at($data, $keys, $where, false, function (&$value) use ($op, $where) {
                    $find = (string) ($op['find'] ?? '');
                    if (! is_string($value) || $find === '' || ! str_contains($value, $find)) {
                        throw new ContentProblem("{$where}: the text to replace was not found literally.");
                    }
                    $value = str_replace($find, (string) ($op['replace'] ?? ''), $value);
                }),
                'insert' => self::at($data, $keys, $where, true, function (&$list) use ($op, $where) {
                    $list ??= [];
                    if (is_string($list)) {
                        $list = [['html' => $list]];
                    }
                    if (! is_array($op['value'] ?? null)) {
                        throw new ContentProblem("{$where}: \"value\" must be a block or row.");
                    }
                    array_splice($list, self::position($list, $op['after'] ?? 'end', $where), 0, [collect($op['value'])->except('id')->all()]);
                }),
                'move' => self::at($data, $keys, $where, false, function (&$list) use ($op, $where) {
                    $from = self::index((array) $list, (string) ($op['id'] ?? ''), $where);
                    [$item] = array_splice($list, $from, 1);
                    array_splice($list, self::position($list, $op['after'] ?? 'end', $where), 0, [$item]);
                }),
                'remove' => self::at($data, $keys, $where, false, function (&$list) use ($op, $where) {
                    array_splice($list, self::index((array) $list, (string) ($op['id'] ?? ''), $where), 1);
                }),
                default => throw new ContentProblem("{$where}: unknown op. Use set, replace_text, insert, move or remove."),
            };
        }

        return $data;
    }

    private static function at(array &$data, array $keys, string $where, bool $create, callable $do): void
    {
        $ref = &$data;
        foreach ($keys as $i => $key) {
            if (! is_array($ref)) {
                throw new ContentProblem("{$where}: \"{$key}\" was not found.");
            }
            if ($ref !== [] && array_is_list($ref)) {
                $key = self::index($ref, $key, $where);
            } elseif (! array_key_exists($key, $ref)) {
                if (! $create || $i < count($keys) - 1) {
                    throw new ContentProblem("{$where}: \"{$key}\" was not found or is empty. Read the content again for the right path.");
                }
                $ref[$key] = null;
            }
            $ref = &$ref[$key];
        }
        $do($ref);
    }

    private static function position(array $list, $after, string $where): int
    {
        return match ($after) {
            'start' => 0,
            'end', null, '' => count($list),
            default => self::index($list, (string) $after, $where) + 1,
        };
    }

    private static function index(array $list, string $key, string $where): int
    {
        foreach ($list as $i => $item) {
            if (is_array($item) && isset($item['id']) && (string) $item['id'] === $key) {
                return $i;
            }
        }
        if (ctype_digit($key) && isset($list[(int) $key])) {
            return (int) $key;
        }

        throw new ContentProblem("{$where}: no item with id or position \"{$key}\".");
    }
}
