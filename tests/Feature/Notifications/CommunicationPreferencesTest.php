<?php

namespace Tests\Feature\Notifications;

use App\Models\Team;
use App\Models\User;
use App\Notifications\TeamNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Jetstream\Contracts\InvitesTeamMembers;
use RuntimeException;
use Tests\TestCase;

/** EA-2: E-04 mail switches, E-06/E-08 team-aware links, E-07 invitation cleanup. */
class CommunicationPreferencesTest extends TestCase
{
    use RefreshDatabase;

    private function notification(string $preference): TeamNotification
    {
        return new class($preference) extends TeamNotification
        {
            public function __construct(private string $pref) {}

            protected function payload(): array
            {
                return ['type' => 'test', 'title' => 'T', 'description' => '', 'url' => url('/dashboard'), 'team_id' => 1];
            }

            protected function mailPreference(): ?string
            {
                return $this->pref;
            }
        };
    }

    public function test_a_person_can_stop_company_emails_but_keeps_the_in_app_copy(): void
    {
        config(['mail.default' => 'array']);
        $user = User::factory()->withPersonalTeam()->create();

        $this->assertContains('mail', $this->notification('mail_alerts')->via($user));

        $this->actingAs($user)->put(route('me.preferences.mail'), ['mail_briefings' => '1'])->assertRedirect(route('me.preferences'));
        $user->refresh();
        $this->assertTrue($user->mail_briefings);
        $this->assertFalse($user->mail_alerts);

        $this->assertNotContains('mail', $this->notification('mail_alerts')->via($user));
        $this->assertContains('database', $this->notification('mail_alerts')->via($user));
        $this->assertContains('mail', $this->notification('mail_briefings')->via($user));
    }

    public function test_opening_a_notification_switches_to_its_company_and_marks_it_read(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $company = Team::forceCreate(['user_id' => User::factory()->create()->id, 'name' => 'Acme', 'personal_team' => false]);
        $company->users()->attach($owner, ['role' => 'admin']);
        $id = (string) Str::uuid();
        $owner->notifications()->create(['id' => $id, 'type' => 'x', 'data' => ['title' => 'T', 'url' => route('dashboard'), 'team_id' => $company->id]]);

        $this->actingAs($owner)->get(route('notifications.open', $id))->assertRedirect(route('dashboard'));

        $this->assertSame($company->id, $owner->fresh()->current_team_id);
        $this->assertNotNull($owner->notifications()->find($id)->read_at);
    }

    public function test_a_notification_link_never_enters_a_company_the_person_left_or_leaves_the_site(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $other = Team::forceCreate(['user_id' => User::factory()->create()->id, 'name' => 'Other', 'personal_team' => false]);
        $id = (string) Str::uuid();
        $user->notifications()->create(['id' => $id, 'type' => 'x', 'data' => ['url' => 'https://evil.example/x', 'team_id' => $other->id]]);

        $this->actingAs($user)->get(route('notifications.open', $id))->assertRedirect(route('dashboard'));
        $this->actingAs($user)->get(route('notifications.team', $other))->assertRedirect(route('dashboard'));

        $this->assertNotSame($other->id, $user->fresh()->current_team_id);
    }

    public function test_a_failed_invitation_email_leaves_no_invitation_behind(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $team = $owner->currentTeam;
        $team->forceFill(['personal_team' => false])->save();
        Mail::shouldReceive('to')->andThrow(new RuntimeException('smtp down'));

        try {
            app(InvitesTeamMembers::class)->invite($owner, $team, 'new@example.com', 'editor');
            $this->fail('The failure must reach the person inviting.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('email', $e->errors());
        }

        $this->assertDatabaseMissing('team_invitations', ['email' => 'new@example.com']);
    }
}
