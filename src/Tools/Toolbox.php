<?php

namespace Devium\Assistant\Tools;

use Devium\Assistant\Connection\Redactor;
use Devium\Assistant\Content\ContentProblem;
use Devium\Assistant\Content\Editor;
use Illuminate\Support\Str;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Taxonomy;

/** Everything the AI is able to do. There is no tool to publish, delete, or reach users, forms or settings. */
class Toolbox
{
    public array $changes = [];

    public function __construct(private Editor $editor, private $user, private array $excludedContainers = [])
    {
    }

    public function definitions(): array
    {
        $string = fn ($d) => ['type' => 'string', 'description' => $d];
        $operations = ['type' => 'array', 'description' => 'Edits, applied in order. "path" points into the content as returned by the read tool: field handles, block ids and row ids joined by dots, e.g. "page_builder.a1B2c3D4.heading" or "body.0.html".', 'items' => [
            'type' => 'object',
            'properties' => [
                'op' => ['type' => 'string', 'enum' => ['set', 'replace_text', 'insert', 'move', 'remove'], 'description' => 'set: new value for a field (null empties it). replace_text: literal find/replace inside one text. insert: add a block or row to the list at path. move/remove: an item of the list at path.'],
                'path' => $string('Path to the field, or to the list for insert, move and remove.'),
                'value' => ['description' => 'For set: the new value. For insert: the block {"type": "...", fields…} or the row {fields…}.'],
                'find' => $string('For replace_text.'),
                'replace' => $string('For replace_text.'),
                'id' => $string('For move and remove: id of the item.'),
                'after' => $string('For insert and move: id of the item it comes after, or "start" or "end".'),
            ],
            'required' => ['op', 'path'],
        ]];
        $summary = $string('One short sentence for the user, in their language, describing the change.');
        $tool = fn ($name, $description, $properties, $required = []) => ['name' => $name, 'description' => $description, 'input_schema' => ['type' => 'object', 'properties' => (object) $properties, 'required' => $required]];

        return [
            $tool('search_content', 'Finds a text in all entries and globals this user may see. Returns where it is found, with paths. Use it to find the page or text a user means.', ['query' => $string('Words or an exact phrase.'), 'collection' => $string('Optional collection handle.')], ['query']),
            $tool('list_content', 'Lists the entries of a collection or the terms of a taxonomy, with ids.', ['collection' => $string('Collection handle.'), 'taxonomy' => $string('Taxonomy handle.')]),
            $tool('get_entry', 'Reads one entry in full, including unpublished changes. Always read before editing.', ['id' => $string('Entry id.')], ['id']),
            $tool('get_global', 'Reads site-wide texts and settings.', ['handle' => $string('Global handle.')], ['handle']),
            $tool('get_fields', 'Shows which fields and blocks a collection or global has. Pass "blocks" for the fields inside those blocks; required before you insert a block type you have not seen.', ['collection' => $string('Collection handle.'), 'global' => $string('Global handle.'), 'blocks' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Block types to describe in full.']]),
            $tool('list_assets', 'Lists existing images and files that can be used in asset fields.', ['query' => $string('Part of the file name or alt text.')]),
            $tool('edit_entry', 'Changes an entry. Never goes live by itself: the result says whether it became a draft or a proposal the user has to apply.', ['id' => $string('Entry id.'), 'operations' => $operations, 'summary' => $summary], ['id', 'operations', 'summary']),
            $tool('edit_global', 'Proposes a change to site-wide content. The user has to apply it.', ['handle' => $string('Global handle.'), 'operations' => $operations, 'summary' => $summary], ['handle', 'operations', 'summary']),
            $tool('create_entry', 'Creates an unpublished draft entry. Call get_fields first.', [
                'collection' => $string('Collection handle.'), 'title' => $string('Title.'),
                'fields' => ['type' => 'object', 'description' => 'Values by field handle, in the form described by get_fields. Blocks need no id.'],
                'slug' => $string('Optional, made from the title otherwise.'), 'parent' => $string('Optional id of the parent page.'),
                'date' => $string('Optional YYYY-MM-DD, for dated collections.'), 'blueprint' => $string('Optional, if the collection has more than one.'), 'summary' => $summary,
            ], ['collection', 'title', 'fields', 'summary']),
        ];
    }

    /** @return array{0: string, 1: bool} result and whether it is an error */
    public function run(string $name, array $in): array
    {
        try {
            $result = match ($name) {
                'search_content' => $this->search((string) ($in['query'] ?? ''), $in['collection'] ?? null),
                'list_content' => $this->list($in['collection'] ?? null, $in['taxonomy'] ?? null),
                'get_entry' => $this->readEntry((string) ($in['id'] ?? '')),
                'get_global' => $this->readGlobal((string) ($in['handle'] ?? '')),
                'get_fields' => $this->fields($in),
                'list_assets' => $this->assets((string) ($in['query'] ?? '')),
                'edit_entry' => $this->report($this->editor->editEntry((string) ($in['id'] ?? ''), (array) ($in['operations'] ?? []), (string) ($in['summary'] ?? ''))),
                'edit_global' => $this->report($this->editor->editGlobal((string) ($in['handle'] ?? ''), (array) ($in['operations'] ?? []), (string) ($in['summary'] ?? ''))),
                'create_entry' => $this->report($this->editor->createEntry(
                    (string) ($in['collection'] ?? ''), (string) ($in['title'] ?? ''), (array) ($in['fields'] ?? []), (string) ($in['summary'] ?? ''),
                    $in['slug'] ?? null, $in['parent'] ?? null, $in['date'] ?? null, $in['blueprint'] ?? null,
                )),
                default => throw new ContentProblem("Unknown tool \"{$name}\"."),
            };

            return [Redactor::cleanKnown(is_string($result) ? $result : json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), false];
        } catch (ContentProblem $e) {
            return ["Not saved.\n".$e->getMessage(), true];
        } catch (\Throwable $e) {
            Redactor::report($e);

            return ['Not saved. An unexpected error occurred. Do not retry the same call more than once; tell the user if it keeps failing.', true];
        }
    }

    private function report(array $change): array
    {
        $this->changes[] = $change;

        return [
            'result' => match ($change['mode']) {
                'working_copy' => 'Saved as an unpublished version. Visitors still see the old one until the user publishes it.',
                'draft' => 'Saved in this unpublished draft.',
                'created' => 'Created as an unpublished draft.',
                'proposal' => 'NOT saved yet. The user sees the change and has to click Apply; it is then live immediately.',
            },
            'id' => $change['target'],
            'changed' => collect($change['diff'])->map(fn ($d) => $d['label'].(isset($d['kind']) ? " ({$d['kind']})" : ''))->take(40)->all(),
        ];
    }

    private function status($entry): string
    {
        return $entry->status().($entry->hasWorkingCopy() ? ', has unpublished changes' : '');
    }

    private function readEntry(string $id): array
    {
        $entry = $this->editor->entry($id);
        $current = $entry->fromWorkingCopy();

        return [
            'id' => $entry->id(), 'collection' => $entry->collectionHandle(), 'url' => $entry->url(), 'status' => $this->status($entry),
            'may_edit' => $this->user->can('edit', $entry),
            'fields' => $this->editor->map()->simplifyAll($this->editor->fieldsOf($entry), $current->data()->all(), true),
        ];
    }

    private function readGlobal(string $handle): array
    {
        $set = $this->editor->globalSet($handle);

        return ['handle' => $handle, 'fields' => $this->editor->map()->simplifyAll($this->editor->fieldsOf($set), $set->data()->all(), true)];
    }

    private function fields(array $in): string
    {
        if ($handle = $in['global'] ?? null) {
            $all = [$this->editor->globalSet($handle)->blueprint()];
        } else {
            $collection = $this->editor->collections()[$in['collection'] ?? ''] ?? throw new ContentProblem('Pass an existing collection or global. Collections: '.implode(', ', array_keys($this->editor->collections())));
            $all = $collection->entryBlueprints()->all();
        }

        return collect($all)->map(function ($blueprint) use ($in, $all) {
            $fields = $blueprint->fields();
            $head = count($all) > 1 ? "Blueprint {$blueprint->handle()}:\n" : '';
            if ($types = array_filter((array) ($in['blocks'] ?? []), 'is_string')) {
                $found = $this->editor->map()->describeBlocks($fields, $types);
                $missing = array_diff($types, array_keys($found));

                return $head.implode("\n\n", $found).($missing ? "\n\nThese blocks do not exist: ".implode(', ', $missing) : '');
            }

            return $head.$this->editor->map()->describe($fields, true);
        })->implode("\n\n");
    }

    private function list(?string $collection, ?string $taxonomy): array
    {
        if ($taxonomy) {
            $found = Taxonomy::findByHandle($taxonomy);
            if (! $found || ! $this->user->can('view', $found)) {
                throw new ContentProblem("Taxonomy \"{$taxonomy}\" does not exist or this user may not see it.");
            }

            return $found->queryTerms()->limit(200)->get()->map(fn ($t) => ['slug' => $t->slug(), 'title' => $t->title()])->values()->all();
        }

        $found = $this->editor->collections()[$collection ?? ''] ?? throw new ContentProblem('Collections: '.implode(', ', array_keys($this->editor->collections())));

        return $found->queryEntries()->limit(200)->get()->filter(fn ($e) => $this->user->can('view', $e))
            ->map(fn ($e) => ['id' => $e->id(), 'title' => $e->value('title'), 'url' => $e->url(), 'status' => $this->status($e)])->values()->all();
    }

    private function search(string $query, ?string $only): array
    {
        $query = trim($query);
        if ($query === '') {
            throw new ContentProblem('Pass a query.');
        }

        $hits = [];
        $map = $this->editor->map();
        $words = array_filter(preg_split('/\s+/', mb_strtolower($query)), fn ($w) => mb_strlen($w) > 2) ?: [mb_strtolower($query)];

        $scan = function (array $source, array $fields) use (&$hits, $query, $words) {
            $exact = $loose = [];
            $haystack = '';
            foreach ($this->leaves($fields) as [$path, $text]) {
                $plain = html_entity_decode(strip_tags($text), ENT_QUOTES);
                $haystack .= ' '.mb_strtolower($plain);
                if (($at = mb_stripos($plain, $query)) !== false) {
                    $exact[] = ['path' => $path, 'text' => trim(mb_substr($plain, max(0, $at - 60), mb_strlen($query) + 140))];
                }
            }
            $title = mb_strtolower((string) ($source['title'] ?? ''));
            $matched = count(array_filter($words, fn ($w) => str_contains($haystack, $w)));
            $score = ($exact ? 100 : 0) + (str_contains($title, mb_strtolower($query)) ? 100 : 0) + 20 * count(array_filter($words, fn ($w) => str_contains($title, $w)));
            if ($exact || $score || $matched === count($words)) {
                $hits[] = ['score' => $score] + $source + ['matches' => array_slice($exact, 0, 5)];
            }
        };

        foreach ($this->editor->collections() as $handle => $collection) {
            if ($only && $only !== $handle) {
                continue;
            }
            foreach ($collection->queryEntries()->get() as $entry) {
                if ($this->user->can('view', $entry)) {
                    $scan(
                        ['entry' => $entry->id(), 'title' => $entry->value('title'), 'collection' => $handle, 'url' => $entry->url()],
                        $map->simplifyAll($this->editor->fieldsOf($entry), $entry->fromWorkingCopy()->data()->all(), true)
                    );
                }
            }
        }
        if (! $only) {
            foreach ($this->editor->globals() as $handle => $global) {
                $set = $this->editor->globalSet($handle);
                $scan(['global' => $handle, 'title' => $global->title()], $map->simplifyAll($this->editor->fieldsOf($set), $set->data()->all(), true));
            }
        }

        $total = count($hits);
        $hits = collect($hits)->sortByDesc('score')->take(25)->map(fn ($h) => collect($h)->except('score')->all())->values()->all();

        return ['found' => $total, 'shown' => count($hits), 'results' => $hits];
    }

    private function leaves(array $data, string $prefix = ''): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            $path = $prefix.(is_array($value) && isset($value['id']) && is_int($key) ? $value['id'] : $key);
            if (is_array($value)) {
                array_push($out, ...$this->leaves($value, $path.'.'));
            } elseif (is_string($value) && ! in_array($key, ['id', 'type'], true)) {
                $out[] = [$path, $value];
            }
        }

        return $out;
    }

    private function assets(string $query): array
    {
        return AssetContainer::all()
            ->reject(fn ($c) => in_array($c->handle(), $this->excludedContainers))
            ->filter(fn ($c) => $c->accessible() && $this->user->can('view', $c))
            ->flatMap(fn ($c) => $c->queryAssets()->get()
                ->filter(fn ($a) => $query === '' || Str::contains($a->path().' '.$a->get('alt'), $query, true))
                ->map(fn ($a) => array_filter(['container' => $c->handle(), 'path' => $a->path(), 'alt' => $a->get('alt')])))
            ->take(150)->values()->all();
    }
}
