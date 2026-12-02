<?php

namespace Tests\Feature;

use App\Actions\Analytics\RunIntelligenceEnginesAction;
use App\Actions\Jetstream\InviteTeamMember;
use App\Jobs\Analytics\RunIntelligenceEngineJob;
use App\Models\AnalyticsAlert;
use App\Models\AnalyticsSnapshot;
use App\Models\DataSource;
use App\Models\IntelligenceEngineRun;
use App\Models\Team;
use App\Models\User;
use App\Notifications\CriticalAlertTriggered;
use App\Services\IntelligenceEngineService;
use App\Services\Metrics\ComputeMetrics;
use App\Services\Metrics\MetricAnomalyDetector;
use App\Services\Metrics\SnapshotIngestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BuildsTeams;
use Tests\TestCase;

/**
 * EA-8: what the independent reviewers found, and the fixes for it.
 */
class IndependentReviewFixesTest extends TestCase
{
    use BuildsTeams, RefreshDatabase;

    private Team $team;

    private string $company;

    private DataSource $source;

    protected function setUp(): void
    {
        parent::setUp();

        $this->team = $this->ownerWithTeam()->currentTeam;
        $this->company = $this->linkCompany($this->team);
        $this->source = DataSource::factory()->create(['team_id' => $this->team->id, 'platform' => 'tasks', 'status' => 'connected']);
        $this->travelTo(now()->setDate(2026, 10, 18)->setTime(9, 0)); // a Sunday
    }

    /** @param  list<int>  $values  oldest first, the last one on 2026-10-17 */
    private function series(array $values): void
    {
        $count = count($values);

        foreach ($values as $i => $value) {
            $day = now()->utc()->startOfDay()->subDays($count - $i)->format('Y-m-d');
            app(SnapshotIngestService::class)->ingest($this->source, $this->snapshotBody($this->company, 'tasks', ['overdue' => $value], "{$day}T06:00:00Z"), 'webhook');
        }
    }

    private function detect(): array
    {
        app(ComputeMetrics::class)->forTeam($this->team);

        return app(MetricAnomalyDetector::class)->detectForTeam($this->team);
    }

    public function test_a_quiet_weekend_is_not_an_anomaly(): void
    {
        $values = [];
        for ($d = 35; $d >= 1; $d--) {
            $values[] = in_array(now()->utc()->startOfDay()->subDays($d)->dayOfWeek, [0, 6], true) ? 60 : 100;
        }
        $this->series($values); // the last point, Saturday 17 October, is 60: the same as every Saturday before it

        $this->detect();

        $this->assertSame(0, AnalyticsAlert::withoutGlobalScopes()->count());
    }

    public function test_a_level_that_shifted_and_stayed_is_one_alert_not_one_a_day(): void
    {
        $this->series([10, 11, 9, 10, 12, 10, 8, 10, 40]);
        $this->detect();
        $this->assertSame(1, AnalyticsAlert::withoutGlobalScopes()->count());

        $this->travelTo(now()->addDay());
        app(SnapshotIngestService::class)->ingest($this->source, $this->snapshotBody($this->company, 'tasks', ['overdue' => 41], '2026-10-18T06:00:00Z'), 'webhook');
        $this->detect();

        $this->assertSame(1, AnalyticsAlert::withoutGlobalScopes()->count(), '41 is the same shift as 40');
    }

    public function test_a_second_compute_run_writes_nothing_and_attempts_no_inserts(): void
    {
        $this->series([10, 11, 9, 10, 12]);
        app(ComputeMetrics::class)->forTeam($this->team);

        DB::enableQueryLog();
        $summary = app(ComputeMetrics::class)->forTeam($this->team);
        $inserts = collect(DB::getQueryLog())->filter(fn ($q) => str_starts_with(strtolower($q['query']), 'insert into "computed_metrics"'))->count();
        DB::disableQueryLog();

        $this->assertSame(0, $summary['metrics_written']);
        $this->assertSame(0, $inserts, 'the existing rows are found, so nothing is inserted again');
    }

    public function test_a_scheduled_engine_run_skips_unchanged_data_but_not_new_data_or_a_named_engine(): void
    {
        Queue::fake();
        $this->series([10, 11, 9]);
        IntelligenceEngineRun::query()->delete(); // ingesting already ran the engines once (the queue is synchronous in tests)
        $action = app(RunIntelligenceEnginesAction::class);

        $first = $action->handle($this->team);
        $this->assertGreaterThan(0, $first);

        // Every engine has now completed, after the newest snapshot.
        $this->travelTo(now()->addHour());
        foreach (Queue::pushed(RunIntelligenceEngineJob::class) as $job) {
            IntelligenceEngineRun::create(['team_id' => $this->team->id, 'engine' => $job->engineKey ?? 'x', 'status' => 'completed', 'started_at' => now(), 'completed_at' => now()]);
        }
        $engines = app(IntelligenceEngineService::class)->getActiveEngines(['tasks']);
        foreach (array_keys($engines) as $key) {
            IntelligenceEngineRun::updateOrCreate(['team_id' => $this->team->id, 'engine' => $key, 'status' => 'completed'], ['started_at' => now(), 'completed_at' => now()]);
        }
        Queue::fake();

        $this->assertSame(0, $action->handle($this->team), 'nothing changed in the last day, so no paid model call');
        $this->assertSame(1, $action->handle($this->team, [array_key_first($engines)]), 'an engine asked for by name always runs');

        $this->travelTo(now()->addMinutes(5));
        AnalyticsSnapshot::withoutGlobalScopes()->where('team_id', $this->team->id)->latest('id')->first()?->forceFill(['created_at' => now()])->save();
        $this->assertGreaterThan(0, $action->handle($this->team), 'a snapshot newer than the last run brings them back');

        $this->travelTo(now()->addDays(2));
        $this->assertGreaterThan(0, $action->handle($this->team), 'after a day they run again whatever happened');
    }

    public function test_an_invited_address_is_kept_in_lower_case(): void
    {
        Mail::fake();
        $owner = $this->team->owner;

        app(InviteTeamMember::class)->invite($owner, $this->team, '  Bob@Example.COM ', 'editor');

        $this->assertSame('bob@example.com', $this->team->teamInvitations()->value('email'));
    }

    public function test_the_alert_mail_links_to_the_company_and_names_it(): void
    {
        $alert = AnalyticsAlert::withoutGlobalScopes()->create(['team_id' => $this->team->id, 'title' => 'T', 'description' => 'D', 'severity' => 'critical', 'status' => 'open', 'triggered_at' => now(), 'dedupe_key' => 'x']);
        $mail = (new CriticalAlertTriggered($alert))->toMail($this->team->owner);

        $this->assertSame(route('notifications.team', ['team' => $this->team->id]), $mail->actionUrl);
        $this->assertStringContainsString($this->team->name, implode(' ', array_map('strval', $mail->outroLines)));
        $this->assertStringContainsString(route('me.preferences'), implode(' ', array_map('strval', $mail->outroLines)));
    }

    public function test_forgot_password_has_its_own_title_and_an_h1(): void
    {
        $html = $this->get('/forgot-password')->assertOk()->getContent();

        $this->assertStringContainsString('<title>Reset your password · Dot.Analytics</title>', $html);
        $this->assertSame(1, substr_count($html, '<h1'));
    }

    public function test_the_default_avatar_is_drawn_here_and_names_nobody_to_a_third_party(): void
    {
        $url = (new User(['name' => 'Test User']))->profile_photo_url;

        $this->assertStringStartsWith('data:image/svg+xml;base64,', $url);
        $this->assertStringContainsString('>TU<', base64_decode(substr($url, strlen('data:image/svg+xml;base64,'))));
        $this->assertStringNotContainsString('ui-avatars.com', $url);
    }

    public function test_the_suite_has_the_memory_it_needs_and_env_variants_are_ignored(): void
    {
        $this->assertStringContainsString('name="memory_limit"', file_get_contents(base_path('phpunit.xml')));
        $this->assertStringContainsString('.env.*', file_get_contents(base_path('.gitignore')));
    }
}
