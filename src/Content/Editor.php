<?php

namespace Devium\Assistant\Content;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Site;
use Statamic\Fields\Fields;

/**
 * The only place that writes content. Rules:
 * - nothing is ever published here;
 * - a live entry with revisions gets a working copy;
 * - live content without revisions only gets a proposal that a person applies.
 */
class Editor
{
    public function __construct(private $user, private FieldMap $map, private array $excludedCollections = [], private array $excludedGlobals = [])
    {
    }

    public function map(): FieldMap
    {
        return $this->map;
    }

    // -------------------------------------------------------------- permission

    public function collections(): array
    {
        return Collection::all()
            ->reject(fn ($c) => in_array($c->handle(), $this->excludedCollections))
            ->filter(fn ($c) => $this->user->can('view', $c))
            ->keyBy->handle()->all();
    }

    public function globals(): array
    {
        return GlobalSet::all()
            ->reject(fn ($g) => in_array($g->handle(), $this->excludedGlobals))
            ->filter(fn ($g) => $this->user->can('view', $g))
            ->keyBy->handle()->all();
    }

    public function entry(string $id, string $ability = 'view')
    {
        $entry = Entry::find($id);

        if (! $entry || in_array($entry->collectionHandle(), $this->excludedCollections) || ! $this->user->can('view', $entry)) {
            throw new ContentProblem("Entry \"{$id}\" does not exist or this user may not see it.");
        }
        if ($ability !== 'view' && ! $this->user->can($ability, $entry)) {
            throw new ContentProblem('This user has no permission to edit this entry.');
        }

        return $entry;
    }

    public function globalSet(string $handle)
    {
        $set = $this->globals()[$handle] ?? throw new ContentProblem("Global \"{$handle}\" does not exist or this user may not edit it.");

        return $set->in(Site::selected()->handle()) ?? $set->inDefaultSite();
    }

    public function fieldsOf($item): Fields
    {
        return $item->blueprint()->fields();
    }

    // ------------------------------------------------------------------- write

    public function editEntry(string $id, array $operations, string $summary): array
    {
        $entry = $this->entry($id, 'edit');

        if ($entry->hasOrigin()) {
            throw new ContentProblem('Translations that inherit from another entry cannot be edited by the assistant yet.');
        }

        $current = $entry->fromWorkingCopy();
        [$before, $after] = $this->prepare($this->fieldsOf($entry), $current->data()->all(), $operations);

        $mode = match (true) {
            $entry->revisionsEnabled() && $entry->published() => 'working_copy',
            ! $entry->published() => 'draft',
            default => 'proposal',
        };

        $change = $this->change('entry', $entry->id(), (string) $entry->value('title'), $mode, $summary, $entry, $before, $after)
            + ['had_working_copy' => $entry->hasWorkingCopy()];

        if ($mode !== 'proposal') {
            $this->write($change, $after);
            $change['status'] = 'applied';
        }

        return $change;
    }

    public function editGlobal(string $handle, array $operations, string $summary): array
    {
        $set = $this->globalSet($handle);
        [$before, $after] = $this->prepare($this->fieldsOf($set), $set->data()->all(), $operations);

        return $this->change('global', $handle, $this->map->label($set->globalSet()->title()), 'proposal', $summary, $set, $before, $after);
    }

    public function createEntry(string $handle, string $title, array $values, string $summary, ?string $slug = null, ?string $parent = null, ?string $date = null, ?string $blueprintHandle = null): array
    {
        $collection = $this->collections()[$handle] ?? throw new ContentProblem("Collection \"{$handle}\" does not exist or this user may not see it.");

        if (! $this->user->can('create', [EntryContract::class, $collection])) {
            throw new ContentProblem('This user has no permission to create entries in this collection.');
        }

        $blueprint = $collection->entryBlueprint($blueprintHandle) ?? throw new ContentProblem("Blueprint \"{$blueprintHandle}\" does not exist.");
        $fields = $blueprint->fields();

        $data = $this->map->expandAll($fields, ['title' => $title] + $values, [], '', true, true);
        $this->map->throwProblems();
        $data['title'] = $title;

        $handles = array_keys($this->map->editable($fields, true));
        $this->validate($fields, $data, $handles);

        $site = Site::selected();
        $entry = Entry::make()->collection($collection)->blueprint($blueprint->handle())->locale($site->handle())->published(false);

        if ($blueprint->hasField('author')) {
            $data['author'] = $this->user->id();
        }
        $entry->data(array_filter($data, fn ($v) => $v !== null));

        if ($collection->dated()) {
            try {
                $entry->date($date ? \Illuminate\Support\Carbon::parse($date) : now());
            } catch (\Exception) {
                throw new ContentProblem('The date is not valid. Use YYYY-MM-DD.');
            }
        }

        $slug = Str::slug($slug ?: $title, '-', $site->lang()) ?: Str::random(8);
        for ($n = 1, $try = $slug; $collection->queryEntries()->where('slug', $try)->count(); $try = $slug.'-'.++$n);
        $entry->slug($try);

        if ($collection->hasStructure() && ! $collection->orderable()) {
            $tree = $collection->structure()->in($site->handle());
            if ($parent) {
                $page = $tree->find($parent) ?? throw new ContentProblem("Parent \"{$parent}\" is not in this collection.");
                $parent = $page->isRoot() ? null : $parent;
            }
            $entry->afterSave(fn ($entry) => $tree->appendTo($parent, $entry)->save());
        }

        $entry->revisionsEnabled()
            ? $entry->store(['user' => $this->user, 'message' => $summary])
            : $entry->updateLastModified($this->user)->save();

        return ['status' => 'applied', 'entry_id' => $entry->id()]
            + $this->change('entry', $entry->id(), $title, 'created', $summary, $entry, [], $entry->data()->only($handles)->all());
    }

    /** A person clicked "Apply" on a proposal. */
    public function apply(array $change): void
    {
        $this->assertUnchanged($change, $change['before']);
        $this->write($change, $change['after']);
    }

    public function undo(array $change): void
    {
        if ($change['mode'] === 'created') {
            throw new ContentProblem(__('devium-assistant::messages.errors.undo_created'));
        }

        $this->assertUnchanged($change, $change['after']);
        $this->write($change, $change['before']);

        // Leave no empty working copy behind.
        if ($change['mode'] === 'working_copy' && ! $change['had_working_copy']) {
            $entry = Entry::find($change['target']);
            $clean = fn ($e) => $e->data()->except(['updated_at', 'updated_by'])->sortKeys()->all();
            if ($entry->hasWorkingCopy() && $clean($entry) == $clean($entry->fromWorkingCopy())) {
                $entry->deleteWorkingCopy();
            }
        }
    }

    // ----------------------------------------------------------------- helpers

    private function prepare(Fields $fields, array $data, array $operations): array
    {
        if (! $operations) {
            throw new ContentProblem('No operations given.');
        }

        $simple = $this->map->simplifyAll($fields, $data, true);
        $edited = Operations::apply($simple, $operations);
        $editable = $this->map->editable($fields, true);

        if ($unknown = array_diff(array_keys($edited), array_keys($editable))) {
            throw new ContentProblem('Unknown field: '.implode(', ', $unknown).'. Existing fields: '.implode(', ', array_keys($editable)).'. Slug, date and publishing are done by a person.');
        }

        $before = $new = [];
        foreach ($editable as $handle => $field) {
            if (($simple[$handle] ?? null) === ($edited[$handle] ?? null)) {
                continue;
            }
            $before[$handle] = $data[$handle] ?? null;
            $new[$handle] = $this->map->expand($field, $edited[$handle] ?? null, $data[$handle] ?? null, $handle);
        }
        $this->map->throwProblems();

        if (! $before) {
            throw new ContentProblem('These operations change nothing. The content already looks like this.');
        }

        $this->validate($fields, array_merge($data, $new), array_keys($new));

        return [$before, $new];
    }

    /** Same rules as the publish form. Problems in fields that were not touched are left alone. */
    private function validate(Fields $fields, array $data, array $handles): void
    {
        $fields = $fields->except(...FieldMap::SEPARATE);
        $values = json_decode(json_encode($fields->addValues($data)->preProcess()->values()->all()), true);

        try {
            $fields->addValues($values)->validator()->validate();
        } catch (ValidationException $e) {
            $problems = collect($e->errors())
                ->filter(fn ($m, $key) => in_array(Str::before($key, '.'), $handles))
                ->map(fn ($m, $key) => "{$key}: ".implode(' ', $m))->values()->all();
            if ($problems) {
                throw ContentProblem::list($problems);
            }
        }
    }

    private function change(string $kind, string $target, string $title, string $mode, string $summary, $item, array $before, array $after): array
    {
        return [
            'id' => (string) Str::uuid(),
            'kind' => $kind,
            'target' => $target,
            'title' => $title,
            'mode' => $mode,
            'status' => 'open',
            'summary' => Str::limit($summary, 300),
            'edit_url' => $item->editUrl(),
            'site' => $item->locale(),
            'before' => $before,
            'after' => $after,
            'diff' => (new Diff($this->map))->between($this->fieldsOf($item), $before, $after),
        ];
    }

    private function subject(array $change)
    {
        return $change['kind'] === 'global' ? $this->globalSet($change['target']) : $this->entry($change['target'], 'edit');
    }

    private function assertUnchanged(array $change, array $expected): void
    {
        $item = $this->subject($change);
        $data = $change['kind'] === 'entry' && $change['mode'] === 'working_copy' ? $item->fromWorkingCopy()->data() : $item->data();

        foreach ($expected as $handle => $value) {
            if (json_encode($data->get($handle)) !== json_encode($value)) {
                throw new ContentProblem(__('devium-assistant::messages.errors.stale'));
            }
        }
    }

    private function write(array $change, array $values): void
    {
        $item = $this->subject($change);

        if ($change['kind'] === 'global') {
            $item->data($item->data()->merge($values)->filter(fn ($v) => $v !== null))->save();

            return;
        }

        // The situation may have changed since the proposal was made.
        $live = $item->published();
        if ($change['mode'] === 'draft' && $live) {
            throw new ContentProblem(__('devium-assistant::messages.errors.stale'));
        }

        $entry = $item->fromWorkingCopy();
        $entry->data($entry->data()->merge($values)->filter(fn ($v) => $v !== null));

        $live && $entry->revisionsEnabled()
            ? $entry->makeWorkingCopy()->user($this->user)->save()
            : $entry->updateLastModified($this->user)->save();
    }
}
