<?php

namespace Devium\Assistant\Http;

use Devium\Assistant\Ai\AiProblem;
use Devium\Assistant\Ai\Stopped;
use Devium\Assistant\Assistant;
use Devium\Assistant\Channels\Channel;
use Devium\Assistant\Channels\Links;
use Devium\Assistant\Connection\Redactor;
use Devium\Assistant\Content\ContentProblem;
use Devium\Assistant\Refused;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Statamic\Facades\User;
use Statamic\Http\Controllers\CP\CpController;

class ChatController extends CpController
{
    private function assistant(): Assistant
    {
        return new Assistant(User::current());
    }

    private function store()
    {
        return $this->assistant()->store;
    }

    public function page()
    {
        return Inertia::render('devium-assistant::Chat', ['title' => __('devium-assistant::messages.title')]);
    }

    public function index()
    {
        return ['conversations' => $this->store()->all()];
    }

    public function show(string $id)
    {
        $conversation = $this->store()->find($id) ?? abort(404);

        return $this->present($conversation);
    }

    public function destroy(string $id)
    {
        $this->store()->delete($id);

        return ['conversations' => $this->store()->all()];
    }

    public function send(Request $request)
    {
        Redactor::stopRecorders(); // people do paste keys into a chat

        $assistant = $this->assistant();
        $mb = $assistant->config['pdf_max_mb'];
        $data = $request->validate([
            'message' => ['nullable', 'string', 'max:50000', 'required_without:pdf'],
            'conversation' => ['nullable', 'uuid'],
            'path' => ['nullable', 'string', 'max:500'],
            'pdf' => ['nullable', 'file', 'mimetypes:application/pdf', 'max:'.($mb * 1024)],
        ], [
            'pdf.*' => __('devium-assistant::messages.errors.pdf', ['mb' => $mb]),
            'message.*' => __('devium-assistant::messages.errors.message'),
        ]);
        $pdf = $request->file('pdf');

        try {
            [$id, $answer] = $assistant->accept(trim($data['message'] ?? ''), $pdf?->getClientOriginalName(), $pdf?->get(), $data['path'] ?? null, $data['conversation'] ?? null);
        } catch (Refused $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }

        $locale = app()->getLocale();

        return response()->stream(function () use ($id, $answer, $locale) {
            app()->setLocale($locale); // the middleware has already put it back
            ignore_user_abort(true);
            set_time_limit(0);
            $lastTick = 0;

            $emit = function (string $type, $value = null) use (&$lastTick) {
                if ($type === 'tick') {
                    if (time() - $lastTick < 2) {
                        return;
                    }
                    $lastTick = time();
                }
                if ($type === 'change') {
                    $value = $this->presentChange($value);
                }
                echo json_encode(['type' => $type, 'value' => $value], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)."\n";
                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                flush();
                // Stop between steps when nobody is listening any more, never halfway through saving.
                if (connection_aborted() && in_array($type, ['tick', 'text'])) {
                    throw new Stopped;
                }
            };

            $emit('start', $id);

            try {
                $answer($emit);
                $emit('done');
            } catch (Stopped) {
                //
            } catch (AiProblem $e) {
                $emit('error', $e->getMessage());
            } catch (\Throwable $e) {
                Redactor::report($e);
                $emit('error', __('devium-assistant::messages.errors.unexpected'));
            }
        }, 200, ['Content-Type' => 'application/x-ndjson', 'Cache-Control' => 'no-cache, no-transform', 'X-Accel-Buffering' => 'no']);
    }

    public function change(string $id, string $changeId, string $action)
    {
        try {
            return $this->presentChange($this->assistant()->decide($id, $changeId, $action));
        } catch (Refused $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        } catch (ContentProblem $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    // --------------------------------------------------------- chat apps

    public function links()
    {
        $links = new Links;

        return ['channels' => collect(Channel::enabled())->map(fn ($c) => ['name' => $c->name(), 'label' => $c->label(), 'linked' => $links->has($c->name(), User::current()->id())])->values()->all()];
    }

    public function link(string $channel)
    {
        $channel = Channel::enabled()[$channel] ?? abort(404);
        $code = (new Links)->code($channel->name(), User::current()->id());

        return ['code' => $code, 'help' => $channel->help($code), 'url' => $channel->linkUrl($code)];
    }

    public function unlink(string $channel)
    {
        (new Links)->forgetUser($channel, User::current()->id());

        return $this->links();
    }

    private function present(array $conversation): array
    {
        return [
            'id' => $conversation['id'],
            'title' => $conversation['title'],
            'log' => collect($conversation['log'])->map(fn ($line) => array_merge($line, [
                'changes' => collect($line['changes'] ?? [])->map(fn ($id) => $this->presentChange($conversation['changes'][$id]))->all(),
            ]))->all(),
        ];
    }

    private function presentChange(array $change): array
    {
        $diff = collect($change['diff']);

        return collect($change)->only(['id', 'kind', 'target', 'title', 'mode', 'status', 'summary', 'edit_url'])->all() + [
            'diff' => $diff->take(30)->map(fn ($row) => array_merge($row, [
                'old' => isset($row['old']) ? mb_strimwidth($row['old'], 0, 1200, '…') : null,
                'new' => isset($row['new']) ? mb_strimwidth($row['new'], 0, 1200, '…') : null,
            ]))->all(),
            'more' => max(0, $diff->count() - 30),
        ];
    }
}
