<?php

namespace App\Policies;

use App\Models\GameRoom;
use App\Models\User;

class GameRoomPolicy
{
    /** Hanya host atau pemain di room tersebut yang boleh melihat/mengakses game. */
    public function view(User $user, GameRoom $room): bool
    {
        return (int) $room->host_user_id === (int) $user->id || $room->hasMember($user);
    }

    /**
     * Panel Game Master: harus akun owner DAN bagian dari room ini (host/pemain),
     * sama dengan syarat tampilnya panel di halaman game ($canGm).
     */
    public function gameMaster(User $user, GameRoom $room): bool
    {
        return $user->isOwner() && $this->view($user, $room);
    }
}