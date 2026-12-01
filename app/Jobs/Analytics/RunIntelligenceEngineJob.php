<?php

namespace App\Jobs\Analytics;

use App\Models\IntelligenceEngineRun;
use App\Models\Team;
use App\Services\CrossPlatformIntelligenceService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Runs a single intelligence engine for a team asynchronously.
 * Dispatched when a platform connects, on a schedule, or manually.
 *
 * All generation rules (real snapshots only, no canned text, provenance) live in
 * CrossPlatformIntelligenceService so every entry point behaves identically.
 *
 * Retries (audit Q-11): the run key is fixed when the job is dispatched and travels in the payload, so every attempt
 * works on the same IntelligenceEngineRun row. An attempt after a finished run does nothing, an attempt after the model
 * already answered reuses that answer (no second paid call), and repeated insights update rather than duplicate.
 */
class RunIntelligenceEngineJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** Seconds before the second and third attempts: give a struggling provider time to recover. */
    public array $backoff = [60, 300];

    public int $timeout = 120;

    public readonly string $runKey;

    public function __construct(
        public readonly int $teamId,
        public readonly string $engine,
        ?string $runKey = null,
    ) {
        $this->runKey = $runKey ?? (string) Str::uuid();
    }

    public function handle(CrossPlatformIntelligenceService $service): void
    {
        $team = Team::find($this->teamId);
        if (! $team) {
            return;
        }

        $service->runEngine($team, $this->engine, $this->runKey);
    }

    /**
     * Every attempt failed (or the worker killed it on timeout): record that on the run, so the dashboard does not show
     * it "running" forever. Exception class only; messages can carry provider URLs or payloads.
     */
    public function failed(?Throwable $exception = null): void
    {
        $reason = 'The engine job gave up after its retries'.($exception ? ' ('.class_basename($exception).').' : '.');

        IntelligenceEngineRun::withoutGlobalScopes()
            ->where('team_id', $this->teamId)
            ->where('run_key', $this->runKey)
            ->whereNotIn('status', ['completed', 'no_data', 'skipped'])
            ->update([
                'status' => 'failed',
                'status_reason' => $reason,
                'ai_candidates' => null,
                'completed_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]);

        Log::warning('Intelligence engine job failed.', [
            'job' => class_basename($this),
            'team_id' => $this->teamId,
            'engine' => $this->engine,
            'exception' => $exception ? class_basename($exception) : null,
        ]);
    }
}
