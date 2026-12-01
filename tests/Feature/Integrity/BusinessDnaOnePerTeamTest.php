<?php

namespace Tests\Feature\Integrity;

use App\Models\BusinessDnaProfile;
use App\Models\DataSource;
use App\Models\User;
use App\Services\BusinessDnaService;
use App\Services\IntelligenceEngineService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsTeams;
use Tests\Support\FakeAiRouter;
use Tests\TestCase;

/**
 * Audit P-11: one Business DNA profile per team, enforced by a unique index, with duplicates cleaned up newest-first.
 */
class BusinessDnaOnePerTeamTest extends TestCase
{
    use BuildsTeams, RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_01_100000_make_business_dna_profiles_one_per_team.php';

    public function test_team_id_is_unique(): void
    {
        $this->assertTrue(Schema::hasIndex('business_dna_profiles', ['team_id'], 'unique'));

        $team = User::factory()->withPersonalTeam()->create()->currentTeam;
        BusinessDnaProfile::withoutGlobalScopes()->create(['team_id' => $team->id]);

        $this->expectException(UniqueConstraintViolationException::class);
        BusinessDnaProfile::withoutGlobalScopes()->create(['team_id' => $team->id]);
    }

    public function test_the_migration_keeps_the_newest_profile_per_team_and_adds_the_index(): void
    {
        $migration = require base_path(self::MIGRATION);
        $migration->down();
        $this->assertFalse(Schema::hasIndex('business_dna_profiles', ['team_id'], 'unique'));

        $teamA = User::factory()->withPersonalTeam()->create()->currentTeam;
        $teamB = User::factory()->withPersonalTeam()->create()->currentTeam;

        $row = fn (int $teamId, ?string $computed, string $updated) => DB::table('business_dna_profiles')->insertGetId([
            'team_id' => $teamId,
            'last_computed_at' => $computed,
            'created_at' => $updated,
            'updated_at' => $updated,
        ]);

        $row($teamA->id, '2026-11-01 00:00:00', '2026-11-01 00:00:00');
        $newestA = $row($teamA->id, '2026-11-20 00:00:00', '2026-11-20 00:00:00');
        $row($teamA->id, null, '2026-11-25 00:00:00'); // never computed: not "newest"
        $onlyB = $row($teamB->id, null, '2026-11-02 00:00:00');

        $migration->up();

        $this->assertSame([$newestA], DB::table('business_dna_profiles')->where('team_id', $teamA->id)->pluck('id')->all());
        $this->assertSame([$onlyB], DB::table('business_dna_profiles')->where('team_id', $teamB->id)->pluck('id')->all());
        $this->assertTrue(Schema::hasIndex('business_dna_profiles', ['team_id'], 'unique'));

        // Running it again is a no-op.
        $migration->up();
        $this->assertSame(2, DB::table('business_dna_profiles')->count());
    }

    public function test_recomputing_updates_the_one_profile_in_place(): void
    {
        $team = User::factory()->withPersonalTeam()->create()->currentTeam;
        $source = DataSource::factory()->create(['team_id' => $team->id, 'platform' => 'tasks', 'status' => 'connected']);
        $this->snapshot($source, ['metrics' => ['open' => 3]]);
        $service = new BusinessDnaService(new IntelligenceEngineService, new FakeAiRouter(response: json_encode([
            'operational_patterns' => ['summary' => 'Steady.'],
        ])));

        $first = $service->computeForTeam($team);
        $second = $service->computeForTeam($team);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, BusinessDnaProfile::withoutGlobalScopes()->where('team_id', $team->id)->count());
    }
}
