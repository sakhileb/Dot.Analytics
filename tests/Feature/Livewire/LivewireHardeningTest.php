<?php

namespace Tests\Feature\Livewire;

use App\Livewire\Analytics\ExecutiveBriefingPanel;
use App\Livewire\Analytics\MetricsPanel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

/** EA-1 S-10. */
class LivewireHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_metrics_range_cannot_be_set_from_the_browser(): void
    {
        $this->actingAs(User::factory()->withPersonalTeam()->create());

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test(MetricsPanel::class)->set('days', 100000);
    }

    public function test_ai_actions_are_limited_per_person(): void
    {
        Queue::fake();
        $owner = User::factory()->withPersonalTeam()->create();
        $this->actingAs($owner);
        RateLimiter::clear('livewire-ai:'.$owner->id);

        $panel = Livewire::test(ExecutiveBriefingPanel::class);
        for ($i = 0; $i < 10; $i++) {
            $panel->call('generate')->assertHasNoErrors('generate');
        }

        $panel->call('generate')->assertHasErrors('generate');
    }
}
