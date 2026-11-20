<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Duel;
use App\Models\LedgerEntry;
use App\Models\Room;
use App\Models\Tournament;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * What the house has earned. Every fee is a row in `ledger_entries` with type `fee` and no player, written
 * the moment a game is played out. This page reads those rows: totals, a split by game type, a daily chart,
 * and the list of every fee with the game it came from.
 */
class AdminEarningsController extends Controller
{
    private const SOURCES = ['duel', 'room', 'tournament'];

    public function show(Request $request): JsonResponse
    {
        $data = $request->validate([
            'source' => ['nullable', 'in:'.implode(',', self::SOURCES)],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);

        $range = $this->fees($data);
        $now = now();
        $sum = fn (Builder $q) => (int) $q->sum('amount');
        $all = fn () => LedgerEntry::query()->where('type', 'fee');

        $bySource = [];
        foreach (self::SOURCES as $s) {
            $bySource[$s] = [
                'total' => $sum((clone $range)->where('ref_type', $s)),
                'games' => (clone $range)->where('ref_type', $s)->count(),
            ];
        }

        // One bar per day for the last 30 days, oldest first, including quiet days.
        $since = $now->copy()->subDays(29)->startOfDay();
        $perDay = $all()->where('created_at', '>=', $since)
            ->selectRaw('DATE(created_at) as day, SUM(amount) as total')->groupBy('day')->pluck('total', 'day');
        $daily = [];
        for ($d = $since->copy(); $d->lte($now); $d->addDay()) {
            $daily[] = ['date' => $d->toDateString(), 'total' => (int) ($perDay[$d->toDateString()] ?? 0)];
        }

        $page = (clone $range)->latest('id')->paginate((int) ($data['per_page'] ?? 25));
        $labels = $this->labels($page->getCollection());

        return response()->json(['data' => [
            'symbol' => config('game.coin.symbol'),
            'totals' => [
                'all_time' => $sum($all()),
                'today' => $sum($all()->where('created_at', '>=', $now->copy()->startOfDay())),
                'last_7_days' => $sum($all()->where('created_at', '>=', $now->copy()->subDays(6)->startOfDay())),
                'last_30_days' => $sum($all()->where('created_at', '>=', $since)),
                'filtered' => $sum(clone $range),
                // What was paid out to referrers, and what the house kept after it.
                'referrals_all_time' => (int) LedgerEntry::where('type', 'referral_cost')->sum('amount'),
                'referrals_last_30_days' => (int) LedgerEntry::where('type', 'referral_cost')->where('created_at', '>=', $since)->sum('amount'),
            ],
            'by_source' => $bySource,
            'daily' => $daily,
            'entries' => $page->getCollection()->map(fn ($e) => $this->row($e, $labels))->values(),
            'meta' => ['page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]]);
    }

    /** Every fee that matches the filters, as a spreadsheet-friendly file. */
    public function csv(Request $request): StreamedResponse
    {
        $data = $request->validate([
            'source' => ['nullable', 'in:'.implode(',', self::SOURCES)],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        $query = $this->fees($data)->latest('id');
        $symbol = config('game.coin.symbol');

        return response()->streamDownload(function () use ($query, $symbol) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['id', 'date_utc', 'source', 'game_id', 'game', "fee_{$symbol}"]);
            $query->chunk(500, function ($rows) use ($out) {
                $labels = $this->labels($rows);
                foreach ($rows as $e) {
                    $r = $this->row($e, $labels);
                    fputcsv($out, [$r['id'], $r['created_at'], $r['source'], $r['game_id'], $r['label'], $r['amount']]);
                }
            });
            fclose($out);
        }, 'wikkirush-earnings-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv']);
    }

    private function fees(array $f): Builder
    {
        return LedgerEntry::query()->where('type', 'fee')
            ->when($f['source'] ?? null, fn (Builder $q, $s) => $q->where('ref_type', $s))
            ->when($f['from'] ?? null, fn (Builder $q, $d) => $q->where('created_at', '>=', Carbon::parse($d)->startOfDay()))
            ->when($f['to'] ?? null, fn (Builder $q, $d) => $q->where('created_at', '<=', Carbon::parse($d)->endOfDay()));
    }

    /** A short description of each game a fee came from, looked up in one query per game type. */
    private function labels($entries): array
    {
        $ids = fn (string $type) => $entries->where('ref_type', $type)->pluck('ref_id')->filter()->unique()->all();
        $out = ['duel' => [], 'room' => [], 'tournament' => []];

        foreach (Duel::whereIn('id', $ids('duel'))->get(['id', 'stake']) as $d) {
            $out['duel'][$d->id] = '1v1 duel, stake '.number_format((int) $d->stake);
        }

        $rooms = Room::whereIn('id', $ids('room'))->get(['id', 'stake', 'category_id']);
        $cats = Category::whereIn('id', $rooms->pluck('category_id')->filter())->pluck('name', 'id');
        foreach ($rooms as $r) {
            $out['room'][$r->id] = 'Room'.(isset($cats[$r->category_id]) ? ', '.$cats[$r->category_id] : '').', stake '.number_format((int) $r->stake);
        }

        foreach (Tournament::whereIn('id', $ids('tournament'))->get(['id', 'type', 'stake', 'starts_at']) as $t) {
            $out['tournament'][$t->id] = ucfirst((string) $t->type).' tournament, stake '.number_format((int) $t->stake);
        }

        return $out;
    }

    private function row(LedgerEntry $e, array $labels): array
    {
        return [
            'id' => (int) $e->id,
            'amount' => (int) $e->amount,
            'source' => (string) $e->ref_type,
            'game_id' => $e->ref_id ? (int) $e->ref_id : null,
            'label' => $labels[$e->ref_type][$e->ref_id] ?? ucfirst((string) $e->ref_type),
            'created_at' => $e->created_at?->utc()->toIso8601String(),
        ];
    }
}
