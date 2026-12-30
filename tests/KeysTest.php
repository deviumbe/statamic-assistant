<?php

namespace Devium\Assistant\Tests;

use Devium\Assistant\Assistant;
use Devium\Assistant\Connection\Connection;
use Devium\Assistant\Connection\Keychain;
use Devium\Assistant\Connection\Redactor;
use Devium\Assistant\Refused;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use PHPUnit\Framework\Attributes\Test;
use Statamic\Facades\User;

class KeysTest extends TestCase
{
    private function file(): string
    {
        return storage_path('statamic/addons/devium-assistant/secrets/connection.json');
    }

    #[Test]
    public function a_key_is_stored_encrypted_and_private(): void
    {
        (new Keychain)->put('openai', self::SECRET);

        $this->assertSame(self::SECRET, (new Keychain)->get('openai'));
        $this->assertStringNotContainsString('TESTSECRET', file_get_contents($this->file()));
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->file())), -4));
        $this->assertSame("*\n", file_get_contents(storage_path('statamic/addons/devium-assistant/.gitignore')));
    }

    #[Test]
    public function a_changed_app_key_means_no_key_instead_of_an_error(): void
    {
        (new Keychain)->put('openai', self::SECRET);
        $this->app->instance('encrypter', new Encrypter(random_bytes(32), 'AES-256-CBC'));
        Crypt::clearResolvedInstances();

        $this->assertNull((new Keychain)->get('openai'));
    }

    #[Test]
    public function keys_are_taken_out_of_messages(): void
    {
        (new Keychain)->put('mistral', 'an-unusual-key-format');

        $this->assertSame('a [hidden] b [hidden]', Redactor::clean('a '.self::SECRET.' b an-unusual-key-format'));
        $this->assertSame('risk-analysis and sk-kitchen-renovation', Redactor::clean('risk-analysis and sk-kitchen-renovation'));
    }

    #[Test]
    public function dumps_and_lists_never_show_a_key(): void
    {
        (new Keychain)->put('openai', self::SECRET);
        (new Keychain)->put('anthropic', self::SECRET);
        $connection = app(Connection::class);

        ob_start();
        var_dump($connection->client('openai'), $connection->client('anthropic'), $connection->providers());
        $this->assertStringNotContainsString('TESTSECRET', ob_get_clean());
    }

    #[Test]
    public function what_is_in_the_environment_wins(): void
    {
        config(['devium-assistant.provider' => 'gemini', 'devium-assistant.providers.gemini.key' => 'from-env-1234']);
        (new Keychain)->choose('openai', 'some-model');

        $this->assertSame('gemini', app(Connection::class)->provider());
        $this->assertTrue(app(Connection::class)->keyIsFixed('gemini'));
    }

    #[Test]
    public function a_chat_message_with_a_key_is_refused(): void
    {
        $this->expectException(Refused::class);
        (new Assistant(User::find('admin')))->accept('My key is '.self::SECRET, null, null, null, null);
    }
}
