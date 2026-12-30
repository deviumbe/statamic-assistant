<?php

namespace Devium\Assistant\Connection;

use Devium\Assistant\Storage\Store;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use SensitiveParameter;

/**
 * Keys entered in the control panel. Encrypted with the APP_KEY of the site, readable only by
 * the web server, in a folder that keeps itself out of Git. There is no way to read a key back
 * through the control panel.
 */
class Keychain
{
    private string $file;

    public function __construct()
    {
        $dir = Store::root().'/secrets';
        if (! is_dir($dir)) {
            File::makeDirectory($dir, 0700, true);
        }
        $this->file = $dir.'/connection.json';
    }

    private function read(): array
    {
        return (is_file($this->file) ? json_decode((string) file_get_contents($this->file), true) : null) ?: [];
    }

    private function write(#[SensitiveParameter] array $data): void
    {
        // The rights are set before anything is written.
        $temp = $this->file.'.'.bin2hex(random_bytes(6));
        touch($temp);
        chmod($temp, 0600);
        file_put_contents($temp, json_encode($data));
        rename($temp, $this->file);
    }

    public function choice(string $name): ?string
    {
        return $this->read()[$name] ?? null;
    }

    /** Something that is not secret, such as the name of a bot. */
    public function note(string $name, ?string $value): void
    {
        $data = $this->read();
        $data[$name] = $value;
        $this->write(array_filter($data, fn ($v) => $v !== null));
    }

    public function choose(string $provider, ?string $model): void
    {
        $data = $this->read();
        $data['provider'] = $provider;
        $data["model-{$provider}"] = $model;
        $this->write($data);
    }

    public function has(string $provider): bool
    {
        return $this->get($provider) !== null;
    }

    public function get(string $provider): ?string
    {
        $value = $this->read()['keys'][$provider] ?? null;

        try {
            return $value ? Crypt::decryptString($value) : null;
        } catch (DecryptException) {
            return null; // APP_KEY was changed: the key has to be entered again
        }
    }

    public function put(string $provider, #[SensitiveParameter] string $key): void
    {
        $data = $this->read();
        $data['keys'][$provider] = Crypt::encryptString($key);
        $this->write($data);
    }

    public function forget(string $provider): void
    {
        $data = $this->read();
        unset($data['keys'][$provider]);
        $this->write($data);
    }
}
