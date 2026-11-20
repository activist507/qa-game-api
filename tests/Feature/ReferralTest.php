<?php

namespace Tests\Feature;

use App\Enums\QuestionSource;
use App\Models\GameSession;
use App\Models\LedgerEntry;
use App\Models\QuestionOption;
use App\Models\User;
use App\Services\QuestionImporter;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use App\Models\ReferralCommission;
use App\Services\ReferralService;
use App\Support\Base58;
use Tests\TestCase;

/** Players invite friends; the friend's staked games earn the inviter a share of the house fee. */
class ReferralTest extends TestCase
{
    use RefreshDatabase;

    private User $ada;
    private User $bo;
    private User $cy;

    protected function setUp(): void
    {
        parent::setUp();

        config(['game.achievements' => [], 'game.require_wallet' => false, 'game.referral.percent' => 20]);
        $this->freezeTime();
        $this->seed(CategorySeeder::class);

        $rows = [];
        foreach (['easy' => 12, 'medium' => 24, 'hard' => 24] as $difficulty => $count) {
            for ($i = 1; $i <= $count; $i++) {
                $rows[] = ['category' => 'football', 'difficulty' => $difficulty, 'question' => "football {$difficulty} question {$i}?",
                    'correct' => 'Right', 'incorrect' => ['Wrong A', 'Wrong B', 'Wrong C'], 'explanation' => 'Because.'];
            }
        }
        app(QuestionImporter::class)->import($rows, QuestionSource::Own);

        $this->cy = User::factory()->create(['username' => 'cy', 'balance' => 0, 'wallet_address' => 'CyWallet'.str_repeat('1', 30)]);
        $this->ada = User::factory()->create(['username' => 'ada', 'balance' => 1000, 'referred_by' => $this->cy->id]);
        $this->bo = User::factory()->create(['username' => 'bo', 'balance' => 1000]);
    }

    private function balance(User $u): int
    {
        return (int) User::whereKey($u->id)->value('balance');
    }

    private function queue(User $u, int $stake)
    {
        Sanctum::actingAs($u);

        return $this->postJson('/api/duels/queue', ['category' => 'football', 'stake' => $stake]);
    }

    /** Plays a 100-stake duel that ada wins, and returns once it has settled. */
    private function playDuel(): int
    {
        $this->queue($this->ada, 100)->assertOk();
        $id = (int) $this->queue($this->bo, 100)->assertOk()->json('data.duel.id');
        $this->travel(5)->seconds();

        $question = (int) GameSession::where('user_id', $this->ada->id)->where('duel_id', $id)->value('current_question_id');
        $option = QuestionOption::where('question_id', $question)->where('is_correct', true)->firstOrFail();
        Sanctum::actingAs($this->ada);
        $this->postJson("/api/duels/{$id}/answer", ['question_id' => $question, 'option_id' => $option->id])->assertOk();
        $this->postJson("/api/duels/{$id}/leave")->assertOk();
        Sanctum::actingAs($this->bo);
        $this->postJson("/api/duels/{$id}/leave")->assertOk();

        return $id;
    }

    public function test_the_referrer_earns_a_share_of_the_fee_their_friends_stake_produced(): void
    {
        $id = $this->playDuel();

        // Fee is 20 (10% of 200). Ada's half is 10, and 20% of that is 2.
        $this->assertSame(2, $this->balance($this->cy));
        $this->assertSame(1, ReferralCommission::where('referrer_id', $this->cy->id)->where('ref_id', $id)->count());
        $this->assertSame(2, (int) LedgerEntry::where('type', 'referral')->where('user_id', $this->cy->id)->sum('amount'));
        $this->assertSame(2, (int) LedgerEntry::whereNull('user_id')->where('type', 'referral_cost')->sum('amount'));
    }

    public function test_the_friends_own_money_is_not_touched(): void
    {
        $this->playDuel();

        // Winner still gets pool minus the full fee, exactly as without referrals.
        $this->assertSame(1080, $this->balance($this->ada));
        $this->assertSame(900, $this->balance($this->bo));
        $this->assertSame(20, (int) LedgerEntry::whereNull('user_id')->where('type', 'fee')->sum('amount'));
    }

    public function test_a_player_nobody_invited_pays_no_commission(): void
    {
        $this->ada->forceFill(['referred_by' => null])->save();

        $this->playDuel();

        $this->assertSame(0, ReferralCommission::count());
        $this->assertSame(0, $this->balance($this->cy));
    }

    public function test_both_players_referrers_are_paid(): void
    {
        $dee = User::factory()->create(['username' => 'dee', 'balance' => 0, 'wallet_address' => 'DeeWallet'.str_repeat('1', 30)]);
        $this->bo->forceFill(['referred_by' => $dee->id])->save();

        $this->playDuel();

        $this->assertSame(2, $this->balance($this->cy));
        $this->assertSame(2, $this->balance($dee));
    }

    public function test_switching_referrals_off_pays_nothing(): void
    {
        app(ReferralService::class)->setPercent(0);

        $this->playDuel();

        $this->assertSame(0, ReferralCommission::count());
    }

    public function test_the_same_game_can_never_pay_twice(): void
    {
        $id = $this->playDuel();
        $before = $this->balance($this->cy);

        $paid = app(ReferralService::class)->commission($this->ada->id, 10, 'duel', $id);

        $this->assertSame(0, $paid);
        $this->assertSame($before, $this->balance($this->cy));
    }

    public function test_free_duels_earn_nothing(): void
    {
        $this->queue($this->ada, 0)->assertOk();
        $this->queue($this->bo, 0)->assertOk();

        $this->assertSame(0, ReferralCommission::count());
    }

    // ----- who counts as referred -----

    public function test_a_code_is_attached_once_and_never_to_yourself(): void
    {
        $svc = app(ReferralService::class);
        $code = $svc->codeFor($this->cy);

        $this->assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{8}$/', $code);
        $this->assertSame($code, $svc->codeFor($this->cy->fresh())); // stable

        $svc->attach($this->cy, $code);
        $this->assertNull($this->cy->fresh()->referred_by);

        $svc->attach($this->bo, strtolower($code)); // case does not matter
        $this->assertSame($this->cy->id, $this->bo->fresh()->referred_by);

        $other = User::factory()->create(['wallet_address' => 'Other'.str_repeat('1', 30)]);
        $svc->attach($this->bo, $svc->codeFor($other)); // already has a referrer
        $this->assertSame($this->cy->id, $this->bo->fresh()->referred_by);
    }

    public function test_unknown_codes_and_guest_referrers_are_ignored(): void
    {
        $svc = app(ReferralService::class);
        $guest = User::factory()->create(['is_guest' => true, 'wallet_address' => null]);
        $guestCode = $svc->codeFor($guest);

        $svc->attach($this->bo, 'NOSUCHCD');
        $svc->attach($this->bo, $guestCode);

        $this->assertNull($this->bo->fresh()->referred_by);
    }

    public function test_a_new_wallet_signing_in_with_a_link_is_attached_to_the_inviter(): void
    {
        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('Enable the sodium extension in php.ini to run wallet tests.');
        }

        $code = app(ReferralService::class)->codeFor($this->cy);
        $pair = sodium_crypto_sign_keypair();
        $address = Base58::encode(sodium_crypto_sign_publickey($pair));
        $nonce = $this->postJson('/api/auth/wallet/nonce', ['address' => $address])->assertOk();
        $signature = base64_encode(sodium_crypto_sign_detached($nonce->json('message'), sodium_crypto_sign_secretkey($pair)));

        $this->postJson('/api/auth/wallet/verify', ['address' => $address, 'nonce' => $nonce->json('nonce'), 'signature' => $signature, 'ref' => $code])->assertOk();

        $this->assertSame($this->cy->id, User::where('wallet_address', $address)->value('referred_by'));
    }

    // ----- the page and the admin setting -----

    public function test_the_referrals_page_shows_the_code_friends_and_earnings(): void
    {
        $this->playDuel();

        Sanctum::actingAs($this->cy);
        $data = $this->getJson('/api/referrals')->assertOk()->json('data');

        $this->assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{8}$/', $data['code']);
        $this->assertSame(20, $data['percent']);
        $this->assertSame(['friends' => 1, 'earned' => 2, 'games' => 1], $data['stats']);
        $this->assertSame(['ada', 1, 2], [$data['friends'][0]['username'], $data['friends'][0]['games'], $data['friends'][0]['earned']]);
        $this->assertSame(['duel', 'ada', 2], [$data['recent'][0]['source'], $data['recent'][0]['friend'], $data['recent'][0]['amount']]);
    }

    public function test_admin_sets_the_percent_within_limits(): void
    {
        Sanctum::actingAs(User::factory()->create(['is_admin' => true]));

        $this->putJson('/api/admin/settings/referral', ['percent' => 35])->assertOk()->assertJsonPath('data.referral.percent', 35);
        $this->putJson('/api/admin/settings/referral', ['percent' => 0])->assertOk()->assertJsonPath('data.referral.percent', 0);
        $this->putJson('/api/admin/settings/referral', ['percent' => 51])->assertStatus(422);
        $this->putJson('/api/admin/settings/referral', ['percent' => -1])->assertStatus(422);

        Sanctum::actingAs(User::factory()->create());
        $this->putJson('/api/admin/settings/referral', ['percent' => 10])->assertForbidden();
    }

    public function test_the_earnings_page_shows_what_was_paid_to_referrers(): void
    {
        $this->playDuel();

        Sanctum::actingAs(User::factory()->create(['is_admin' => true]));
        $totals = $this->getJson('/api/admin/earnings')->assertOk()->json('data.totals');

        $this->assertSame(20, $totals['all_time']);
        $this->assertSame(2, $totals['referrals_all_time']);
    }
}
