<?php

namespace Tests\Feature;

use App\Services\AiModelRouter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\BuildsTeams;
use Tests\TestCase;

/**
 * EA-6: the AI provider call goes through the Http client (so it can be faked and retried), a busy moment is asked
 * again while a refusal that will not change is not, and a test can never reach a real server.
 */
class AiClientAndGatesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.anthropic.key' => 'test-key', 'services.ai.timeout' => 5]);
        // The retry waits are part of the behaviour, not of the test.
        Http::preventStrayRequests();
    }

    private function answer(string $text = 'The answer.'): array
    {
        return ['content' => [['text' => $text]], 'usage' => ['input_tokens' => 11, 'output_tokens' => 7]];
    }

    public function test_a_busy_moment_is_asked_again_and_the_second_answer_is_used(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::sequence()->push('overloaded', 529)->push($this->answer())]);

        $text = app(AiModelRouter::class)->completeStrict('Say it', 'query', null, null, 64);

        $this->assertSame('The answer.', $text);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => $request->hasHeader('x-api-key', 'test-key') && $request['messages'][0]['content'] === 'Say it');
    }

    public function test_a_bad_key_is_not_asked_again_and_gives_no_answer(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response(['error' => 'invalid x-api-key'], 401)]);

        $this->assertNull(app(AiModelRouter::class)->completeStrict('Say it', 'query', null, null, 64));

        // One request per model in the chain, never a repeat of the same refused request.
        Http::assertSentCount(count(array_unique(array_map(fn ($r) => $r->data()['model'], Http::recorded()->map(fn ($pair) => $pair[0])->all()))));
    }

    public function test_a_dropped_connection_is_asked_again(): void
    {
        $calls = 0;
        Http::fake(['api.anthropic.com/*' => function () use (&$calls) {
            if (++$calls === 1) {
                throw new ConnectionException('reset');
            }

            return Http::response($this->answer('Back again.'));
        }]);

        $this->assertSame('Back again.', app(AiModelRouter::class)->completeStrict('Say it', 'query', null, null, 64));
    }

    public function test_a_test_cannot_reach_a_real_server(): void
    {
        $this->expectException(\RuntimeException::class);

        // No fake is set up for this address: the suite-wide guard refuses it.
        Http::get('https://example.com/');
    }

    public function test_the_snapshot_helper_dates_its_snapshots_relative_to_now(): void
    {
        $this->travelTo('2031-03-01 12:00:00');

        $body = (new class
        {
            use BuildsTeams;

            public function body(): array
            {
                return $this->snapshotBody('c', 'tasks', ['open' => 1]);
            }
        })->body();

        $this->assertSame('2031-02-28T06:00:00Z', $body['taken_at']);
    }

    public function test_the_phpstan_baseline_exists_and_the_ci_gate_no_longer_swallows_failures(): void
    {
        $this->assertFileExists(base_path('phpstan-baseline.neon'));
        $this->assertStringNotContainsString('|| true', file_get_contents(base_path('.github/workflows/ci.yml')));
    }
}
