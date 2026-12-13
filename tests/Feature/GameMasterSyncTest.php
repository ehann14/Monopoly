<?php

namespace Tests\Feature;

use App\Events\GameStateChanged;
use App\Models\GameMasterAuditLog;
use App\Models\GamePlayer;
use App\Models\GameRoom;
use App\Models\PropertyOwnership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/** Aksi Game Master harus menaikkan state_version dan di-broadcast agar pemain lain ikut ter-update. */
class GameMasterSyncTest extends TestCase
{
    use RefreshDatabase;

    private User $gm;
    private GameRoom $room;

    protected function setUp(): void
    {
        parent::setUp();

        // GM = akun owner (role + owner_flag), bukan lagi ditentukan oleh alamat email.
        $this->gm = User::factory()->create(['username' => 'gm1', 'role' => 'owner', 'owner_flag' => 1]);

        $this->actingAs($this->gm)
            ->post(route('game.store'), ['players' => ['Ana', 'Budi']])
            ->assertRedirect();
        $this->room = GameRoom::firstOrFail();
    }

    private function player(string $name): GamePlayer
    {
        return GamePlayer::where('game_room_id', $this->room->id)->where('name', $name)->firstOrFail();
    }

    private function version(): int
    {
        return (int) $this->room->fresh()->state_version;
    }

    private function gmPost(string $path, array $data)
    {
        return $this->actingAs($this->gm)->postJson("/gm/{$this->room->code}/{$path}", $data);
    }

    public function test_adjust_money_bumps_version_and_state_endpoint_reflects_it(): void
    {
        $before = $this->version();
        $ana = $this->player('Ana');

        $this->gmPost('money', ['player_id' => $ana->id, 'action' => 'add', 'amount' => 500])->assertOk();

        $this->assertSame($before + 1, $this->version());
        $this->assertSame(2000, $ana->fresh()->money);

        $state = $this->actingAs($this->gm)->getJson(route('game.state', $this->room->code))->assertOk()->json();
        $this->assertSame($before + 1, $state['version']);
        $ids = array_column($state['players'], 'money', 'id');
        $this->assertSame(2000, $ids[$ana->id]);
    }

    public function test_money_set_and_subtract_work(): void
    {
        $ana = $this->player('Ana');

        $this->gmPost('money', ['player_id' => $ana->id, 'action' => 'set', 'amount' => 300])->assertOk();
        $this->assertSame(300, $ana->fresh()->money);

        $this->gmPost('money', ['player_id' => $ana->id, 'action' => 'subtract', 'amount' => 100])->assertOk();
        $this->assertSame(200, $ana->fresh()->money);
    }

    public function test_overdraw_returns_422_and_rolls_everything_back(): void
    {
        $before = $this->version();
        $ana = $this->player('Ana');

        $this->gmPost('money', ['player_id' => $ana->id, 'action' => 'subtract', 'amount' => 99999])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Uang tidak cukup.');

        $this->assertSame($before, $this->version());
        $this->assertSame(1500, $ana->fresh()->money);
        $this->assertSame(0, GameMasterAuditLog::count());
    }

    public function test_move_player_bumps_version_and_writes_public_log(): void
    {
        $before = $this->version();
        $ana = $this->player('Ana');

        $this->gmPost('move', ['player_id' => $ana->id, 'tile_id' => 10])->assertOk();

        $this->assertSame($before + 1, $this->version());
        $this->assertSame(10, $ana->fresh()->position);
        $this->assertDatabaseHas('game_logs', ['game_room_id' => $this->room->id, 'type' => 'gm_move']);
    }

    public function test_give_property_bumps_version(): void
    {
        $before = $this->version();
        $ana = $this->player('Ana');

        $this->gmPost('property', ['player_id' => $ana->id, 'tile_id' => 1])->assertOk();

        $this->assertSame($before + 1, $this->version());
        $own = PropertyOwnership::where('game_room_id', $this->room->id)->where('tile_id', 1)->first();
        $this->assertSame($ana->id, $own->owner_player_id);
    }

    public function test_change_turn_bumps_version_and_switches_player(): void
    {
        $before = $this->version();
        $budi = $this->player('Budi');

        $this->gmPost('turn', ['next_player_id' => $budi->id])->assertOk();

        $room = $this->room->fresh();
        $this->assertSame($before + 1, (int) $room->state_version);
        $this->assertSame($budi->id, $room->current_player_id);
        $this->assertSame('await_roll', $room->turn_phase);
    }

    public function test_change_turn_rejects_player_from_another_room(): void
    {
        // Room lain milik user lain, supaya ada pemain dengan ID valid tetapi bukan di room ini.
        $other = User::factory()->create(['username' => 'other1']);
        $this->actingAs($other)->post(route('game.store'), ['players' => ['Xena', 'Yuri']])->assertRedirect();
        $foreign = GamePlayer::where('name', 'Xena')->firstOrFail();

        $before = $this->version();
        $currentBefore = $this->room->fresh()->current_player_id;

        $this->gmPost('turn', ['next_player_id' => $foreign->id])->assertStatus(404);

        $room = $this->room->fresh();
        $this->assertSame($before, (int) $room->state_version);
        $this->assertSame($currentBefore, $room->current_player_id);
    }

    public function test_dice_override_is_secret_no_version_bump_no_broadcast(): void
    {
        Event::fake([GameStateChanged::class]);
        $before = $this->version();

        $this->gmPost('dice', ['die1' => 3, 'die2' => 4, 'uses' => 1])->assertOk();

        $this->assertSame($before, $this->version());
        Event::assertNotDispatched(GameStateChanged::class);
        $this->assertDatabaseHas('game_master_audit_logs', ['game_room_id' => $this->room->id, 'action' => 'set_dice']);
    }

    public function test_dice_override_rejects_target_from_another_room(): void
    {
        $other = User::factory()->create(['username' => 'other2']);
        $this->actingAs($other)->post(route('game.store'), ['players' => ['Xena', 'Yuri']])->assertRedirect();
        $foreign = GamePlayer::where('name', 'Xena')->firstOrFail();

        $this->gmPost('dice', ['die1' => 1, 'die2' => 2, 'uses' => 1, 'target_player_id' => $foreign->id])
            ->assertStatus(404);
    }

    public function test_gm_action_broadcasts_new_version_after_commit(): void
    {
        Event::fake([GameStateChanged::class]);
        $before = $this->version();
        $ana = $this->player('Ana');

        $this->gmPost('money', ['player_id' => $ana->id, 'action' => 'add', 'amount' => 10])->assertOk();

        Event::assertDispatched(GameStateChanged::class, function (GameStateChanged $e) use ($before) {
            return (int) $e->room->state_version === $before + 1;
        });
    }

    public function test_chaos_toggle_bumps_version(): void
    {
        $before = $this->version();

        $this->gmPost('chaos', ['enabled' => true])->assertOk();
        $this->assertSame($before + 1, $this->version());
        $this->assertTrue((bool) $this->room->gmState()->first()->chaos_mode);

        $this->gmPost('chaos', ['enabled' => false])->assertOk();
        $this->assertSame($before + 2, $this->version());
        $this->assertFalse((bool) $this->room->gmState()->first()->chaos_mode);
    }

    public function test_enable_gm_mode_bumps_version_and_is_visible_in_state(): void
    {
        $before = $this->version();

        $this->gmPost('enable', [])->assertOk();

        $this->assertSame($before + 1, $this->version());
        $state = $this->actingAs($this->gm)->getJson(route('game.state', $this->room->code))->json();
        $this->assertTrue($state['room']['gm_enabled']);
    }

    public function test_non_owner_cannot_use_gm_endpoints(): void
    {
        $user = User::factory()->create(['username' => 'plain1', 'email' => 'plain@example.test']);
        $before = $this->version();
        $ana = $this->player('Ana');

        $this->actingAs($user)->postJson("/gm/{$this->room->code}/money", [
            'player_id' => $ana->id, 'action' => 'add', 'amount' => 999,
        ])->assertNotFound();

        $this->assertSame($before, $this->version());
        $this->assertSame(1500, $ana->fresh()->money);
    }
}