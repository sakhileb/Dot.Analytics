<?php

namespace App\Http\Controllers;

use App\Jobs\QueueHeartbeat;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Public liveness probe for the cron-driven scheduler and queue worker (audit O-02), GET /up/scheduler.
 *
 * Same contract as the sibling Dot platforms (status ok/stale, scheduler.age_seconds, queue.age_seconds) so one
 * watchdog shape fits all of them, plus flat fields for the queue's depth. 200 while both heartbeats are fresh, 503
 * otherwise; an age of null means none was ever recorded (first deploy, or the cache store was reset). It carries
 * counts and ages only: no job names, payloads, paths or exception text.
 */
class SchedulerProbeController extends Controller
{
    public const SCHEDULER_KEY = 'dot.scheduler_heartbeat';

    /** `dot:heartbeat` runs every minute; three missed minutes is stale. */
    public const SCHEDULER_STALE_SECONDS = 180;

    /** The cron worker starts every second minute and stops when idle; ten minutes without a heartbeat is stale. */
    public const QUEUE_STALE_SECONDS = 600;

    public function __invoke(): JsonResponse
    {
        $scheduler = $this->age(self::SCHEDULER_KEY);
        $queue = $this->age(QueueHeartbeat::KEY);

        $healthy = $scheduler !== null && $scheduler <= self::SCHEDULER_STALE_SECONDS
            && $queue !== null && $queue <= self::QUEUE_STALE_SECONDS;

        [$pending, $oldest] = $this->pendingJobs();

        return response()->json([
            'status' => $healthy ? 'ok' : 'stale',
            'scheduler_age_seconds' => $scheduler,
            'queue_age_seconds' => $queue,
            'pending_jobs' => $pending,
            'oldest_pending_age_seconds' => $oldest,
            'failed_jobs' => $this->failedJobs(),
            'scheduler' => ['age_seconds' => $scheduler, 'stale_after' => self::SCHEDULER_STALE_SECONDS],
            'queue' => ['age_seconds' => $queue, 'stale_after' => self::QUEUE_STALE_SECONDS],
        ], $healthy ? 200 : 503, ['Cache-Control' => 'no-store']);
    }

    private function age(string $key): ?int
    {
        try {
            $value = Cache::get($key);
        } catch (Throwable) {
            return null;
        }

        return is_string($value) ? max(0, (int) floor(Carbon::parse($value)->diffInSeconds(now()))) : null;
    }

    /**
     * Jobs waiting on the database queue and the age of the oldest; nulls for any other driver or when the table
     * cannot be read.
     *
     * @return array{0: int|null, 1: int|null}
     */
    private function pendingJobs(): array
    {
        $config = (array) config('queue.connections.'.config('queue.default'));
        if (($config['driver'] ?? null) !== 'database') {
            return [null, null];
        }

        try {
            $jobs = DB::connection($config['connection'] ?? null)->table($config['table'] ?? 'jobs');
            $pending = (clone $jobs)->count();
            $oldest = $pending > 0 ? (clone $jobs)->min('created_at') : null;
        } catch (Throwable) {
            return [null, null];
        }

        return [$pending, $oldest === null ? null : max(0, now()->getTimestamp() - (int) $oldest)];
    }

    private function failedJobs(): ?int
    {
        $config = (array) config('queue.failed');
        if (! in_array($config['driver'] ?? null, ['database', 'database-uuids'], true)) {
            return null;
        }

        try {
            return DB::connection($config['database'] ?? null)->table($config['table'] ?? 'failed_jobs')->count();
        } catch (Throwable) {
            return null;
        }
    }
}
