<?php

namespace App\Services;

use App\Models\Setting;

/**
 * The stake amounts players can pick for duels and prize rooms. Admins add, switch off and remove amounts;
 * until they do, the defaults in config/game.php apply. A free duel (0) is always on offer and is not editable.
 */
class StakeCatalog
{
    public const KINDS = ['duel', 'room'];

    public const MAX_AMOUNT = 1_000_000_000;

    /** @return array<int, array{amount: int, enabled: bool}> every amount an admin has set up, smallest first */
    public function all(string $kind): array
    {
        $saved = Setting::read('stakes', []);

        $rows = isset($saved[$kind]) && is_array($saved[$kind])
            ? $saved[$kind]
            : array_map(fn ($a) => ['amount' => $a, 'enabled' => true], config("game.stakes.{$kind}", []));

        return $this->clean($rows, $kind);
    }

    /** @return array<int, int> amounts players can pick right now, smallest first */
    public function active(string $kind): array
    {
        // Practice mode: only free games are on offer.
        if (! app(WalletMode::class)->live()) {
            return [0];
        }

        $amounts = array_values(array_map(
            fn ($r) => $r['amount'],
            array_filter($this->all($kind), fn ($r) => $r['enabled'])
        ));

        if ($kind === 'duel' && ! in_array(0, $amounts, true)) {
            array_unshift($amounts, 0);
        }

        return $amounts;
    }

    public function allows(string $kind, int $stake): bool
    {
        return in_array($stake, $this->active($kind), true);
    }

    /** @param array<int, array{amount: int|string, enabled?: bool}> $rows */
    public function save(string $kind, array $rows): void
    {
        $saved = Setting::read('stakes', []);
        $saved[$kind] = $this->clean($rows, $kind);
        Setting::write('stakes', $saved);
    }

    /** Whole, positive, unique amounts, smallest first. Duels keep 0 out of the editable list. */
    private function clean(array $rows, string $kind): array
    {
        $byAmount = [];
        foreach ($rows as $r) {
            $amount = (int) ($r['amount'] ?? 0);
            if ($amount < 1 || $amount > self::MAX_AMOUNT) {
                continue;
            }
            $byAmount[$amount] = ['amount' => $amount, 'enabled' => (bool) ($r['enabled'] ?? true)];
        }
        ksort($byAmount);

        return array_values($byAmount);
    }
}
