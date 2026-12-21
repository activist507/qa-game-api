<?php

namespace Tests\Feature;

use App\Enums\QuestionSource;
use App\Exceptions\GameException;
use App\Models\GameSession;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\SessionAnswer;
use App\Models\User;
use App\Services\GameEngine;
use App\Services\QuestionImporter;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The parts that make a tap feel instant: the next question sent ahead, its clock starting when
 * the answer arrives, answers that overtake each other, and fewer database round trips.
 */
class AnswerLookaheadTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config(['game.achievements' => [], 'game.out_of_order_wait_ms' => 0]);
        $this->freezeTime();

        $this->seed(CategorySeeder::class);
        $this->user = User::factory()->create();
        Sanctum::actingAs($this->user);

        $rows = [];
        for ($i = 1; $i <= 8; $i++) {
            $rows[] = ['category' => 'football', 'difficulty' => 'easy', 'question' => "football easy question {$i}?", 'correct' => 'Right', 'incorrect' => ['Wrong A', 'Wrong B', 'Wrong C'], 'explanation' => 'Because.'];
        }
        app(QuestionImporter::class)->import($rows, QuestionSource::Own);
    }

    /** @return array<string, mixed> */
    private function startRound(): array
    {
        return $this->postJson('/api/sessions/start', ['category' => 'football'])->assertCreated()->json('data');
    }

    private function answerQuestion(int $sessionId, int $questionId, bool $correct = true): TestResponse
    {
        $option = QuestionOption::where('question_id', $questionId)->where('is_correct', $correct)->firstOrFail();

        return $this->postJson("/api/sessions/{$sessionId}/answer", ['question_id' => $questionId, 'option_id' => $option->id]);
    }

    public function test_the_next_question_is_sent_ahead_with_its_own_answer_key(): void
    {
        $state = $this->startRound();

        $next = $state['next_question'];
        $this->assertNotNull($next);
        $this->assertNotSame($state['question']['id'], $next['id']);
        $this->assertCount(4, $next['options']);
        $this->assertNotEmpty($next['answer_key']);
        $this->assertStringNotContainsString('is_correct', json_encode($next));

        // Answering brings exactly that question up, options in the order already sent.
        $after = $this->answerQuestion($state['id'], $state['question']['id'])->assertOk()->json('data.session');
        $this->assertSame($next, $after['question']);
        $this->assertNotNull($after['next_question']);
        $this->assertNotContains($after['next_question']['id'], [$state['question']['id'], $next['id']]);
    }

    public function test_the_rules_come_with_the_round_so_the_browser_can_score_a_tap(): void
    {
        $rules = $this->startRound()['rules'];

        $this->assertSame(90000, $rules['max_bank_ms']);
        $this->assertSame(2000, $rules['bonus_ms'][1]);
        $this->assertSame(3000, $rules['penalty_ms']);
        $this->assertSame(10, $rules['points'][1]);
        $this->assertSame(3, $rules['combo_step']);
    }

    public function test_the_next_questions_clock_starts_when_the_answer_arrives(): void
    {
        $state = $this->startRound();
        $this->travel(4)->seconds();

        // The answer reached the server 300ms ago; scoring it took until now.
        $engine = app(GameEngine::class);
        $session = GameSession::findOrFail($state['id']);
        $option = QuestionOption::where('question_id', $state['question']['id'])->where('is_correct', true)->firstOrFail();
        $out = $engine->answer($session, $state['question']['id'], $option->id, $engine->nowMs() - 300);

        // Timed up to arrival: 60s - 3.7s + 2s bonus. The new question has been on the clock since
        // then, because the player already had it on screen.
        $this->assertSame(58300, (int) $session->fresh()->time_bank_ms);
        $this->assertSame(300, $out['session']['question_elapsed_ms']);
        $this->assertSame(58000, $out['session']['time_remaining_ms']);
        $this->assertSame(3700, (int) SessionAnswer::firstOrFail()->response_ms);
    }

    public function test_without_prefetch_nothing_is_sent_ahead_and_the_clock_starts_on_the_reply(): void
    {
        config(['game.prefetch' => 'off']);
        $state = $this->startRound();
        $this->assertNull($state['next_question']);

        $engine = app(GameEngine::class);
        $option = QuestionOption::where('question_id', $state['question']['id'])->where('is_correct', true)->firstOrFail();
        $out = $engine->answer(GameSession::findOrFail($state['id']), $state['question']['id'], $option->id, $engine->nowMs() - 300);

        $this->assertNull($out['session']['next_question']);
        $this->assertSame(0, $out['session']['question_elapsed_ms']);
    }

    public function test_free_prefetch_holds_the_next_question_back_only_when_coins_are_at_stake(): void
    {
        config(['game.prefetch' => 'free']);

        // A plain solo round has nothing at stake.
        $this->assertNotNull($this->startRound()['next_question']);
    }

    public function test_an_answer_that_overtakes_the_one_before_it_is_refused_without_scoring(): void
    {
        $state = $this->startRound();

        // The next question's answer arrives first, and the earlier one never does.
        $this->answerQuestion($state['id'], $state['next_question']['id'])
            ->assertStatus(409)
            ->assertJsonPath('error', 'out_of_order');

        $this->assertDatabaseCount('session_answers', 0);
        // The earlier answer still counts when it turns up.
        $this->answerQuestion($state['id'], $state['question']['id'])->assertOk();
        $this->answerQuestion($state['id'], $state['next_question']['id'])->assertOk();
        $this->assertDatabaseCount('session_answers', 2);
    }

    public function test_in_turn_retries_an_answer_until_the_one_before_it_is_in(): void
    {
        config(['game.out_of_order_wait_ms' => 1000]);
        $tries = 0;

        $result = app(GameEngine::class)->inTurn(function () use (&$tries) {
            if (++$tries < 3) {
                throw new GameException('out_of_order', 'Not yet.', 409);
            }

            return 'scored';
        });

        $this->assertSame('scored', $result);
        $this->assertSame(3, $tries);
    }

    public function test_in_turn_does_not_retry_other_errors(): void
    {
        $tries = 0;

        try {
            app(GameEngine::class)->inTurn(function () use (&$tries) {
                $tries++;
                throw new GameException('stale_question', 'Old.', 409);
            });
            $this->fail('Expected the error to be rethrown.');
        } catch (GameException $e) {
            $this->assertSame('stale_question', $e->errorCode);
        }

        $this->assertSame(1, $tries);
    }

    public function test_an_edited_question_is_not_served_stale_from_the_cache(): void
    {
        $state = $this->startRound();

        Question::findOrFail($state['question']['id'])->update(['body' => 'Edited while cached?']);

        $this->getJson('/api/sessions/active')->assertOk()->assertJsonPath('data.question.body', 'Edited while cached?');
    }

    public function test_a_correct_option_changed_by_the_admin_is_used_for_scoring(): void
    {
        $state = $this->startRound();
        $qid = $state['question']['id'];
        $this->answerQuestion($state['id'], $qid); // caches the question

        // A plain query, as the admin screen uses: no model events. The flush in the controller
        // is what keeps the cache right, so do the same here.
        $state2 = GameSession::findOrFail($state['id']);
        $current = (int) $state2->current_question_id;
        $wrong = QuestionOption::where('question_id', $current)->where('is_correct', false)->firstOrFail();
        QuestionOption::where('question_id', $current)->update(['is_correct' => false]);
        QuestionOption::whereKey($wrong->id)->update(['is_correct' => true]);
        app(\App\Services\QuestionBank::class)->flush();

        $this->postJson("/api/sessions/{$state['id']}/answer", ['question_id' => $current, 'option_id' => $wrong->id])
            ->assertOk()
            ->assertJsonPath('data.result.correct', true);
    }

    public function test_an_answer_takes_far_fewer_database_round_trips(): void
    {
        $state = $this->startRound();
        $option = QuestionOption::where('question_id', $state['question']['id'])->where('is_correct', true)->firstOrFail();
        $count = 0;
        DB::listen(function () use (&$count) {
            $count++;
        });

        $this->postJson("/api/sessions/{$state['id']}/answer", ['question_id' => $state['question']['id'], 'option_id' => $option->id])->assertOk();

        // Was 11 (19 with the database cache store): session lookup and lock, the answer row, one
        // read for the newly picked question, and the session update. Auth is faked in tests.
        $this->assertLessThanOrEqual(5, $count);
    }

    public function test_the_token_is_not_written_to_on_every_request(): void
    {
        $token = $this->user->createToken('t');
        $this->app['auth']->forgetGuards();

        $this->travel(5)->minutes();
        $this->withHeader('Authorization', 'Bearer '.$token->plainTextToken)->getJson('/api/sessions/active')->assertOk();

        $this->assertNull($token->accessToken->fresh()->last_used_at);
    }
}
