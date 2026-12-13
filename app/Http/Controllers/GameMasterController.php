<?php

namespace App\Http\Controllers;

use App\Models\GamePlayer;
use App\Models\GameRoom;
use App\Services\GameMasterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class GameMasterController extends Controller
{
    public function __construct(
        private GameMasterService $gmService
    ) {
    }

    /**
     * Akses owner sudah dijaga middleware 'owner' di route; di sini dipastikan owner
     * adalah anggota room yang dituju (policy GameRoomPolicy::gameMaster).
     */
    private function authorizeGm(GameRoom $room): void
    {
        Gate::authorize('gameMaster', $room);
    }

    public function enableGmMode(Request $request, GameRoom $room): JsonResponse
    {
        $this->authorizeGm($room);
        $this->gmService->enableGmMode($request->user(), $room);
        return response()->json(['message' => 'Game Master Mode diaktifkan.']);
    }

    public function adjustMoney(Request $request, GameRoom $room): JsonResponse
    {
        $this->authorizeGm($room);

        $validated = $request->validate([
            'player_id' => ['required', 'integer', 'exists:game_players,id'],
            'action' => ['required', 'string', 'in:add,subtract,set'],
            'amount' => ['required', 'integer', 'min:0'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $player = GamePlayer::findOrFail($validated['player_id']);
        if ($player->game_room_id != $room->id) {
            throw ValidationException::withMessages(['player_id' => 'Pemain tidak berada di room ini.']);
        }

        $this->gmService->adjustMoney($request->user(), $room, $validated['player_id'], $validated['action'], $validated['amount'], $validated['note'] ?? null);
        return response()->json(['message' => 'Saldo berhasil disesuaikan.']);
    }

    public function setDice(Request $request, GameRoom $room): JsonResponse
    {
        $this->authorizeGm($room);

        $validated = $request->validate([
            'die1' => ['required', 'integer', 'min:1', 'max:6'],
            'die2' => ['required', 'integer', 'min:1', 'max:6'],
            'target_player_id' => ['nullable', 'integer', 'exists:game_players,id'],
            'uses' => ['required', 'integer', 'min:1', 'max:10'],
        ]);

        $this->gmService->setDiceOverride($request->user(), $room, $validated['target_player_id'] ?? null, $validated['die1'], $validated['die2'], $validated['uses']);
        return response()->json(['message' => 'Dadu telah diatur.']);
    }

    public function movePlayer(Request $request, GameRoom $room): JsonResponse
    {
        $this->authorizeGm($room);

        $validated = $request->validate([
            'player_id' => ['required', 'integer', 'exists:game_players,id'],
            'tile_id' => ['required', 'integer', 'min:0', 'max:39'],
            'trigger_effect' => ['sometimes', 'boolean'],
        ]);

        $player = GamePlayer::findOrFail($validated['player_id']);
        if ($player->game_room_id != $room->id) {
            throw ValidationException::withMessages(['player_id' => 'Pemain tidak berada di room ini.']);
        }

        $this->gmService->movePlayer($request->user(), $room, $validated['player_id'], $validated['tile_id'], $validated['trigger_effect'] ?? false);
        return response()->json(['message' => 'Posisi pemain diubah.']);
    }

    public function giveProperty(Request $request, GameRoom $room): JsonResponse
    {
        $this->authorizeGm($room);

        $validated = $request->validate([
            'player_id' => ['required', 'integer', 'exists:game_players,id'],
            'tile_id' => ['required', 'integer', 'min:0', 'max:39'],
        ]);

        $this->gmService->giveProperty($request->user(), $room, $validated['player_id'], $validated['tile_id']);
        return response()->json(['message' => 'Properti diberikan.']);
    }

    public function forceBuilding(Request $request, GameRoom $room): JsonResponse
    {
        $this->authorizeGm($room);

        $validated = $request->validate([
            'player_id' => ['required', 'integer', 'exists:game_players,id'],
            'tile_id' => ['required', 'integer', 'min:0', 'max:39'],
            'type' => ['required', 'string', 'in:add_house,remove_house,add_hotel,remove_hotel'],
        ]);

        $this->gmService->forceBuilding($request->user(), $room, $validated['player_id'], $validated['tile_id'], $validated['type']);
        return response()->json(['message' => 'Bangunan diubah.']);
    }

    public function changeTurn(Request $request, GameRoom $room): JsonResponse
    {
        $this->authorizeGm($room);

        $validated = $request->validate([
            'next_player_id' => ['required', 'integer', 'exists:game_players,id'],
        ]);

        $this->gmService->changeTurn($request->user(), $room, $validated['next_player_id']);
        return response()->json(['message' => 'Giliran diganti.']);
    }

    public function toggleChaos(Request $request, GameRoom $room): JsonResponse
    {
        $this->authorizeGm($room);
        $enabled = filter_var($request->input('enabled'), FILTER_VALIDATE_BOOLEAN);
        $this->gmService->toggleChaosMode($request->user(), $room, $enabled);
        return response()->json(['message' => 'Chaos mode ' . ($enabled ? 'diaktifkan' : 'dinonaktifkan') . '.']);
    }
}