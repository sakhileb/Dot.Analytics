<?php

namespace Tests\Feature\Integrity;

use App\Events\Analytics\CriticalInsightDiscovered;
use App\Events\Analytics\PlatformConnected;
use App\Jobs\Analytics\ComputeBusinessDnaJob;
use App\Jobs\Analytics\ComputeMetricsJob;
use App\Jobs\Analytics\GenerateExecutiveBriefingJob;
use App\Jobs\Analytics\RunIntelligenceEngineJob;
use App\Models\CrossPlatformInsight;
use App\Models\ExecutiveBriefing;
use App\Models\IntelligenceEngineRun;
use App\Models\Team;
use App\Services\AiModelRouter;
use App\Services\CrossPlatformIntelligenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\Support\BuildsTeams;
use Tests\Support\FakeAiRouter;
use Tests\TestCase;

/**
 * Audit Q-11 (a retried engine job neither pays for the model twice nor writes twice) and P-05 (the same pattern from
 * repeated runs is one insight, and a critical one notifies once).
 */
class EngineRetryAndDedupeTest extends TestCase
{
    use BuildsTeams, RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([PlatformConnected::class, CriticalInsightDiscovered::class]);
        $this->travelTo(now()->setDate(2026, 11, 20)->setTime(9, 0));

        $this->team = $this->ownerWithTeam()->currentTeam;
        $this->snapshot($this->connect($this->team, 'pulse'), ['reviews' => 3]);
    }

    private function useRouter(FakeAiRouter $router): FakeAiRouter
    {
        $this->app->instance(AiModelRouter::class, $router);
        $this->app->forgetInstance(CrossPlatformIntelligenceService::class);

        return $router;
    }

    private function answer(string $title = 'Reviews are collapsing', string $severity = 'critical'): string
    {
        return json_encode([[
            'title' => $title,
            'narrative' => 'Pulse logged 3 reviews against 40 a week ago.',
            'platforms_involved' => ['pulse'],
            'insight_type' => 'risk',
            'confidence' => 0.9,
            'severity' => $severity,
        ]]);
    }

    private function runOnce(?RunIntelligenceEngineJob $job = null): RunIntelligenceEngineJob
    {
        $job ??= new RunIntelligenceEngineJob($this->team->id, 'community');
        app()->call([$job, 'handle']);

        return $job;
    }

    // ─── P-05: de-duplication ──────────────────────────────────────────────

    public function test_the_same_pattern_from_two_runs_is_one_insight_and_notifies_once(): void
    {
        $this->useRouter(new FakeAiRouter(response: $this->answer()));

        $this->runOnce();
        $this->travel(6)->hours();
        $this->runOnce();

        $this->assertSame(1, CrossPlatformInsight::count());
        Event::assertDispatchedTimes(CriticalInsightDiscovered::class, 1);

        $runs = IntelligenceEngineRun::orderBy('id')->get();
        $this->assertCount(2, $runs);
        $this->assertSame([1, 0], $runs->pluck('insights_generated')->all());
        $this->assertSame('completed', $runs[1]->status);
        // The kept insight now points at the newest evidence.
        $this->assertSame($runs[1]->id, CrossPlatformInsight::sole()->provenance['engine_run_id']);
    }

    public function test_case_punctuation_and_spacing_do_not_make_a_new_insight(): void
    {
        $router = $this->useRouter(new FakeAiRouter(response: $this->answer('Reviews are collapsing')));
        $this->runOnce();

        $router->response = $this->answer('  reviews ARE collapsing!! ');
        $this->runOnce();

        $this->assertSame(1, CrossPlatformInsight::count());
        $this->assertSame(
            CrossPlatformIntelligenceService::dedupeKey(1, 'community', 'risk', 'Reviews are collapsing'),
            CrossPlatformIntelligenceService::dedupeKey(1, 'community', 'risk', 'reviews, are   COLLAPSING.'),
        );
        $this->assertNotSame(
            CrossPlatformIntelligenceService::dedupeKey(1, 'community', 'risk', 'Reviews are collapsing'),
            CrossPlatformIntelligenceService::dedupeKey(2, 'community', 'risk', 'Reviews are collapsing'),
        );
    }

    public function test_a_dismissed_insight_stays_dismissed_when_the_pattern_repeats(): void
    {
        $this->useRouter(new FakeAiRouter(response: $this->answer(severity: 'warning')));
        $this->runOnce();
        CrossPlatformInsight::sole()->dismiss();

        $this->runOnce();

        $this->assertSame('dismissed', CrossPlatformInsight::sole()->status);
    }

    public function test_after_the_window_the_same_pattern_is_a_new_insight(): void
    {
        $this->useRouter(new FakeAiRouter(response: $this->answer()));
        $this->runOnce();

        $this->travel(CrossPlatformIntelligenceService::DEDUPE_WINDOW_DAYS + 1)->days();
        $this->snapshot($this->team->dataSources()->firstOrFail(), ['reviews' => 2]);
        $this->runOnce();

        $this->assertSame(2, CrossPlatformInsight::count());
        Event::assertDispatchedTimes(CriticalInsightDiscovered::class, 2);
    }

    public function test_a_pattern_that_escalates_to_critical_notifies_once(): void
    {
        $router = $this->useRouter(new FakeAiRouter(response: $this->answer(severity: 'warning')));
        $this->runOnce();
        Event::assertNotDispatched(CriticalInsightDiscovered::class);

        $router->response = $this->answer(severity: 'critical');
        $this->runOnce();
        $this->runOnce();

        $this->assertSame(1, CrossPlatformInsight::count());
        $this->assertSame('critical', CrossPlatformInsight::sole()->severity);
        Event::assertDispatchedTimes(CriticalInsightDiscovered::class, 1);
    }

    // ─── Q-11: retries ─────────────────────────────────────────────────────

    public function test_the_job_backs_off_between_its_three_attempts(): void
    {
        $job = new RunIntelligenceEngineJob($this->team->id, 'community');

        $this->assertSame(3, $job->tries);
        $this->assertSame([60, 300], $job->backoff);
        $this->assertNotSame($job->runKey, (new RunIntelligenceEngineJob($this->team->id, 'community'))->runKey);
    }

    public function test_the_run_key_survives_serialisation_so_every_attempt_shares_one_run(): void
    {
        $job = new RunIntelligenceEngineJob($this->team->id, 'community');

        $this->assertSame($job->runKey, unserialize(serialize($job))->runKey);
    }

    public function test_a_retry_of_a_finished_run_does_nothing(): void
    {
        $router = $this->useRouter(new FakeAiRouter(response: $this->answer()));
        $job = $this->runOnce();

        $this->runOnce($job); // the queue retries the same payload

        $this->assertSame(1, IntelligenceEngineRun::count());
        $this->assertSame(1, CrossPlatformInsight::count());
        $this->assertCount(1, $router->prompts);
        Event::assertDispatchedTimes(CriticalInsightDiscovered::class, 1);
    }

    public function test_a_retry_after_the_model_answered_reuses_the_answer_and_the_run(): void
    {
        $router = $this->useRouter(new FakeAiRouter(response: '[]'));
        $job = new RunIntelligenceEngineJob($this->team->id, 'community');

        // An earlier attempt got the model's answer, then died before it finished (the row says so).
        $run = IntelligenceEngineRun::create([
            'team_id' => $this->team->id,
            'engine' => 'community',
            'run_key' => $job->runKey,
            'status' => 'failed',
            'status_reason' => 'Unexpected error while running the engine (RuntimeException).',
            'ai_candidates' => json_decode($this->answer(), true),
            'started_at' => now(),
        ]);

        $this->runOnce($job);

        $this->assertSame([], $router->prompts, 'the paid call must not be repeated');
        $this->assertSame(1, IntelligenceEngineRun::count());
        $run->refresh();
        $this->assertSame('completed', $run->status);
        $this->assertSame(1, $run->insights_generated);
        $this->assertNull($run->ai_candidates);
        $this->assertSame('Reviews are collapsing', CrossPlatformInsight::sole()->title);
    }

    public function test_an_insight_stored_by_an_earlier_attempt_still_counts_for_its_run(): void
    {
        $this->useRouter(new FakeAiRouter(response: $this->answer()));
        $job = $this->runOnce();
        $run = IntelligenceEngineRun::sole();

        // Pretend the first attempt crashed after storing the insight.
        $run->update(['status' => 'failed', 'ai_candidates' => json_decode($this->answer(), true)]);
        $this->runOnce($job);

        $this->assertSame(1, CrossPlatformInsight::count());
        $this->assertSame(1, $run->refresh()->insights_generated);
        Event::assertDispatchedTimes(CriticalInsightDiscovered::class, 1);
    }

    public function test_failed_marks_the_run_failed_with_a_reason_and_no_message(): void
    {
        $job = new RunIntelligenceEngineJob($this->team->id, 'community');
        $run = IntelligenceEngineRun::create([
            'team_id' => $this->team->id,
            'engine' => 'community',
            'run_key' => $job->runKey,
            'status' => 'running',
            'ai_candidates' => [['title' => 'x']],
            'started_at' => now(),
        ]);

        $job->failed(new RuntimeException('secret-token-123 at https://provider.example/key'));

        $run->refresh();
        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('RuntimeException', (string) $run->status_reason);
        $this->assertStringNotContainsString('secret-token-123', (string) $run->status_reason);
        $this->assertNull($run->ai_candidates);
        $this->assertNotNull($run->completed_at);
    }

    public function test_failed_leaves_a_finished_run_alone(): void
    {
        $job = new RunIntelligenceEngineJob($this->team->id, 'community');
        $run = IntelligenceEngineRun::create([
            'team_id' => $this->team->id, 'engine' => 'community', 'run_key' => $job->runKey,
            'status' => 'completed', 'started_at' => now(), 'completed_at' => now(),
        ]);

        $job->failed(new RuntimeException('late timeout'));

        $this->assertSame('completed', $run->refresh()->status);
    }

    public function test_the_other_jobs_record_a_final_failure_without_the_message(): void
    {
        Log::spy();
        $briefing = ExecutiveBriefing::create([
            'team_id' => $this->team->id, 'period' => 'weekly', 'period_date' => '2026-11-20', 'status' => 'generating',
        ]);

        (new GenerateExecutiveBriefingJob($this->team->id, 'weekly', '2026-11-20'))->failed(new RuntimeException('secret-xyz'));
        (new ComputeBusinessDnaJob($this->team->id))->failed(new RuntimeException('secret-xyz'));
        (new ComputeMetricsJob($this->team->id))->failed(new RuntimeException('secret-xyz'));

        $briefing->refresh();
        $this->assertSame('unavailable', $briefing->status);
        $this->assertStringNotContainsString('secret-xyz', (string) $briefing->status_reason);

        Log::shouldHaveReceived('warning')->times(3)->withArgs(
            fn (string $message, array $context) => ! str_contains(json_encode($context), 'secret-xyz') && $context['exception'] === 'RuntimeException'
        );
    }
}
