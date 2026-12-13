<?php

namespace Tests\Feature;

use App\Models\GamePlayer;
use App\Models\GameRoom;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Siapa yang boleh memakai endpoint Game Master: hanya akun owner yang juga anggota room. */
class GameMasterAccessTest extends TestCase
{
    use RefreshDatabase;

    private const GM_ROUTES = [
        'enable' => [],
        'money' => ['player_id' => 0, 'action' => 'add', 'amount' => 100],
        'dice' => ['die1' => 3, 'die2' => 4, 'uses' => 1],
        'move' => ['player_id' => 0, 'tile_id' => 5],
        'property' => ['player_id' => 0, 'tile_id' => 1],
        'building' => ['player_id' => 0, 'tile_id' => 1, 'type' => 'add_house'],
        'turn' => ['next_player_id' => 0],
        'chaos' => ['enabled' => true],
    ];

    private function makeOwner(array $attrs = []): User
    {
        return User::factory()->create($attrs + ['username' => 'owner1', 'role' => 'owner', 'owner_flag' => 1]);
    }

    private function makeRoom(User $host): GameRoom
    {
        $this->actingAs($host)->post(route('game.store'), ['players' => ['Ana', 'Budi']])->assertRedirect();

        return GameRoom::latest('id')->firstOrFail();
    }

    /** Isi player_id/next_player_id dengan ID pemain nyata dari room. */
    private function payload(GameRoom $room, array $data): array
    {
        $id = GamePlayer::where('game_room_id', $room->id)->orderBy('seat')->value('id');
        foreach (['player_id', 'next_player_id'] as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] = $id;
            }
        }

        return $data;
    }

    public function test_owner_without_email_can_use_gm(): void
    {
        // Akun owner dari `monopoly:create-owner` boleh tanpa email; dulu ini ditolak 403.
        $owner = $this->makeOwner(['email' => null]);
        $room = $this->makeRoom($owner);

        $this->actingAs($owner)->postJson("/gm/{$room->code}/chaos", ['enabled' => true])->assertOk();
    }

    public function test_hardcoded_email_no_longer_grants_gm(): void
    {
        $this->makeOwner(); // owner sungguhan ada, tetapi bukan pengguna ini
        $impostor = User::factory()->create(['username' => 'impostor', 'email' => 'admin123@gmail.com']);
        $room = $this->makeRoom($impostor);

        $this->actingAs($impostor)->postJson("/gm/{$room->code}/chaos", ['enabled' => true])->assertNotFound();
        $this->assertDatabaseCount('game_master_audit_logs', 0);
    }

    public function test_every_gm_route_hides_from_non_owner_with_404(): void
    {
        $player = User::factory()->create(['username' => 'player1']);
        $room = $this->makeRoom($player); // pemain adalah host/anggota room, tetap bukan owner
        $version = (int) $room->fresh()->state_version;

        foreach (self::GM_ROUTES as $path => $data) {
            $this->actingAs($player)
                ->postJson("/gm/{$room->code}/{$path}", $this->payload($room, $data))
                ->assertNotFound();
        }

        $this->assertSame($version, (int) $room->fresh()->state_version);
        $this->assertDatabaseCount('game_master_audit_logs', 0);
    }

    public function test_owner_who_is_not_in_the_room_gets_403_on_every_gm_route(): void
    {
        $owner = $this->makeOwner();
        $host = User::factory()->create(['username' => 'host2']);
        $room = $this->makeRoom($host); // owner bukan host dan bukan pemain
        $version = (int) $room->fresh()->state_version;

        foreach (self::GM_ROUTES as $path => $data) {
            $this->actingAs($owner)
                ->postJson("/gm/{$room->code}/{$path}", $this->payload($room, $data))
                ->assertForbidden();
        }

        $this->assertSame($version, (int) $room->fresh()->state_version);
        $this->assertDatabaseCount('game_master_audit_logs', 0);
    }

    public function test_owner_in_own_room_passes_every_gm_route(): void
    {
        $owner = $this->makeOwner();
        $room = $this->makeRoom($owner);

        foreach (self::GM_ROUTES as $path => $data) {
            $this->actingAs($owner)
                ->postJson("/gm/{$room->code}/{$path}", $this->payload($room, $data))
                ->assertOk();
        }
    }

    public function test_guest_cannot_reach_gm_routes(): void
    {
        $owner = $this->makeOwner();
        $room = $this->makeRoom($owner);
        auth()->logout();

        $this->postJson("/gm/{$room->code}/chaos", ['enabled' => true])->assertUnauthorized();
    }

    public function test_gm_panel_is_only_rendered_for_owner_in_room(): void
    {
        $owner = $this->makeOwner();
        $room = $this->makeRoom($owner);
        $this->actingAs($owner)->get(route('game.show', $room->code))->assertOk()->assertSee('gmPanel', false);

        $player = User::factory()->create(['username' => 'player2']);
        $room2 = $this->makeRoom($player);
        $this->actingAs($player)->get(route('game.show', $room2->code))->assertOk()->assertDontSee('gmPanel', false);
    }
}