<?php

namespace App\Services;

use App\Exceptions\GameRuleException;
use App\Models\GameMasterAuditLog;
use App\Models\GameMasterState;
use App\Models\GamePlayer;
use App\Models\GameRoom;
use App\Models\PropertyOwnership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class GameMasterService
{
    public function __construct(
        private GameStateService $state,
        private TransactionService $tx,
        private MovementService $movement,
        private BoardService $board,
        private BuildingService $buildings,
        private MortgageService $mortgage,
        private JailService $jail,
        private TurnManager $turns,
    ) {
    }

    /**
     * Jalur tunggal untuk semua aksi GM yang mengubah state yang terlihat pemain.
     *
     * Sama seperti GameEngine::perform(): room dikunci, perubahan dan audit log berada dalam satu
     * transaksi, lalu state_version dinaikkan. Tanpa kenaikan versi, klien menganggap state tidak
     * berubah dan mengabaikan update, sehingga perubahan GM tidak muncul di layar pemain lain.
     * Broadcast baru dikirim setelah commit.
     *
     * @param callable(GameRoom): void $change menerima instance room yang sudah dikunci
     */
    private function mutate(GameRoom $room, callable $change): void
    {
        DB::transaction(function () use ($room, $change) {
            $locked = GameRoom::whereKey($room->id)->lockForUpdate()->firstOrFail();

            $change($locked);

            $locked->state_version = $locked->state_version + 1;
            $locked->save();
        }, 3);

        // Salinan room milik controller ikut disegarkan agar snapshot broadcast tidak basi.
        $room->refresh();
        $this->safeBroadcast($room);
    }

    /** Pemain harus berada di room ini; mencegah GM mengubah pemain room lain lewat ID. */
    private function playerInRoom(GameRoom $room, int $playerId, bool $lock = false): GamePlayer
    {
        $query = GamePlayer::where('game_room_id', $room->id);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->findOrFail($playerId);
    }

    public function adjustMoney(User $owner, GameRoom $room, int $playerId, string $action, int $amount, ?string $note = null): void
    {
        $this->mutate($room, function (GameRoom $room) use ($owner, $playerId, $action, $amount, $note) {
            $player = $this->playerInRoom($room, $playerId, lock: true);
            $before = $player->money;

            if ($action === 'add') {
                $this->tx->credit($player, $amount);
            } elseif ($action === 'subtract') {
                $this->tx->debit($player, $amount);
            } elseif ($action === 'set') {
                $diff = $amount - $player->money;
                if ($diff > 0) {
                    $this->tx->credit($player, $diff);
                } elseif ($diff < 0) {
                    $this->tx->debit($player, abs($diff));
                }
            }

            $this->logAudit($owner, $room, 'adjust_money', $player, [
                'action' => $action,
                'amount' => $amount,
                'before' => $before,
                'after' => $player->money,
                'note' => $note,
            ]);
        });
    }

    /**
     * Override dadu bersifat rahasia: tidak ada log publik dan tidak terlihat di snapshot,
     * jadi sengaja TIDAK menaikkan state_version dan TIDAK broadcast (tidak ada yang perlu disinkronkan,
     * dan lonjakan versi bisa membocorkan bahwa GM sedang melakukan sesuatu).
     * Room tetap dikunci agar tidak bentrok dengan lemparan dadu yang sedang berjalan.
     */
    public function setDiceOverride(User $owner, GameRoom $room, ?int $targetPlayerId, int $die1, int $die2, int $uses = 1): void
    {
        DB::transaction(function () use ($owner, $room, $targetPlayerId, $die1, $die2, $uses) {
            $locked = GameRoom::whereKey($room->id)->lockForUpdate()->firstOrFail();
            $target = $targetPlayerId ? $this->playerInRoom($locked, $targetPlayerId) : null;

            $gmState = $this->getOrCreateGmState($locked);
            $gmState->dice_override = [
                'target_player_id' => $targetPlayerId,
                'die1' => $die1,
                'die2' => $die2,
                'remaining_uses' => $uses,
            ];
            $gmState->save();

            $this->logAudit($owner, $locked, 'set_dice', $target, [
                'die1' => $die1,
                'die2' => $die2,
                'uses' => $uses,
                'target_name' => $target?->name,
            ]);
        }, 3);
    }

    public function movePlayer(User $owner, GameRoom $room, int $playerId, int $tileId, bool $triggerEffect = false): void
    {
        $this->mutate($room, function (GameRoom $room) use ($owner, $playerId, $tileId, $triggerEffect) {
            $player = $this->playerInRoom($room, $playerId, lock: true);
            $oldPos = $player->position;

            $this->movement->jumpTo($player, $tileId);

            $tile = $this->board->tile($tileId);
            $this->state->log($room, 'gm_move', "GM memindahkan {$player->name} ke {$tile['name']}.");

            $this->logAudit($owner, $room, 'move_player', $player, [
                'from' => $oldPos,
                'to' => $tileId,
                'trigger_effect' => $triggerEffect,
            ]);
        });
    }

    public function giveProperty(User $owner, GameRoom $room, int $playerId, int $tileId): void
    {
        $this->mutate($room, function (GameRoom $room) use ($owner, $playerId, $tileId) {
            $player = $this->playerInRoom($room, $playerId);
            $ownership = PropertyOwnership::where('game_room_id', $room->id)
                ->where('tile_id', $tileId)
                ->lockForUpdate()
                ->firstOrFail();

            $oldOwner = $ownership->owner_player_id;
            $ownership->owner_player_id = $player->id;
            $ownership->is_mortgaged = false;
            $ownership->save();

            $tile = $this->board->tile($tileId);
            $this->state->log($room, 'gm_property', "GM memberikan {$tile['name']} kepada {$player->name}.");

            $this->logAudit($owner, $room, 'give_property', $player, [
                'tile_id' => $tileId,
                'tile_name' => $tile['name'],
                'previous_owner' => $oldOwner,
            ]);
        });
    }

    public function forceBuilding(User $owner, GameRoom $room, int $playerId, int $tileId, string $type): void
    {
        $this->mutate($room, function (GameRoom $room) use ($owner, $playerId, $tileId, $type) {
            $player = $this->playerInRoom($room, $playerId);
            $ownership = PropertyOwnership::where('game_room_id', $room->id)
                ->where('tile_id', $tileId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($type === 'add_house') {
                $ownership->houses = min(4, $ownership->houses + 1);
            } elseif ($type === 'remove_house') {
                $ownership->houses = max(0, $ownership->houses - 1);
            } elseif ($type === 'add_hotel') {
                $ownership->has_hotel = true;
                $ownership->houses = 0;
            } elseif ($type === 'remove_hotel') {
                $ownership->has_hotel = false;
            }
            $ownership->save();

            $tile = $this->board->tile($tileId);
            $this->state->log($room, 'gm_building', "GM mengubah bangunan di {$tile['name']} milik {$player->name}.");

            $this->logAudit($owner, $room, 'force_building', $player, [
                'tile_id' => $tileId,
                'type' => $type,
            ]);
        });
    }

    public function changeTurn(User $owner, GameRoom $room, int $nextPlayerId): void
    {
        $this->mutate($room, function (GameRoom $room) use ($owner, $nextPlayerId) {
            if ($room->status !== 'playing') {
                throw new GameRuleException('Permainan tidak sedang berlangsung.');
            }

            // Harus pemain room ini (validasi controller hanya mengecek ID ada di tabel mana pun).
            $next = $this->playerInRoom($room, $nextPlayerId);
            if ($next->is_bankrupt) {
                throw new GameRuleException('Pemain yang sudah bangkrut tidak bisa mendapat giliran.');
            }
            $current = $room->current_player_id ? GamePlayer::find($room->current_player_id) : null;

            $this->turns->begin($room, $next);

            $this->state->log($room, 'gm_turn', 'GM mengganti giliran dari ' . ($current?->name ?? '-') . " ke {$next->name}.");

            $this->logAudit($owner, $room, 'change_turn', $next, [
                'from_player_id' => $current?->id,
                'to_player_id' => $nextPlayerId,
            ]);
        });
    }

    public function toggleChaosMode(User $owner, GameRoom $room, bool $enabled): void
    {
        $this->mutate($room, function (GameRoom $room) use ($owner, $enabled) {
            $gmState = $this->getOrCreateGmState($room);
            $gmState->chaos_mode = $enabled;
            $gmState->save();

            $this->state->log($room, 'gm_event', 'GM ' . ($enabled ? 'mengaktifkan' : 'menonaktifkan') . ' Chaos Mode.');

            $this->logAudit($owner, $room, 'toggle_chaos', null, ['enabled' => $enabled]);
        });
    }

    public function enableGmMode(User $owner, GameRoom $room): void
    {
        $this->mutate($room, function (GameRoom $room) use ($owner) {
            $room->gm_enabled = true;

            $this->state->log($room, 'system', "Game Master Mode diaktifkan oleh {$owner->name}.");

            $this->logAudit($owner, $room, 'enable_gm_mode', null, []);
        });
    }

    private function getOrCreateGmState(GameRoom $room): GameMasterState
    {
        return GameMasterState::firstOrCreate(
            ['game_room_id' => $room->id],
            ['dice_override' => null, 'lucky' => null, 'rule_overrides' => null, 'chaos_mode' => false]
        );
    }

    private function logAudit(User $owner, GameRoom $room, string $action, ?GamePlayer $target, array $data): void
    {
        GameMasterAuditLog::create([
            'game_room_id' => $room->id,
            'user_id' => $owner->id,
            'action' => $action,
            'target_player_id' => $target?->id,
            'is_secret' => true,
            'before' => null,
            'after' => $data,
            'note' => $data['note'] ?? null,
        ]);
    }

    private function safeBroadcast(GameRoom $room): void
    {
        try {
            $this->state->broadcastState($room);
        } catch (\Throwable $e) {
            Log::warning('GM broadcast failed: ' . $e->getMessage());
        }
    }
}