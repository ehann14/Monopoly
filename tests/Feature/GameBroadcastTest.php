<?php

namespace Tests\Feature;

use App\Events\GameStateChanged;
use App\Models\GameRoom;
use App\Models\User;
use App\Services\GameStateService;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/** Broadcast state hanya membawa nomor versi dan tidak pernah menggagalkan aksi game. */
class GameBroadcastTest extends TestCase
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

    public function test_event_payload_contains_only_the_version(): void
    {
        $event = new GameStateChanged($this->room);

        $this->assertSame(['version' => (int) $this->room->state_version], $event->broadcastWith());
        $this->assertSame([], array_diff(array_keys($event->broadcastWith()), ['version']));
    }

    public function test_event_goes_to_the_private_game_channel(): void
    {
        $channels = (new GameStateChanged($this->room))->broadcastOn();

        $this->assertCount(1, $channels);
        $this->assertInstanceOf(PrivateChannel::class, $channels[0]);
        $this->assertSame('private-game.' . $this->room->code, $channels[0]->name);
    }

    public function test_game_action_broadcasts_the_new_version(): void
    {
        Event::fake([GameStateChanged::class]);

        $this->actingAs($this->host)->postJson(route('game.action', [$this->room->code, 'roll']))->assertOk();

        $version = (int) $this->room->fresh()->state_version;
        Event::assertDispatched(GameStateChanged::class, fn (GameStateChanged $e) => $e->broadcastWith() === ['version' => $version]);
    }

    public function test_broadcast_does_not_build_a_snapshot(): void
    {
        Event::fake([GameStateChanged::class]);

        DB::enableQueryLog();
        app(GameStateService::class)->broadcastState($this->room);
        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $this->assertSame(0, $queries->count(), 'broadcastState tidak perlu query apa pun: ' . $queries->implode(' | '));
        Event::assertDispatchedTimes(GameStateChanged::class, 1);
    }

    public function test_broadcast_failure_never_fails_the_player_action(): void
    {
        Event::listen(GameStateChanged::class, function () {
            throw new \RuntimeException('Reverb tidak bisa dihubungi');
        });
        $before = (int) $this->room->fresh()->state_version;

        $this->actingAs($this->host)->postJson(route('game.action', [$this->room->code, 'roll']))->assertOk();

        $this->assertGreaterThan($before, (int) $this->room->fresh()->state_version);
    }

    public function test_reverb_http_client_has_bounded_timeouts(): void
    {
        $options = config('broadcasting.connections.reverb.client_options');

        $this->assertGreaterThan(0, $options['timeout']);
        $this->assertLessThanOrEqual(5, $options['timeout']);
        $this->assertGreaterThan(0, $options['connect_timeout']);
        $this->assertLessThanOrEqual($options['timeout'], $options['connect_timeout']);
    }

    public function test_private_channel_authorizes_members_only(): void
    {
        // Driver "null" tidak memeriksa otorisasi sama sekali, jadi pakai driver Reverb (kunci palsu,
        // tanpa koneksi jaringan) dan daftarkan ulang channel agar callback-nya terpasang di driver itu.
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => 'test-app',
        ]);
        Broadcast::purge();
        require base_path('routes/channels.php');

        $channel = 'private-game.' . $this->room->code;
        $payload = ['channel_name' => $channel, 'socket_id' => '123.456'];

        $this->actingAs($this->host)->post('/broadcasting/auth', $payload)
            ->assertOk()
            ->assertJsonStructure(['auth']);

        $outsider = User::factory()->create(['username' => 'outsider']);
        $this->actingAs($outsider)->post('/broadcasting/auth', $payload)->assertForbidden();

        $this->actingAs($outsider)
            ->post('/broadcasting/auth', ['channel_name' => 'private-game.TIDAKADA', 'socket_id' => '123.456'])
            ->assertForbidden();
    }

    public function test_dead_duplicate_files_are_gone(): void
    {
        $this->assertFileDoesNotExist(app_path('Events/GameStateUpdated.php'));
        $this->assertFileDoesNotExist(resource_path('js/echo.js'));
    }
}