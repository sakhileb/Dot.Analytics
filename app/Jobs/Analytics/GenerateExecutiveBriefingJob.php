<?php

namespace App\Jobs\Analytics;

use App\Models\ExecutiveBriefing;
use App\Models\Team;
use App\Services\AiModelRouter;
use App\Services\IntelligenceEngineService;
use App\Services\Metrics\MetricsContextBuilder;
use App\Services\Notifications\TeamNotifier;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Generates an AI-powered executive intelligence briefing for a team.
 * Briefings are created daily, weekly, and monthly and summarise
 * the most important signals, risks, and recommended actions.
 */
class GenerateExecutiveBriefingJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 180;

    public function __construct(
        public readonly int $teamId,
        public readonly string $period = 'weekly',
        public readonly string $periodDate = '',
    ) {}

    public function handle(AiModelRouter $aiRouter, IntelligenceEngineService $engineService, ?MetricsContextBuilder $metricsBuilder = null): void
    {
        $team = Team::find($this->teamId);
        if (! $team) {
            return;
        }

        $date = $this->periodDate ?: now()->toDateString();

        $briefing = ExecutiveBriefing::firstOrCreate(
            ['team_id' => $this->teamId, 'period' => $this->period, 'period_date' => $date],
            ['status' => 'generating'],
        );

        if ($briefing->status === 'ready') {
            return; // Already generated
        }

        $connected = $team->dataSources()->where('status', 'connected')->pluck('platform')->toArray();
        $activeEngines = $engineService->getActiveEngines($connected);

        $insights = $team->crossPlatformInsights()
            ->whereIn('status', ['new', 'reviewed'])
            ->orderByDesc('created_at')
            ->limit(10)
            ->get();

        $metrics = ($metricsBuilder ?? new MetricsContextBuilder)->build($team);

        // A briefing summarises real insights and real computed metrics. With neither
        // (or no provider) there is nothing truthful to say: record that the briefing
        // is unavailable rather than storing placeholder text as one.
        if ($insights->isEmpty() && ! $metrics['has_data']) {
            $this->markUnavailable($briefing, 'No data yet: there are no insights and no reported metrics to summarise. Connect a platform and let it send a snapshot.');

            return;
        }

        if (! $aiRouter->hasProvider()) {
            $this->markUnavailable($briefing, 'No AI provider is configured, so a briefing cannot be written.');

            return;
        }

        $recentInsights = $insights->isEmpty()
            ? '(none)'
            : $insights->map(fn ($i) => "- [{$i->severity}] {$i->title}: {$i->narrative}")->join("\n");

        $prompt = <<<PROMPT
You are Dot.Analytics preparing an executive {$this->period} intelligence briefing for {$team->name}.

Organisation has {$this->countOf($connected)} connected platforms and {$this->countOf(array_keys($activeEngines))} active intelligence engines.

Insights derived from the organisation's real ingested data (use ONLY these and the metrics below; do not invent facts):
{$recentInsights}

Real computed metrics (latest value and change since the previous report; "no data yet" and STALE entries must not be treated as current):
{$metrics['block']}

Generate a concise executive briefing grounded strictly in the insights and metrics above. Return JSON only:
{
  "summary": "2-3 sentence executive summary",
  "highlights": ["positive signal 1", "positive signal 2"],
  "risks": ["risk 1", "risk 2"],
  "recommendations": [
    {"title": "...", "rationale": "...", "priority": "high"}
  ]
}
PROMPT;

        $response = $aiRouter->completeStrict($prompt, 'briefing', $this->teamId);

        if ($response === null) {
            $this->markUnavailable($briefing, 'The AI provider did not return a response.');

            return;
        }

        $parsed = $this->parseJsonObject($response);
        if (! $parsed || trim((string) ($parsed['summary'] ?? '')) === '') {
            $this->markUnavailable($briefing, 'The AI response could not be parsed as a briefing.');

            return;
        }

        $briefing->update([
            'status' => 'ready',
            'status_reason' => null,
            'summary' => $parsed['summary'],
            'highlights' => is_array($parsed['highlights'] ?? null) ? $parsed['highlights'] : [],
            'risks' => is_array($parsed['risks'] ?? null) ? $parsed['risks'] : [],
            'recommendations' => is_array($parsed['recommendations'] ?? null) ? $parsed['recommendations'] : [],
            'engines_consulted' => array_keys($activeEngines),
            'insight_count' => $insights->count(),
            'provenance' => [
                'insight_ids' => $insights->pluck('id')->sort()->values()->all(),
                'metric_keys' => $metrics['metric_keys'],
                'alert_ids' => $metrics['alert_ids'],
                'generated_at' => now()->toIso8601String(),
            ],
        ]);

        // Only a briefing that was really written gets here (every unavailable path returned
        // above), and the job returns early for one that is already ready, so this is once.
        app(TeamNotifier::class)->briefingReady($briefing->refresh());
    }

    /**
     * Every attempt failed: a briefing left "generating" would spin forever on the dashboard, so it becomes
     * unavailable with a reason (exception class only, never its message).
     */
    public function failed(?Throwable $exception = null): void
    {
        $briefing = ExecutiveBriefing::withoutGlobalScopes()
            ->where('team_id', $this->teamId)
            ->where('period', $this->period)
            ->where('period_date', $this->periodDate ?: now()->toDateString())
            ->where('status', 'generating')
            ->first();

        if ($briefing) {
            $this->markUnavailable($briefing, 'The briefing could not be generated this time; it will be tried again on the next run.');
        }

        Log::warning('Executive briefing job failed.', [
            'job' => class_basename($this),
            'team_id' => $this->teamId,
            'period' => $this->period,
            'exception' => $exception ? class_basename($exception) : null,
        ]);
    }

    private function markUnavailable(ExecutiveBriefing $briefing, string $reason): void
    {
        $briefing->update([
            'status' => 'unavailable',
            'status_reason' => $reason,
            'summary' => null,
            'highlights' => [],
            'risks' => [],
            'recommendations' => [],
        ]);
    }

    /** @return array<string, mixed>|null */
    private function parseJsonObject(string $raw): ?array
    {
        if (! preg_match('/\{.*\}/s', $raw, $m)) {
            return null;
        }
        $decoded = json_decode($m[0], true);

        return is_array($decoded) ? $decoded : null;
    }

    private function countOf(array $arr): int
    {
        return count($arr);
    }
}
