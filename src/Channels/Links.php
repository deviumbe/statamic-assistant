<?php

namespace Devium\Assistant\Channels;

use Devium\Assistant\Storage\Store;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/** Which chat account belongs to which Statamic user. */
class Links
{
    private string $dir;

    public function __construct()
    {
        $this->dir = Store::root().'/channels';
        File::ensureDirectoryExists($this->dir);
    }

    private function update(callable $do)
    {
        $handle = fopen($this->dir.'/links.json', 'c+');
        flock($handle, LOCK_EX);
        $before = stream_get_contents($handle);
        $data = json_decode($before, true) ?: ['links' => [], 'codes' => []];
        $data['codes'] = array_filter($data['codes'], fn ($c) => $c['until'] > time());
        $result = $do($data);
        if (($json = json_encode($data)) !== $before) {
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, $json);
        }
        fclose($handle);

        return $result;
    }

    /** One-time code, only stored as a hash. */
    public function code(string $channel, string $userId): string
    {
        $code = Str::upper(Str::random(10));
        $this->update(function (&$data) use ($code, $channel, $userId) {
            $data['codes'] = array_filter($data['codes'], fn ($c) => $c['user'] !== $userId || $c['channel'] !== $channel);
            $data['codes'][hash('sha256', $code)] = ['channel' => $channel, 'user' => $userId, 'until' => time() + 900];
        });

        return $code;
    }

    public function connect(string $channel, string $sender, string $code): ?string
    {
        return $this->update(function (&$data) use ($channel, $sender, $code) {
            $key = hash('sha256', Str::upper(trim($code)));
            $found = $data['codes'][$key] ?? null;
            if (! $found || $found['channel'] !== $channel) {
                return null;
            }
            unset($data['codes'][$key]);
            $data['links'] = array_filter($data['links'], fn ($l) => $l['user'] !== $found['user'] || $l['channel'] !== $channel);
            $data['links']["{$channel}:{$sender}"] = ['channel' => $channel, 'user' => $found['user'], 'conversation' => null];

            return $found['user'];
        });
    }

    public function find(string $channel, string $sender): ?array
    {
        return $this->update(fn (&$data) => $data['links']["{$channel}:{$sender}"] ?? null);
    }

    public function has(string $channel, string $userId): bool
    {
        return $this->update(fn (&$data) => collect($data['links'])->contains(fn ($l) => $l['channel'] === $channel && $l['user'] === $userId));
    }

    public function conversation(string $channel, string $sender, ?string $id): void
    {
        $this->update(function (&$data) use ($channel, $sender, $id) {
            if (isset($data['links']["{$channel}:{$sender}"])) {
                $data['links']["{$channel}:{$sender}"]['conversation'] = $id;
            }
        });
    }

    public function forget(string $channel, string $sender): void
    {
        $this->update(function (&$data) use ($channel, $sender) {
            unset($data['links']["{$channel}:{$sender}"]);
        });
    }

    public function forgetUser(string $channel, string $userId): void
    {
        $this->update(function (&$data) use ($channel, $userId) {
            $data['links'] = array_filter($data['links'], fn ($l) => $l['user'] !== $userId || $l['channel'] !== $channel);
        });
    }

    public function forgetChannel(string $channel): void
    {
        $this->update(function (&$data) use ($channel) {
            $data['links'] = array_filter($data['links'], fn ($l) => $l['channel'] !== $channel);
            $data['codes'] = array_filter($data['codes'], fn ($c) => $c['channel'] !== $channel);
        });
    }

    /** Chat apps deliver some messages twice. True only the first time. */
    public function firstTime(string $channel, string $eventId): bool
    {
        foreach (File::glob($this->dir.'/seen-*') as $old) {
            if (File::lastModified($old) < time() - 86400) {
                File::delete($old);
            }
        }
        $handle = @fopen($this->dir.'/seen-'.sha1("{$channel}:{$eventId}"), 'x');

        return $handle !== false && fclose($handle);
    }
}
