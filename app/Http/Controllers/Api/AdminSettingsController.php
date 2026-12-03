<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LedgerEntry;
use App\Models\Room;
use App\Services\ReferralService;
use App\Services\RoomService;
use App\Services\StakeCatalog;
use App\Services\TournamentService;
use App\Services\WalletMode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class AdminSettingsController extends Controller
{
    public function __construct(private readonly RoomService $rooms, private readonly TournamentService $tournaments)
    {
    }

    public function show(): JsonResponse
    {
        return response()->json(['data' => [
            'wallet_live' => app(WalletMode::class)->live(),
            'competition_mode' => $this->rooms->mode(),
            'rooms' => $this->rooms->limits() + ['hard_min' => 2, 'hard_max' => 50],
            'stakes' => ['duel' => app(StakeCatalog::class)->all('duel'), 'room' => app(StakeCatalog::class)->all('room')],
            'referral' => ['percent' => app(ReferralService::class)->percent(), 'max_percent' => app(ReferralService::class)->maxPercent()],
            'tournament_entry' => $this->tournaments->stakeSettings(),
            'tournament_fee_percent' => (int) config('game.tournament.fee_percent'),
            'fees' => [
                'duel_percent' => (int) config('game.duel_fee_percent'),
                'room_percent' => (int) config('game.rooms.fee_percent'),
            ],
            'house_fees_total' => (int) LedgerEntry::where('type', 'fee')->sum('amount'),
            'rooms_open' => Room::whereIn('status', ['open', 'running'])->count(),
            'symbol' => config('game.coin.symbol'),
        ]]);
    }

    /**
     * Live: wallets and real stakes. Off (practice): every new game is free and no wallet is needed.
     * Games that already hold stakes still settle normally.
     */
    public function updateWallet(Request $request): JsonResponse
    {
        $data = $request->validate(['live' => ['required', 'boolean']]);

        app(WalletMode::class)->set((bool) $data['live']);
        $this->tournaments->applyWalletMode();

        return $this->show();
    }

    /** Choose what the lobby offers: staked prize rooms, free tournaments, or both. */
    public function updateMode(Request $request): JsonResponse
    {
        $data = $request->validate(['mode' => ['required', 'in:rooms,tournaments,both']]);
        $this->rooms->setMode($data['mode']);

        return $this->show();
    }

    /**
     * Stake and players needed for each tournament type. A stake of 0 keeps it free.
     * Applies to tournaments that open from now on (and to a current one nobody has joined yet).
     */
    public function updateTournaments(Request $request): JsonResponse
    {
        $rules = [];
        foreach (array_keys(config('game.tournament.types')) as $type) {
            $rules[$type] = ['required', 'array'];
            $rules["{$type}.stake"] = ['required', 'integer', 'min:0', 'max:1000000000'];
            $rules["{$type}.min_players"] = ['required', 'integer', 'min:2', 'max:1000'];
            $rules["{$type}.max_players"] = ['required', 'integer', 'min:0', 'max:10000'];
        }
        $data = $request->validate($rules);

        $clean = [];
        foreach ($data as $type => $s) {
            if ($s['max_players'] > 0 && $s['max_players'] < $s['min_players']) {
                throw ValidationException::withMessages(["{$type}.max_players" => ['The maximum cannot be lower than the minimum (use 0 for no limit).']]);
            }
            $clean[$type] = ['stake' => (int) $s['stake'], 'min_players' => (int) $s['min_players'], 'max_players' => (int) $s['max_players']];
        }

        $this->tournaments->saveStakeSettings($clean);

        return $this->show();
    }

    /** What share of the house fee a referrer earns from their friends' staked games. 0 switches referrals off. */
    public function updateReferral(Request $request): JsonResponse
    {
        $max = app(ReferralService::class)->maxPercent();
        $data = $request->validate(['percent' => ['required', 'integer', 'min:0', 'max:'.$max]]);

        app(ReferralService::class)->setPercent((int) $data['percent']);

        return $this->show();
    }

    /**
     * The stake amounts on offer for duels and prize rooms. Send the whole list for a kind: amounts left out are
     * removed, `enabled: false` hides one without deleting it. Rooms already open keep the stake they started with.
     */
    public function updateStakes(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', 'in:duel,room'],
            'stakes' => ['present', 'array', 'max:20'],
            'stakes.*.amount' => ['required', 'integer', 'min:1', 'max:'.StakeCatalog::MAX_AMOUNT],
            'stakes.*.enabled' => ['sometimes', 'boolean'],
        ]);

        $amounts = array_column($data['stakes'], 'amount');
        if (count($amounts) !== count(array_unique($amounts))) {
            throw ValidationException::withMessages(['stakes' => ['Each amount can only be listed once.']]);
        }

        // A room cannot be joined with no stake on offer, so keep at least one amount switched on.
        if ($data['kind'] === 'room' && ! collect($data['stakes'])->contains(fn ($r) => $r['enabled'] ?? true)) {
            throw ValidationException::withMessages(['stakes' => ['Keep at least one room stake switched on.']]);
        }

        app(StakeCatalog::class)->save($data['kind'], $data['stakes']);

        return $this->show();
    }

    /** Change how many players a prize room takes. Rooms already open keep their numbers. */
    public function updateRooms(Request $request): JsonResponse
    {
        $data = $request->validate([
            'min_players' => ['required', 'integer', 'min:2', 'max:50'],
            'max_players' => ['required', 'integer', 'min:2', 'max:50'],
        ]);

        if ($data['min_players'] > $data['max_players']) {
            throw ValidationException::withMessages(['min_players' => ['The minimum cannot be higher than the maximum.']]);
        }

        $this->rooms->setLimits((int) $data['min_players'], (int) $data['max_players']);

        return $this->show();
    }
}
