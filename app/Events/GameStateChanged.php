<?php

namespace App\Events;

use App\Models\GameRoom;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Pemberitahuan "state game berubah". Sengaja hanya membawa nomor versi:
 * snapshot bersifat per-pemain (tombol aksi, can_act) sehingga setiap klien mengambil
 * snapshot pribadinya sendiri lewat GET /game/{code}/state, dan payload tetap kecil
 * sebesar apa pun papan/log-nya.
 */
class GameStateChanged implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public GameRoom $room,
    ) {}

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("game.{$this->room->code}"),
        ];
    }

    public function broadcastWith(): array
    {
        return [
            'version' => (int) $this->room->state_version,
        ];
    }
}