<?php

namespace Devium\Assistant\Tests;

use Devium\Assistant\Content\Editor;
use Devium\Assistant\Content\FieldMap;
use Devium\Assistant\ServiceProvider;
use Devium\Assistant\Tools\Toolbox;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\File;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Role;
use Statamic\Facades\User;
use Statamic\Testing\AddonTestCase;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;

abstract class TestCase extends AddonTestCase
{
    use PreventsSavingStacheItemsToDisk;

    const SECRET = 'sk-proj-TESTSECRET1234567890abcdef';

    protected string $addonServiceProvider = ServiceProvider::class;

    protected function resolveApplicationConfiguration($app)
    {
        parent::resolveApplicationConfiguration($app);

        $app['config']->set('statamic.editions.pro', true);
        $app['config']->set('statamic.revisions.enabled', true);
        $app['config']->set('statamic.revisions.path', $this->temp('revisions'));
        $app->useStoragePath($this->temp('storage'));
    }

    protected function setUp(): void
    {
        $files = new Filesystem;
        $files->deleteDirectory($this->temp(''));
        foreach (['cache', 'views', 'sessions'] as $folder) {
            $files->ensureDirectoryExists($this->temp("storage/framework/{$folder}"));
        }
        parent::setUp();

        Collection::make('pages')->routes('{slug}')->revisionsEnabled(true)->save();
        Collection::make('faq')->save();

        $blocks = ['hero' => ['display' => 'Hero', 'fields' => [
            ['handle' => 'heading', 'field' => ['type' => 'text', 'display' => 'Heading', 'validate' => ['required']]],
            ['handle' => 'style', 'field' => ['type' => 'select', 'options' => ['light' => 'Light', 'dark' => 'Dark'], 'default' => 'light']],
            ['handle' => 'link', 'field' => ['type' => 'link']],
        ]], 'text' => ['display' => 'Text', 'fields' => [
            ['handle' => 'body', 'field' => ['type' => 'bard', 'buttons' => ['bold', 'anchor', 'h2']]],
        ]]];

        $this->blueprint('collections.pages', 'page', [
            ['handle' => 'title', 'field' => ['type' => 'text', 'validate' => ['required']]],
            ['handle' => 'blocks', 'field' => ['type' => 'replicator', 'display' => 'Blocks', 'sets' => ['main' => ['sets' => $blocks]]]],
            ['handle' => 'internal', 'field' => ['type' => 'text', 'visibility' => 'read_only']],
        ]);
        $this->blueprint('collections.faq', 'question', [
            ['handle' => 'title', 'field' => ['type' => 'text', 'validate' => ['required']]],
            ['handle' => 'answer', 'field' => ['type' => 'textarea']],
        ]);

        Entry::make()->id('home')->collection('pages')->blueprint('page')->slug('home')->published(true)->data([
            'title' => 'Home',
            'internal' => 'keep me',
            'blocks' => [
                ['id' => 'one', 'type' => 'hero', 'enabled' => true, 'heading' => 'Welcome'],
                ['id' => 'two', 'type' => 'text', 'enabled' => true, 'body' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hello there']]]]],
            ],
        ])->save();
        Entry::make()->id('question')->collection('faq')->blueprint('question')->slug('question')->published(true)->data(['title' => 'Why?', 'answer' => 'Because.'])->save();

        Role::make('editor')->permissions(['access cp', 'use devium assistant', 'view faq entries', 'edit faq entries'])->save();
        User::make()->id('admin')->email('admin@example.test')->makeSuper()->save();
        User::make()->id('editor')->email('editor@example.test')->assignRole('editor')->save();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->temp(''));
        parent::tearDown();
    }

    private function temp(string $path): string
    {
        return sys_get_temp_dir().'/devium-assistant-tests/'.$path;
    }

    private function blueprint(string $namespace, string $handle, array $fields): void
    {
        Blueprint::make($handle)->setNamespace($namespace)->setContents(['tabs' => ['main' => ['sections' => [['fields' => $fields]]]]])->save();
    }

    protected function tools(string $user = 'admin'): Toolbox
    {
        $user = User::find($user);

        return new Toolbox(new Editor($user, new FieldMap), $user);
    }

    protected function editor(string $user = 'admin'): Editor
    {
        return new Editor(User::find($user), new FieldMap);
    }

    protected function edit(array $operations, string $id = 'home', string $user = 'admin'): array
    {
        $tools = $this->tools($user);
        [$text, $failed] = $tools->run('edit_entry', ['id' => $id, 'summary' => 'Test', 'operations' => $operations]);

        return [$failed, $text, $tools->changes[0] ?? null];
    }
}
