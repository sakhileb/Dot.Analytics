<?php

namespace Tests\Feature\Operations;

use App\Http\Controllers\SchedulerProbeController;
use App\Jobs\QueueHeartbeat;
use App\Support\EssentialCron;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Audit O-02: the scheduler and the cron queue worker each leave a heartbeat, and GET /up/scheduler turns a stale one
 * into a 503 a watchdog can see.
 */
class SchedulerHeartbeatTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        Cache::forget(SchedulerProbeController::SCHEDULER_KEY);
        Cache::forget(QueueHeartbeat::KEY);
    }

    private function beats(?int $schedulerAgo, ?int $queueAgo): void
    {
        foreach ([SchedulerProbeController::SCHEDULER_KEY => $schedulerAgo, QueueHeartbeat::KEY => $queueAgo] as $key => $ago) {
            $ago === null ? Cache::forget($key) : Cache::forever($key, now()->subSeconds($ago)->toIso8601String());
        }
    }

    public function test_fresh_heartbeats_answer_200_with_the_queue_figures(): void
    {
        $this->beats(40, 240);
        config(['queue.default' => 'database']);
        DB::table('jobs')->insert([
            ['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => now()->getTimestamp(), 'created_at' => now()->subSeconds(90)->getTimestamp()],
            ['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => now()->getTimestamp(), 'created_at' => now()->subSeconds(30)->getTimestamp()],
        ]);
        DB::table('failed_jobs')->insert(['uuid' => 'a1', 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()]);

        $this->getJson('/up/scheduler')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson([
                'status' => 'ok',
                'scheduler_age_seconds' => 40,
                'queue_age_seconds' => 240,
                'pending_jobs' => 2,
                'oldest_pending_age_seconds' => 90,
                'failed_jobs' => 1,
                'scheduler' => ['age_seconds' => 40, 'stale_after' => 180],
                'queue' => ['age_seconds' => 240, 'stale_after' => 600],
            ]);
    }

    public function test_a_stale_scheduler_answers_503(): void
    {
        $this->beats(181, 10);

        $this->getJson('/up/scheduler')->assertStatus(503)->assertJsonPath('status', 'stale')->assertJsonPath('scheduler_age_seconds', 181);
    }

    public function test_a_live_scheduler_cannot_vouch_for_a_dead_worker(): void
    {
        $this->beats(5, 601);

        $this->getJson('/up/scheduler')->assertStatus(503)->assertJsonPath('queue_age_seconds', 601);
    }

    public function test_no_heartbeat_yet_answers_503_with_nulls_and_needs_no_sign_in(): void
    {
        $this->getJson('/up/scheduler')
            ->assertStatus(503)
            ->assertJsonPath('scheduler_age_seconds', null)
            ->assertJsonPath('queue_age_seconds', null)
            ->assertHeaderMissing('Set-Cookie');
    }

    public function test_the_probe_is_throttled(): void
    {
        $this->beats(1, 1);
        for ($i = 0; $i < 60; $i++) {
            $this->getJson('/up/scheduler')->assertOk();
        }

        $this->getJson('/up/scheduler')->assertStatus(429);
    }

    public function test_the_command_records_the_scheduler_and_the_worker_records_the_queue(): void
    {
        $this->artisan('dot:heartbeat')->assertSuccessful(); // sync queue in tests: the worker heartbeat runs at once

        $this->assertSame(now()->toIso8601String(), Cache::get(SchedulerProbeController::SCHEDULER_KEY));
        $this->assertSame(now()->toIso8601String(), Cache::get(QueueHeartbeat::KEY));
        $this->getJson('/up/scheduler')->assertOk()->assertJsonPath('scheduler_age_seconds', 0);
    }

    public function test_the_command_queues_the_worker_heartbeat_without_running_it(): void
    {
        Queue::fake();

        $this->artisan('dot:heartbeat')->assertSuccessful();

        Queue::assertPushed(QueueHeartbeat::class, 1);
        $this->assertNull(Cache::get(QueueHeartbeat::KEY));
    }

    public function test_the_heartbeat_runs_every_minute_even_in_essential_only_mode(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'dot:heartbeat'));

        $this->assertNotNull($event, 'dot:heartbeat must be scheduled');
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue(EssentialCron::isEssential($event));
    }
}
