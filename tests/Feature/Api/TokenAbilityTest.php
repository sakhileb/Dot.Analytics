<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** EA-1 S-04: an API token can only do what it was issued for. */
class TokenAbilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_read_token_reads_but_cannot_write(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $token = $user->createToken('reader', ['read'])->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/saved-reports')->assertOk();
        $this->withToken($token)->postJson('/api/v1/saved-reports', ['title' => 'X', 'type' => 'insights'])->assertForbidden();
        $this->withToken($token)->postJson('/api/v1/platforms/dot-sheet/connect')->assertForbidden();
        $this->withToken($token)->deleteJson('/api/v1/platforms/dot-sheet')->assertForbidden();

        $this->assertDatabaseMissing('analytics_reports', ['title' => 'X']);
    }

    public function test_a_token_with_create_can_write(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $token = $user->createToken('writer', ['read', 'create'])->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/saved-reports', ['title' => 'Y', 'type' => 'insights'])->assertCreated();
    }

    public function test_cors_does_not_allow_every_origin_by_default(): void
    {
        $this->assertNotContains('*', config('cors.allowed_origins'));
    }
}
