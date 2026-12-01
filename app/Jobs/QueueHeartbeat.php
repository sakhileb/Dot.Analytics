<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Proves the cron-driven queue worker actually drains jobs, not just that the scheduler fires: `dot:heartbeat`
 * dispatches this every minute and only a worker that runs it can refresh the time /up/scheduler reads. Unique while
 * queued, so a dead worker leaves one waiting heartbeat behind, not one per minute.
 */
class QueueHeartbeat implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public const KEY = 'dot.queue_heartbeat';

    public int $tries = 1;

    /** Seconds the "one waiting" lock lasts if a heartbeat is lost without running. */
    public int $uniqueFor = 600;

    public function handle(): void
    {
        Cache::forever(self::KEY, now()->toIso8601String());
    }
}
