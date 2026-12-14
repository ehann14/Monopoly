<?php

namespace Tests\Feature;

use App\Models\GameRoom;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** GET /game/{code}/state?since=N: balasan ringan bila klien sudah memegang versi terbaru. */
class GameStateSinceTest extends TestCase
{
    use RefreshDatabase;

    private User $host;
    private GameRoom $room;

    protected function setUp(): void
    {
        parent::setUp();

        $this->host = User::factory()->create(['username' => 'host1']);
        $this->actingAs($this->host)->post(route('game.store'), ['players' => ['Ana', 'Budi']])->assertRedirect();
        $this->room = GameRoom::firstOrFail();
    }

    private function state(?string $query = null, ?User $as = null)
    {
        $url = route('game.state', $this->room->code) . ($query !== null ? '?' . $query : '');

        return $this->actingAs($as ?? $this->host)->getJson($url);
    }

    public function test_same_version_returns_unchanged_without_snapshot(): void
    {
        $version = (int) $this->room->fresh()->state_version;

        $this->state("since={$version}")
            ->assertOk()
            ->assertExactJson(['unchanged' => true, 'version' => $version]);
    }

    public function test_unchanged_path_does_not_build_the_snapshot(): void
    {
        $version = (int) $this->room->fresh()->state_version;

        DB::enableQueryLog();
        $this->state("since={$version}")->assertOk();
        $unchanged = collect(DB::getQueryLog())->pluck('query');

        DB::flushQueryLog();
        $this->state()->assertOk();
        $full = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        // Snapshot membaca properti, log, dan pemain; jalur ringan tidak boleh menyentuhnya.
        $this->assertFalse($unchanged->contains(fn ($q) => str_contains($q, 'property_ownerships')));
        $this->assertFalse($unchanged->contains(fn ($q) => str_contains($q, 'game_logs')));
        $this->assertTrue($full->contains(fn ($q) => str_contains($q, 'property_ownerships')));
        $this->assertTrue($full->contains(fn ($q) => str_contains($q, 'game_logs')));
        $this->assertLessThan($full->count(), $unchanged->count());
    }

    public function test_without_since_returns_full_snapshot(): void
    {
        $this->state()
            ->assertOk()
            ->assertJsonStructure(['room', 'players', 'properties', 'logs', 'version', 'actions', 'can_act'])
            ->assertJsonMissingPath('unchanged');
    }

    public function test_older_or_invalid_since_returns_full_snapshot(): void
    {
        $version = (int) $this->room->fresh()->state_version;

        foreach ([(string) ($version - 1), '0', 'abc', '', (string) ($version + 5)] as $since) {
            $this->state('since=' . $since)
                ->assertOk()
                ->assertJsonStructure(['room', 'players', 'version'])
                ->assertJsonMissingPath('unchanged');
        }
    }

    public function test_after_an_action_the_old_version_gets_the_new_snapshot(): void
    {
        $old = (int) $this->room->fresh()->state_version;

        $this->actingAs($this->host)->postJson(route('game.action', [$this->room->code, 'roll']))->assertOk();

        $new = (int) $this->room->fresh()->state_version;
        $this->assertGreaterThan($old, $new);

        $this->state("since={$old}")->assertOk()->assertJsonPath('version', $new)->assertJsonMissingPath('unchanged');
        $this->state("since={$new}")->assertOk()->assertExactJson(['unchanged' => true, 'version' => $new]);
    }

    public function test_authorization_still_applies_before_the_shortcut(): void
    {
        $outsider = User::factory()->create(['username' => 'outsider']);
        $version = (int) $this->room->fresh()->state_version;

        $this->state("since={$version}", $outsider)->assertForbidden();
    }
}