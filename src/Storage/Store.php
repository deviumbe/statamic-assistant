<?php

namespace Devium\Assistant\Storage;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/** Conversations as private files, one folder per user. */
class Store
{
    private string $root;

    private string $dir;

    public function __construct(string $userId, private int $retentionDays)
    {
        $this->root = self::root();
        $this->dir = $this->root.'/'.sha1($userId);
        File::ensureDirectoryExists($this->dir, 0700);
        File::ensureDirectoryExists($this->root.'/usage');
    }

    /** Private to the web server, and out of Git whatever the site has set up. */
    public static function root(): string
    {
        $root = storage_path('statamic/addons/devium-assistant');
        if (! is_file($root.'/.gitignore')) {
            File::ensureDirectoryExists($root, 0700);
            @chmod($root, 0700);
            file_put_contents($root.'/.gitignore', "*\n");
        }

        return $root;
    }

    public function all(): array
    {
        $this->prune();

        return collect(File::glob($this->dir.'/*.json'))
            ->map(fn ($file) => json_decode(File::get($file), true))
            ->filter()
            ->map(fn ($c) => ['id' => $c['id'], 'title' => $c['title'], 'updated' => $c['updated']])
            ->sortByDesc('updated')->values()->all();
    }

    public function find(?string $id): ?array
    {
        return $id && Str::isUuid($id) && File::exists($path = "{$this->dir}/{$id}.json") ? json_decode(File::get($path), true) : null;
    }

    /** The conversation a change belongs to, for buttons in chat apps. */
    public function conversationOf(string $changeId): ?string
    {
        foreach (Str::isUuid($changeId) ? File::glob($this->dir.'/*.json') : [] as $file) {
            if (isset(json_decode(File::get($file), true)['changes'][$changeId])) {
                return basename($file, '.json');
            }
        }

        return null;
    }

    public function start(string $title): array
    {
        return ['id' => (string) Str::uuid(), 'title' => Str::limit(preg_replace('/\s+/', ' ', $title), 60), 'updated' => time(), 'messages' => [], 'log' => [], 'changes' => []];
    }

    public function save(array &$conversation): void
    {
        $conversation['updated'] = time();
        File::replace("{$this->dir}/{$conversation['id']}.json", json_encode($conversation, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), 0600);
    }

    public function delete(string $id): void
    {
        if ($this->find($id)) {
            File::delete(File::glob("{$this->dir}/{$id}*"));
        }
    }

    public function savePdf(string $conversation, string $contents): string
    {
        $name = $conversation.'-'.Str::random(12).'.pdf';
        File::put("{$this->dir}/{$name}", $contents);

        return $name;
    }

    public function pdf(string $name): ?string
    {
        return File::exists($path = $this->dir.'/'.basename($name)) ? File::get($path) : null;
    }

    /** Only one run at a time per conversation. */
    public function lock(string $id)
    {
        $handle = fopen("{$this->dir}/{$id}.lock", 'c');

        return flock($handle, LOCK_EX | LOCK_NB) ? $handle : null;
    }

    public function usage(string $key, int $add = 0): int
    {
        $handle = fopen($this->root.'/usage/'.date('Y-m-d').'-'.sha1($key), 'c+');
        flock($handle, LOCK_EX);
        $total = (int) stream_get_contents($handle) + $add;
        if ($add) {
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) $total);
        }
        fclose($handle);

        return $total;
    }

    private function prune(): void
    {
        if ($this->retentionDays < 1) {
            return;
        }
        $limit = time() - $this->retentionDays * 86400;
        foreach (File::glob($this->root.'/*/*') as $file) {
            if (! in_array(basename(dirname($file)), ['channels', 'secrets']) && File::lastModified($file) < $limit) {
                File::delete($file);
            }
        }
    }
}
