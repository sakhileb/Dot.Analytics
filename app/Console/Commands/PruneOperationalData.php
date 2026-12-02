<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * EA-4 (D-11, P-04, D-08): removes what only ever grew. Each table has its own retention (config/retention.php). Rows go
 * in small batches so a prune never holds SQLite's write lock for long, and the address and browser on old audit rows are
 * cleared first, long before the row itself is removed. The library's own tables are pruned by intelligence:prune.
 */
class PruneOperationalData extends Command
{
    private const BATCH = 500;

    protected $signature = 'analytics:prune {--dry-run : Count what would go, change nothing}';

    protected $description = 'Delete old report runs, engine runs, usage, resolved alerts, notifications, audit rows and the like, as configured in config/retention.php.';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $cut = fn (string $key): ?\Illuminate\Support\Carbon => (int) config("retention.{$key}") > 0 ? now()->subDays((int) config("retention.{$key}")) : null;

        $counts = [
            'report_runs' => $this->remove('report_runs', 'created_at', $cut('report_runs_days'), $dry),
            'intelligence_engine_runs' => $this->remove('intelligence_engine_runs', 'created_at', $cut('engine_runs_days'), $dry),
            'ai_model_usage' => $this->remove('ai_model_usage', 'created_at', $cut('ai_usage_days'), $dry),
            'analytics_alerts (resolved)' => $this->remove('analytics_alerts', 'resolved_at', $cut('resolved_alerts_days'), $dry),
            'team_invitations' => $this->remove('team_invitations', 'created_at', $cut('invitations_days'), $dry),
            'notifications (read)' => $this->remove('notifications', 'read_at', $cut('read_notifications_days'), $dry),
            'notifications (unread)' => $this->remove('notifications', 'created_at', $cut('unread_notifications_days'), $dry),
            'failed_jobs' => $this->remove('failed_jobs', 'failed_at', $cut('failed_jobs_days'), $dry),
            'audit_logs (address cleared)' => $this->scrubAddresses($cut('audit_ip_days'), $dry),
            'audit_logs' => $this->remove('audit_logs', 'occurred_at', $cut('audit_days'), $dry),
            'analytics_snapshots' => $this->remove('analytics_snapshots', 'captured_at', $cut('snapshots_days'), $dry),
            'computed_metrics' => $this->remove('computed_metrics', 'observed_at', $cut('metrics_days'), $dry),
        ];

        foreach ($counts as $what => $count) {
            $this->line(($dry ? 'Would remove ' : 'Removed ')."{$count} {$what}.");
        }

        return self::SUCCESS;
    }

    private function remove(string $table, string $column, ?Carbon $before, bool $dry): int
    {
        if ($before === null) {
            return 0;
        }

        $query = fn () => DB::table($table)->whereNotNull($column)->where($column, '<', $before);

        if ($table === 'notifications' && $column === 'created_at') {
            $query = fn () => DB::table($table)->whereNull('read_at')->where($column, '<', $before);
        }

        if ($dry) {
            return $query()->count();
        }

        $total = 0;

        do {
            $ids = $query()->limit(self::BATCH)->pluck('id');
            $gone = $ids->isEmpty() ? 0 : DB::table($table)->whereIn('id', $ids)->delete();
            $total += $gone;
        } while ($gone === self::BATCH);

        return $total;
    }

    private function scrubAddresses(?Carbon $before, bool $dry): int
    {
        if ($before === null) {
            return 0;
        }

        $query = fn () => DB::table('audit_logs')->where('occurred_at', '<', $before)->where(fn ($q) => $q->whereNotNull('ip_address')->orWhereNotNull('user_agent'));

        return $dry ? $query()->count() : $query()->update(['ip_address' => null, 'user_agent' => null]);
    }
}
