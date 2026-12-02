<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Intelligence\SearchLog;
use App\Support\MaskPersonalData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * EA-4: what only ever grew is pruned on a schedule, addresses on old audit rows are cleared first, and free text typed into
 * the public search never keeps someone's email, ID number or phone number.
 */
class RetentionAndMaskingTest extends TestCase
{
    use RefreshDatabase;

    public function test_search_questions_lose_emails_id_numbers_and_phone_numbers_but_keep_years(): void
    {
        $this->assertSame('exports to [email] gdp 2025 2026', MaskPersonalData::text('exports to Jane.Doe@Example.co.za gdp 2025 2026'));
        $this->assertSame('who is [id number]', MaskPersonalData::text('who is 8001015009087'));
        $this->assertSame('who is [id number]', MaskPersonalData::text('who is 800101 5009 087'));
        $this->assertSame('call [number] now', MaskPersonalData::text('call +27 82 123 4567 now'));
        $this->assertSame('call [number] now', MaskPersonalData::text('call 082-123-4567 now'));
        $this->assertSame('inflation 2025-12-02 cpi 4.5', MaskPersonalData::text('inflation 2025-12-02 cpi 4.5'));
    }

    public function test_a_stored_question_is_masked(): void
    {
        SearchLog::record('Contact Me@X.org about 8001015009087', 0);

        $this->assertSame('contact [email] about [id number]', SearchLog::query()->value('query'));
    }

    private function team(): int
    {
        return DB::table('teams')->insertGetId(['name' => 'Co', 'user_id' => DB::table('users')->insertGetId(['name' => 'U', 'email' => 'u@x.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]), 'personal_team' => false, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_the_prune_removes_only_what_is_past_its_retention_and_clears_old_addresses_first(): void
    {
        $team = $this->team();
        $row = fn (string $when, array $more = []) => $more + ['team_id' => $team, 'actor_type' => 'user', 'event' => 'login', 'occurred_at' => now()->subDays((int) $when), 'ip_address' => '203.0.113.7', 'user_agent' => 'Agent'];

        DB::table('audit_logs')->insert($row('10'));
        DB::table('audit_logs')->insert($row('120'));
        DB::table('audit_logs')->insert($row('800'));
        DB::table('failed_jobs')->insert(['uuid' => 'a', 'connection' => 'x', 'queue' => 'x', 'payload' => '{}', 'exception' => 'e', 'failed_at' => now()->subDays(40)]);
        DB::table('failed_jobs')->insert(['uuid' => 'b', 'connection' => 'x', 'queue' => 'x', 'payload' => '{}', 'exception' => 'e', 'failed_at' => now()->subDays(2)]);

        $this->artisan('analytics:prune')->assertSuccessful();

        $this->assertSame(2, DB::table('audit_logs')->count(), 'the 800-day row is gone, the others stay');
        $this->assertSame(1, DB::table('audit_logs')->whereNotNull('ip_address')->count(), 'only the 10-day row keeps its address');
        $this->assertSame(1, DB::table('failed_jobs')->count());
    }

    public function test_a_dry_run_changes_nothing_and_a_zero_keeps_a_table_for_ever(): void
    {
        $team = $this->team();
        DB::table('audit_logs')->insert(['team_id' => $team, 'actor_type' => 'user', 'event' => 'login', 'occurred_at' => now()->subDays(900), 'ip_address' => '1.2.3.4']);

        $this->artisan('analytics:prune', ['--dry-run' => true])->expectsOutputToContain('Would remove')->assertSuccessful();
        $this->assertSame(1, DB::table('audit_logs')->whereNotNull('ip_address')->count());

        config(['retention.audit_days' => 0, 'retention.audit_ip_days' => 0]);
        $this->artisan('analytics:prune')->assertSuccessful();
        $this->assertSame(1, DB::table('audit_logs')->count());
        $this->assertNotNull(DB::table('audit_logs')->value('ip_address'));
    }

    public function test_the_prune_is_scheduled_daily_and_the_ai_usage_table_has_a_time_index(): void
    {
        $this->artisan('schedule:list')->run();

        $event = collect(Schedule::events())->first(fn ($e) => str_contains((string) $e->command, 'analytics:prune'));
        $this->assertNotNull($event);
        $this->assertSame('45 1 * * *', $event->expression);
        $this->assertTrue(Schema::hasIndex('ai_model_usage', 'ai_model_usage_created_at_index'));
        $this->assertTrue(class_exists(AuditLog::class));
    }
}
