<?php

namespace Tests\Feature;

use App\Models\AnalyticsDashboard;
use App\Models\AnalyticsSnapshot;
use App\Models\DataSource;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Laravel\Jetstream\Contracts\DeletesUsers;
use Tests\Support\BuildsTeams;
use Tests\TestCase;

/**
 * EA-1 D-01 / S-03: a company's analytics belong to the company. Its owner deleting their own account, or trying to
 * delete a team that mirrors an InfoDot business, must never wipe what every other member relies on.
 */
class AccountDeletionKeepsCompanyDataTest extends TestCase
{
    use BuildsTeams;
    use RefreshDatabase;

    private function companyOwnedBy(User $owner): Team
    {
        $team = Team::forceCreate(['user_id' => $owner->id, 'name' => 'Acme', 'personal_team' => false]);
        $this->linkCompany($team);

        return $team;
    }

    /** @return array{0: DataSource, 1: AnalyticsDashboard} */
    private function companyData(Team $team, User $author): array
    {
        $source = $this->connect($team, 'dot-sheet');
        $this->snapshot($source, ['metrics' => ['revenue' => 10]]);
        $dashboard = AnalyticsDashboard::withoutGlobalScopes()->create(['team_id' => $team->id, 'user_id' => $author->id, 'title' => 'Board', 'is_default' => false]);

        return [$source, $dashboard];
    }

    public function test_owner_deleting_their_account_hands_the_company_to_an_admin_with_its_data(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $company = $this->companyOwnedBy($owner);
        $admin = User::factory()->create();
        $viewer = User::factory()->create();
        $company->users()->attach($admin, ['role' => 'admin']);
        $company->users()->attach($viewer, ['role' => 'viewer']);
        [$source, $dashboard] = $this->companyData($company, $owner);
        $personal = $owner->personalTeam();

        app(DeletesUsers::class)->delete($owner->fresh());

        $this->assertNull($owner->fresh());
        $this->assertNull($personal->fresh(), 'the personal team goes with its owner');

        $company->refresh();
        $this->assertSame($admin->id, $company->user_id);
        $this->assertNull($company->suspended_at);
        $this->assertTrue($viewer->fresh()->belongsToTeam($company));
        $this->assertNotNull(DataSource::withoutGlobalScopes()->find($source->id));
        $this->assertSame(1, AnalyticsSnapshot::withoutGlobalScopes()->where('team_id', $company->id)->count());
        $this->assertNotNull(AnalyticsDashboard::withoutGlobalScopes()->find($dashboard->id), 'shared content outlives its author');
    }

    public function test_owner_with_no_admin_to_take_over_leaves_the_company_suspended_not_deleted(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $company = $this->companyOwnedBy($owner);
        $viewer = User::factory()->create();
        $company->users()->attach($viewer, ['role' => 'viewer']);
        [$source] = $this->companyData($company, $owner);

        app(DeletesUsers::class)->delete($owner->fresh());

        $company = Team::find($company->id);
        $this->assertNotNull($company);
        $this->assertNotNull($company->suspended_at);
        $this->assertNotNull(DataSource::withoutGlobalScopes()->find($source->id));
        $this->assertSame(1, AnalyticsSnapshot::withoutGlobalScopes()->where('team_id', $company->id)->count());
    }

    public function test_account_deletion_removes_the_persons_own_notifications(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $owner->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => 'test',
            'data' => ['title' => 'x'],
        ]);

        app(DeletesUsers::class)->delete($owner->fresh());

        $this->assertDatabaseMissing('notifications', ['notifiable_id' => $owner->id, 'notifiable_type' => $owner->getMorphClass()]);
    }

    public function test_a_team_mirroring_an_infodot_business_cannot_be_deleted_here(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $company = $this->companyOwnedBy($owner);

        $this->assertFalse(Gate::forUser($owner)->allows('delete', $company));

        $local = Team::forceCreate(['user_id' => $owner->id, 'name' => 'Side project', 'personal_team' => false]);
        $this->assertTrue(Gate::forUser($owner)->allows('delete', $local));
    }
}
