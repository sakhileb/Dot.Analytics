<?php

namespace Tests\Feature;

use App\Http\Middleware\ReverifyWithInfoDot;
use App\Livewire\Profile\DeleteCentralAccountForm;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** EA-1 D-05: people who sign in through InfoDot can delete their Dot.Analytics account. */
class CentralAccountDeletionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['dotsso.enabled' => true]);
    }

    public function test_the_profile_page_offers_the_infodot_deletion_form(): void
    {
        $this->actingAs(User::factory()->withPersonalTeam()->create());

        $this->get(route('profile.show'))->assertOk()->assertSeeLivewire(DeleteCentralAccountForm::class);
    }

    public function test_a_fresh_infodot_sign_in_and_typing_delete_removes_the_account(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $this->actingAs($user);
        session([ReverifyWithInfoDot::VERIFIED_AT => now()->subMinutes(2)->getTimestamp()]);

        Livewire::test(DeleteCentralAccountForm::class)
            ->set('confirmation', 'DELETE')
            ->call('deleteAccount')
            ->assertRedirect('/');

        $this->assertNull($user->fresh());
    }

    public function test_a_stale_sign_in_must_go_through_infodot_again(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $this->actingAs($user);
        session([ReverifyWithInfoDot::VERIFIED_AT => now()->subHour()->getTimestamp()]);

        Livewire::test(DeleteCentralAccountForm::class)
            ->set('confirmation', 'DELETE')
            ->call('deleteAccount')
            ->assertHasErrors('confirmation');

        $this->assertNotNull($user->fresh());
    }

    public function test_the_word_must_be_typed(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $this->actingAs($user);
        session([ReverifyWithInfoDot::VERIFIED_AT => now()->getTimestamp()]);

        Livewire::test(DeleteCentralAccountForm::class)
            ->set('confirmation', 'yes')
            ->call('deleteAccount')
            ->assertHasErrors('confirmation');

        $this->assertNotNull($user->fresh());
    }
}
