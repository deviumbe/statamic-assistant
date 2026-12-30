<?php

namespace Devium\Assistant\Tests;

use Devium\Assistant\Channels\Channel;
use Devium\Assistant\Channels\Links;
use Devium\Assistant\Connection\ChatApps;
use Devium\Assistant\Connection\Keychain;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use Statamic\Facades\User;

class ChatAppsTest extends TestCase
{
    const TELEGRAM = '123456789:AATESTSECRETabcdefghijklmnopqrstuvw';

    const SLACK = ['token' => 'xoxb-111-222-TESTSECRETabcdef', 'signing_secret' => 'TESTSECRET0123456789abcdef'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['devium-assistant.public_url' => 'https://site.example', 'statamic.users.elevated_sessions_enabled' => false]);
    }

    private function connect(string $app, array $data, string $user = 'admin')
    {
        return $this->actingAs(User::find($user))->postJson(cp_route('devium-assistant.chat-apps.update', $app), $data);
    }

    private function keysAreGone($response): void
    {
        $this->assertStringNotContainsString('TESTSECRET', $response->getContent());
        foreach (glob(storage_path('statamic/addons/devium-assistant/*/*')) as $file) {
            $this->assertStringNotContainsString('TESTSECRET', file_get_contents($file));
        }
    }

    #[Test]
    public function telegram_only_needs_a_token(): void
    {
        Http::fake(['*/getMe' => Http::response(['ok' => true, 'result' => ['username' => 'site_bot']]), '*/setWebhook' => Http::response(['ok' => true])]);

        $response = $this->connect('telegram', ['token' => self::TELEGRAM])->assertOk();

        $this->assertSame('https://t.me/site_bot?start=ABC', Channel::enabled()['telegram']->linkUrl('ABC'));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/setWebhook') && $r['url'] === 'https://site.example/!/devium-assistant/webhook/telegram' && strlen($r['secret_token']) === 64);
        $this->keysAreGone($response);
    }

    #[Test]
    public function a_wrong_token_is_not_stored_or_logged(): void
    {
        Http::fake(['*' => Http::response(['ok' => false, 'description' => 'Unauthorized /bot'.self::TELEGRAM], 401)]);
        $logged = [];
        Log::shouldReceive('warning')->andReturnUsing(function ($m) use (&$logged) {
            $logged[] = $m;
        });

        $this->keysAreGone($this->connect('telegram', ['token' => self::TELEGRAM])->assertStatus(422));
        $this->assertSame([], Channel::enabled());
        $this->assertNotEmpty($logged);
        $this->assertStringNotContainsString('TESTSECRET', implode($logged));
    }

    #[Test]
    public function slack_is_checked_for_its_rights(): void
    {
        Http::fakeSequence()
            ->push(['ok' => true, 'team' => 'Team'], 200, ['X-OAuth-Scopes' => 'chat:write'])
            ->push(['ok' => true, 'team' => 'Team'], 200, ['X-OAuth-Scopes' => 'chat:write, im:history,files:read']);

        $this->assertStringContainsString('im:history', $this->connect('slack', self::SLACK)->assertStatus(422)->json('message'));
        $this->keysAreGone($this->connect('slack', self::SLACK)->assertOk());
        $this->assertArrayHasKey('slack', Channel::enabled());
    }

    #[Test]
    public function the_slack_link_holds_every_setting_and_no_secret(): void
    {
        parse_str(parse_url(app(ChatApps::class)->slackLink(), PHP_URL_QUERY), $query);
        $manifest = json_decode($query['manifest_json'], true);

        $this->assertSame(ChatApps::SLACK_SCOPES, $manifest['oauth_config']['scopes']['bot']);
        $this->assertSame('https://site.example/!/devium-assistant/webhook/slack', $manifest['settings']['event_subscriptions']['request_url']);
        $this->assertTrue($manifest['features']['app_home']['messages_tab_enabled']);
    }

    #[Test]
    public function slack_can_check_the_address_before_the_keys_are_known(): void
    {
        $url = '/!/devium-assistant/webhook/slack';

        $this->postJson($url, ['type' => 'url_verification', 'challenge' => 'abc123'])->assertOk()->assertExactJson(['challenge' => 'abc123']);
        $this->postJson($url, ['type' => 'url_verification', 'challenge' => '<script>'])->assertStatus(400);
        $this->postJson($url, ['type' => 'event_callback'])->assertNotFound();

        app(ChatApps::class)->store('slack', self::SLACK);
        $this->postJson($url, ['type' => 'url_verification', 'challenge' => 'abc123'])->assertForbidden();
    }

    #[Test]
    public function disconnecting_removes_keys_and_links(): void
    {
        Http::fake(['*' => Http::response(['ok' => true])]);
        app(ChatApps::class)->store('telegram', ['token' => self::TELEGRAM], ['telegram-bot' => 'site_bot']);
        $links = new Links;
        $links->connect('telegram', '5', $links->code('telegram', 'admin'));

        $this->actingAs(User::find('admin'))->deleteJson(cp_route('devium-assistant.chat-apps.destroy', 'telegram'))->assertOk();

        $this->assertNull((new Keychain)->get('telegram'));
        $this->assertFalse((new Links)->has('telegram', 'admin'));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/deleteWebhook'));
    }

    #[Test]
    public function changes_need_a_confirmed_password(): void
    {
        Http::fake();
        config(['statamic.users.elevated_sessions_enabled' => true]);

        $this->connect('telegram', ['token' => self::TELEGRAM])->assertForbidden();
        $this->actingAs(User::find('admin'))->deleteJson(cp_route('devium-assistant.chat-apps.destroy', 'telegram'))->assertForbidden();
        Http::assertNothingSent();
    }

    #[Test]
    public function only_super_users_on_a_public_site_can_connect(): void
    {
        Http::fake();
        $this->connect('telegram', ['token' => self::TELEGRAM], 'editor')->assertForbidden();
        $this->actingAs(User::find('editor'))->getJson(cp_route('devium-assistant.chat-apps.show'))->assertForbidden();

        config(['devium-assistant.public_url' => 'http://localhost']);
        $this->connect('telegram', ['token' => self::TELEGRAM])->assertStatus(422);
        Http::assertNothingSent();
    }
}
