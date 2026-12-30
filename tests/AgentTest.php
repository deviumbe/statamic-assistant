<?php

namespace Devium\Assistant\Tests;

use Devium\Assistant\Ai\Agent;
use Devium\Assistant\Ai\AiClient;
use Devium\Assistant\Ai\AiProblem;
use Devium\Assistant\Ai\SdkTool;
use Devium\Assistant\Channels\Slack;
use Devium\Assistant\Channels\Telegram;
use Devium\Assistant\Storage\Store;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Test;
use Statamic\Facades\Entry;

class AgentTest extends TestCase
{
    private function runAgent(array $turns, array $config = []): array
    {
        $client = new class($turns) implements AiClient
        {
            public array $seen = [];

            public function __construct(private array $turns)
            {
            }

            public function turn(array $system, array $messages, array $tools, callable $onEvent): array
            {
                $this->seen[] = $messages;
                $turn = count($this->turns) > 1 ? array_shift($this->turns) : $this->turns[0];
                foreach ($turn['content'] as $block) {
                    $block['type'] === 'text' && $onEvent('text', $block['text']);
                }

                return $turn + ['usage' => 10];
            }
        };
        $store = new Store('admin', 30);
        $conversation = $store->start('Test');
        $conversation['messages'][] = ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Hi']]];

        try {
            (new Agent($client, $this->tools(), $store, $config + ['max_steps' => 5]))->run($conversation, [], fn () => null);
        } catch (AiProblem $e) {
            $conversation['problem'] = $e->getMessage();
        }

        return [$store->find($conversation['id']), $client->seen, $conversation['problem'] ?? null];
    }

    private function toolCall(string $tool, array $input): array
    {
        return ['stop_reason' => 'tool_use', 'content' => [['type' => 'tool_use', 'id' => 'call-1', 'name' => $tool, 'input' => $input]]];
    }

    #[Test]
    public function it_edits_and_remembers_the_change(): void
    {
        [$conversation, $seen] = $this->runAgent([
            $this->toolCall('edit_entry', ['id' => 'home', 'summary' => 'x', 'operations' => [['op' => 'set', 'path' => 'title', 'value' => 'Start']]]),
            ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => 'Done']]],
        ]);

        $this->assertSame('Start', Entry::find('home')->fromWorkingCopy()->get('title'));
        $this->assertCount(1, $conversation['changes']);
        $this->assertSame('tool_result', $seen[1][2]['content'][0]['type']);
        $this->assertSame('Done', end($conversation['log'])['text']);
    }

    #[Test]
    public function an_endless_loop_is_stopped(): void
    {
        [, $seen, $problem] = $this->runAgent([$this->toolCall('list_assets', [])]);

        $this->assertCount(5, $seen);
        $this->assertNotNull($problem);
    }

    #[Test]
    public function a_cut_off_tool_call_is_never_run(): void
    {
        [$conversation,, $problem] = $this->runAgent([['stop_reason' => 'max_tokens'] + $this->toolCall('edit_entry', ['id' => 'home'])]);

        $this->assertNotNull($problem);
        $this->assertCount(1, $conversation['messages']);
    }

    #[Test]
    public function values_of_any_shape_survive_the_trip_through_other_providers(): void
    {
        $edit = collect($this->tools()->definitions())->firstWhere('name', 'edit_entry')['input_schema'];
        $input = SdkTool::decode(['id' => 'x', 'operations' => [['op' => 'set', 'path' => 'a', 'value' => '{"b":[1,"two"]}'], ['op' => 'set', 'path' => 'c', 'value' => 'plain "text"']]], $edit);

        $this->assertSame(['b' => [1, 'two']], $input['operations'][0]['value']);
        $this->assertSame('plain "text"', $input['operations'][1]['value']);
    }

    #[Test]
    public function webhooks_need_a_valid_signature(): void
    {
        $slack = new Slack(['token' => 'x', 'signing_secret' => 'secret', 'api' => '']);
        $request = fn ($time, $secret) => Request::create('/', 'POST', [], [], [], [
            'HTTP_X_SLACK_REQUEST_TIMESTAMP' => $time,
            'HTTP_X_SLACK_SIGNATURE' => 'v0='.hash_hmac('sha256', "v0:{$time}:body", $secret),
        ], 'body');

        $this->assertTrue($slack->verify($request((string) time(), 'secret')));
        $this->assertFalse($slack->verify($request((string) time(), 'wrong')));
        $this->assertFalse($slack->verify($request((string) (time() - 600), 'secret')));
        $this->assertFalse((new Telegram(['token' => 'x', 'bot' => null, 'api' => '']))->verify(Request::create('/', 'POST')));
    }
}
