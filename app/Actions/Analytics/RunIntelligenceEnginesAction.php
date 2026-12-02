<?php

namespace App\Actions\Analytics;

use App\Jobs\Analytics\RunIntelligenceEngineJob;
use App\Models\AnalyticsSnapshot;
use App\Models\IntelligenceEngineRun;
use App\Models\Team;
use App\Services\IntelligenceEngineService;
use Illuminate\Support\Carbon;

/**
 * Dispatches all applicable intelligence engine jobs for a team.
 * Can be triggered manually, from a schedule, or after major data changes.
 *
 * Returns the number of engines dispatched.
 */
class RunIntelligenceEnginesAction
{
    public function __construct(
        private readonly IntelligenceEngineService $engineService,
    ) {}

    public function handle(Team $team, ?array $engineKeys = null): int
    {
        $connected = $team->dataSources()
            ->where('status', 'connected')
            ->pluck('platform')
            ->toArray();

        if (empty($connected)) {
            return 0;
        }

        $activeEngines = $this->engineService->getActiveEngines($connected);

        // If specific engines requested, filter to those
        if ($engineKeys !== null) {
            $activeEngines = array_intersect_key($activeEngines, array_flip($engineKeys));
        }

        $dispatched = 0;
        $delay = 0;

        // EA-8 (F-03): a scheduled run (no engine asked for by name) skips an engine whose last completed run is under a day old and
        // that has seen no new snapshot since. Every engine run is a paid model call; re-running it on data that has not changed
        // spent a two-platform team's whole monthly allowance by about day 18, after which briefings and Ask were refused.
        $newest = $engineKeys === null
            ? AnalyticsSnapshot::withoutGlobalScopes()->where('team_id', $team->id)->max('created_at')
            : null;

        foreach (array_keys($activeEngines) as $engineKey) {
            if ($newest !== null && $this->unchangedSinceLastRun($team, (string) $engineKey, (string) $newest)) {
                continue;
            }

            RunIntelligenceEngineJob::dispatch($team->id, $engineKey)
                ->delay(now()->addSeconds($delay));
            $delay += 5;
            $dispatched++;
        }

        return $dispatched;
    }

    private function unchangedSinceLastRun(Team $team, string $engine, string $newestSnapshot): bool
    {
        $last = IntelligenceEngineRun::query()
            ->where('team_id', $team->id)
            ->where('engine', $engine)
            ->whereIn('status', ['completed', 'no_data'])
            ->max('completed_at');

        return $last !== null
            && Carbon::parse($last)->gt(now()->subDay())
            && Carbon::parse($newestSnapshot)->lte(Carbon::parse($last));
    }
}
