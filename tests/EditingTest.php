<?php

namespace Devium\Assistant\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Statamic\Facades\Entry;

class EditingTest extends TestCase
{
    #[Test]
    public function a_live_entry_only_gets_a_working_copy(): void
    {
        [$failed,, $change] = $this->edit([['op' => 'set', 'path' => 'blocks.one.heading', 'value' => 'Hi']]);

        $this->assertFalse($failed);
        $this->assertSame('working_copy', $change['mode']);
        $this->assertSame('Welcome', Entry::find('home')->get('blocks')[0]['heading']);
        $this->assertSame('Hi', Entry::find('home')->fromWorkingCopy()->get('blocks')[0]['heading']);
        $this->assertSame([['label' => 'Blocks › Hero “Hi” › Heading', 'old' => 'Welcome', 'new' => 'Hi']], $change['diff']);
    }

    #[Test]
    public function nothing_else_in_the_entry_changes(): void
    {
        $this->edit([['op' => 'set', 'path' => 'blocks.one.heading', 'value' => 'Hi']]);

        $before = Entry::find('home')->data()->all();
        $before['blocks'][0]['heading'] = 'Hi';
        $this->assertEquals($before, Entry::find('home')->fromWorkingCopy()->data()->except(['updated_at', 'updated_by'])->all());
    }

    #[Test]
    public function undo_leaves_no_trace(): void
    {
        [,, $change] = $this->edit([['op' => 'set', 'path' => 'title', 'value' => 'Start']]);
        $this->editor()->undo($change);

        $this->assertFalse(Entry::find('home')->hasWorkingCopy());
    }

    #[Test]
    public function a_live_entry_without_revisions_waits_for_a_person(): void
    {
        [,, $change] = $this->edit([['op' => 'set', 'path' => 'answer', 'value' => 'New']], 'question');

        $this->assertSame(['proposal', 'open'], [$change['mode'], $change['status']]);
        $this->assertSame('Because.', Entry::find('question')->get('answer'));

        $this->editor()->apply($change);
        $this->assertSame('New', Entry::find('question')->get('answer'));
    }

    #[Test]
    public function a_proposal_is_refused_when_someone_else_changed_the_text(): void
    {
        [,, $change] = $this->edit([['op' => 'set', 'path' => 'answer', 'value' => 'New']], 'question');
        Entry::find('question')->set('answer', 'Edited by a colleague')->save();

        $this->expectException(\Devium\Assistant\Content\ContentProblem::class);
        $this->editor()->apply($change);
    }

    #[Test]
    public function blocks_can_be_added_moved_and_removed(): void
    {
        [$failed] = $this->edit([
            ['op' => 'insert', 'path' => 'blocks', 'after' => 'one', 'value' => ['type' => 'text', 'body' => '<h2>New</h2><p>With <strong>bold</strong></p>']],
            ['op' => 'move', 'path' => 'blocks', 'id' => 'two', 'after' => 'start'],
            ['op' => 'remove', 'path' => 'blocks', 'id' => 'one'],
        ]);
        $blocks = Entry::find('home')->fromWorkingCopy()->get('blocks');

        $this->assertFalse($failed);
        $this->assertSame(['text', 'text'], array_column($blocks, 'type'));
        $this->assertSame('two', $blocks[0]['id']);
        $this->assertSame('heading', $blocks[1]['body'][0]['type']);
    }

    #[Test]
    public function a_new_page_is_always_a_draft(): void
    {
        $tools = $this->tools();
        [, $failed] = $tools->run('create_entry', ['collection' => 'pages', 'title' => 'New page', 'summary' => 'x', 'fields' => ['blocks' => [['type' => 'hero', 'heading' => 'Hi']]]]);
        $entry = Entry::find($tools->changes[0]['target']);

        $this->assertFalse($failed);
        $this->assertFalse($entry->published());
        $this->assertSame('light', $entry->get('blocks')[0]['style']);
    }

    public static function badOperations(): array
    {
        $hero = fn ($field, $value) => ['op' => 'set', 'path' => "blocks.one.{$field}", 'value' => $value];

        return [
            'unknown block' => [['op' => 'insert', 'path' => 'blocks', 'value' => ['type' => 'nope']]],
            'unknown field' => [$hero('colour', 'red')],
            'unknown option' => [$hero('style', 'glitter')],
            'script link' => [$hero('link', 'javascript:alert(1)')],
            'missing entry' => [$hero('link', 'entry::nope')],
            'required field' => [$hero('heading', null)],
            'read-only field' => [['op' => 'set', 'path' => 'internal', 'value' => 'x']],
            'publishing' => [['op' => 'set', 'path' => 'published', 'value' => false]],
            'text not found' => [['op' => 'replace_text', 'path' => 'title', 'find' => 'zzz', 'replace' => 'x']],
        ];
    }

    #[Test]
    #[DataProvider('badOperations')]
    public function wrong_edits_are_refused_and_save_nothing(array $operation): void
    {
        [$failed] = $this->edit([$operation]);

        $this->assertTrue($failed);
        $this->assertFalse(Entry::find('home')->hasWorkingCopy());
    }

    #[Test]
    public function scripts_are_removed_from_rich_text(): void
    {
        $this->edit([['op' => 'set', 'path' => 'blocks.two.body', 'value' => '<p>Fine<script>alert(1)</script> <a href="javascript:alert(1)">x</a></p>']]);
        $saved = json_encode(Entry::find('home')->fromWorkingCopy()->get('blocks'));

        $this->assertStringContainsString('Fine', $saved);
        $this->assertStringNotContainsString('alert', $saved);
    }

    #[Test]
    public function the_assistant_has_no_more_rights_than_the_user(): void
    {
        [$failed] = $this->edit([['op' => 'set', 'path' => 'title', 'value' => 'x']], 'home', 'editor');
        $this->assertTrue($failed);

        $this->assertTrue($this->tools('editor')->run('get_entry', ['id' => 'home'])[1]);
        $this->assertTrue($this->tools('editor')->run('create_entry', ['collection' => 'faq', 'title' => 'x', 'fields' => [], 'summary' => 'x'])[1]);
        $this->assertStringNotContainsString('Welcome', $this->tools('editor')->run('search_content', ['query' => 'Welcome'])[0]);
        $this->assertFalse($this->tools('editor')->run('get_entry', ['id' => 'question'])[1]);
    }

    #[Test]
    public function there_is_no_tool_to_publish_or_delete(): void
    {
        $names = implode(' ', array_column($this->tools()->definitions(), 'name'));

        $this->assertDoesNotMatchRegularExpression('/publish|delete|user|form/', $names);
        $this->assertTrue($this->tools()->run('delete_entry', ['id' => 'home'])[1]);
    }
}
