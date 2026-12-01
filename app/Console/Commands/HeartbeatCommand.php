<?php

namespace App\Console\Commands;

use App\Http\Controllers\SchedulerProbeController;
use App\Jobs\QueueHeartbeat;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Audit O-02: the scheduler's own heartbeat. Scheduled every minute (routes/console.php); its name contains
 * "heartbeat", so it keeps running while config('dot_cron.essential_only') pauses everything else. It records that the
 * scheduler ran and queues a QueueHeartbeat, which records that the worker ran. GET /up/scheduler reports both ages.
 */
class HeartbeatCommand extends Command
{
    protected $signature = 'dot:heartbeat';

    protected $description = 'Record a scheduler heartbeat and queue a worker heartbeat for /up/scheduler';

    public function handle(): int
    {
        Cache::forever(SchedulerProbeController::SCHEDULER_KEY, now()->toIso8601String());
        QueueHeartbeat::dispatch();

        return self::SUCCESS;
    }
}
