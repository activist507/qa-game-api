<?php

namespace Tests\Feature;

use App\Models\LedgerEntry;
use App\Models\User;
use App\Services\Ledger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The admin Earnings page reads the fee rows the ledger already writes whenever a game is played out. */
class EarningsTest extends TestCase
{
    use RefreshDatabase;

    private function fee(int $amount, string $type, int $id, ?string $at = null): void
    {
        app(Ledger::class)->fee($amount, $type, $id);
        if ($at) {
            LedgerEntry::query()->latest('id')->first()->forceFill(['created_at' => $at])->save();
        }
    }

    private function admin(): void
    {
        Sanctum::actingAs(User::factory()->create(['is_admin' => true]));
    }

    public function test_totals_add_up_by_period_and_by_game_type(): void
    {
        $this->fee(20, 'duel', 1);
        $this->fee(50, 'room', 2);
        $this->fee(30, 'tournament', 3, now()->subDays(3)->toDateTimeString());
        $this->fee(100, 'duel', 4, now()->subDays(20)->toDateTimeString());
        $this->fee(7, 'room', 5, now()->subDays(60)->toDateTimeString());

        // Money that is not a fee must never be counted as earnings.
        LedgerEntry::create(['user_id' => null, 'type' => 'credit', 'amount' => 999, 'ref_type' => 'duel', 'ref_id' => 9]);

        $this->admin();
        $data = $this->getJson('/api/admin/earnings')->assertOk()->json('data');

        $this->assertSame(207, $data['totals']['all_time']);
        $this->assertSame(70, $data['totals']['today']);
        $this->assertSame(100, $data['totals']['last_7_days']);
        $this->assertSame(200, $data['totals']['last_30_days']);
        $this->assertSame(120, $data['by_source']['duel']['total']);
        $this->assertSame(2, $data['by_source']['duel']['games']);
        $this->assertSame(57, $data['by_source']['room']['total']);
        $this->assertSame(30, $data['by_source']['tournament']['total']);
        $this->assertCount(30, $data['daily']);
        $this->assertSame(70, end($data['daily'])['total']);
        $this->assertSame(5, $data['meta']['total']);
    }

    public function test_the_list_can_be_filtered_by_game_type_and_date(): void
    {
        $this->fee(20, 'duel', 1);
        $this->fee(50, 'room', 2);
        $this->fee(30, 'duel', 3, now()->subDays(10)->toDateTimeString());
        $this->admin();

        $only = $this->getJson('/api/admin/earnings?source=duel')->json('data');
        $this->assertSame(2, $only['meta']['total']);
        $this->assertSame(50, $only['totals']['filtered']);

        $recent = $this->getJson('/api/admin/earnings?from='.now()->subDay()->toDateString())->json('data');
        $this->assertSame(2, $recent['meta']['total']);
        $this->assertSame(70, $recent['totals']['filtered']);
    }

    public function test_each_row_names_the_game_it_came_from(): void
    {
        $this->fee(20, 'duel', 77);
        $this->admin();

        $row = $this->getJson('/api/admin/earnings')->json('data.entries.0');

        $this->assertSame(['duel', 77, 20], [$row['source'], $row['game_id'], $row['amount']]);
        $this->assertNotEmpty($row['label']);
    }

    public function test_the_csv_export_has_a_header_and_one_line_per_fee(): void
    {
        $this->fee(20, 'duel', 1);
        $this->fee(50, 'room', 2);
        $this->admin();

        $csv = $this->get('/api/admin/earnings/export')->assertOk()->streamedContent();
        $lines = array_values(array_filter(explode("\n", trim($csv))));

        $this->assertCount(3, $lines);
        $this->assertStringStartsWith('id,date_utc,source,game_id,game,fee_', $lines[0]);
        $this->assertStringContainsString(',room,2,', $lines[1]); // newest first
    }

    public function test_only_admins_can_see_earnings(): void
    {
        $this->fee(20, 'duel', 1);
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/admin/earnings')->assertForbidden();
        $this->get('/api/admin/earnings/export')->assertForbidden();
    }
}
