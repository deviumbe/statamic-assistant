<?php

namespace Devium\Assistant\Http;

use Devium\Assistant\Ai\AiProblem;
use Devium\Assistant\Connection\Check;
use Devium\Assistant\Connection\Connection;
use Devium\Assistant\Connection\Keychain;
use Devium\Assistant\Connection\Redactor;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Statamic\Facades\User;
use Statamic\Http\Controllers\CP\CpController;

/** Only for super users. A key can go in, never out. */
class ConnectionController extends CpController
{
    public function __construct(Request $request, private Connection $connection, private Keychain $keys)
    {
        parent::__construct($request);
    }

    private function guard(): void
    {
        Redactor::stopRecorders();
        abort_unless(User::current()?->isSuper(), 403);
    }

    private function state(): array
    {
        $c = $this->connection;

        return [
            'provider' => $c->provider(),
            'providerFixed' => $c->providerIsFixed(),
            'modelFixed' => (bool) config('devium-assistant.model'),
            'providers' => collect($c->providers())->map(fn ($p, $name) => [
                'name' => $name,
                'label' => $p['label'],
                'site' => $p['site'] ?? null,
                'models' => $p['models'] ?? [],
                'model' => $c->model($name),
                'key' => $c->keyIsFixed($name) ? 'env' : ($c->hasKey($name) ? 'saved' : 'none'),
            ])->values()->all(),
        ];
    }

    public function show()
    {
        $this->guard();

        return $this->state();
    }

    public function update(Request $request)
    {
        $this->guard();
        [$provider, $model, $key] = $this->input($request);

        // Test first, so a wrong key is never stored.
        $result = $this->check($provider, $model, $key);
        if (! $result['ok']) {
            return response()->json($result, 422);
        }

        if ($key) {
            $this->keys->put($provider, $key);
        }
        $this->keys->choose($provider, $model);

        return $result + ['state' => $this->state()];
    }

    public function destroy(string $provider)
    {
        $this->guard();
        abort_unless(isset($this->connection->providers()[$provider]), 404);
        $this->keys->forget($provider);

        return $this->state();
    }

    private function input(Request $request): array
    {
        $data = $request->validate([
            'provider' => ['required', Rule::in(array_keys($this->connection->providers()))],
            'model' => ['nullable', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9._:\/-]{0,99}$/'],
            'key' => ['nullable', 'string', 'regex:/^[\x21-\x7E]{8,500}$/'],
        ], [
            'model.*' => __('devium-assistant::messages.errors.model_format'),
            'key.*' => __('devium-assistant::messages.errors.key_format'),
            'provider.*' => __('devium-assistant::messages.errors.unexpected'),
        ]);
        // Out of the request, so nothing that looks at it later can store it.
        Redactor::hide(array_filter([$data['key'] ?? null]));
        $request->request->remove('key');
        $request->json()->remove('key');
        $provider = $data['provider'];
        if ($this->connection->providerIsFixed()) {
            abort_unless($provider === $this->connection->provider(), 422);
        }

        return [$provider, $data['model'] ?? null, $this->connection->keyIsFixed($provider) ? null : ($data['key'] ?? null)];
    }

    private function check(string $provider, ?string $model, #[\SensitiveParameter] ?string $key): array
    {
        try {
            $found = Check::run($this->connection->client($provider, $model, $key));

            return ['ok' => true, 'message' => __('devium-assistant::messages.connection.'.($found['pdf'] ? 'works' : 'works_without_pdf'))];
        } catch (AiProblem $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        } catch (\Throwable $e) {
            Redactor::report($e);

            return ['ok' => false, 'message' => __('devium-assistant::messages.errors.unexpected')];
        }
    }
}
