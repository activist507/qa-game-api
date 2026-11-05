<?php

namespace App\Services;

use App\Enums\Difficulty;
use App\Enums\QuestionSource;
use App\Enums\QuestionStatus;
use App\Models\Category;
use App\Models\Question;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Loads questions into the bank from either of two row shapes:
 *
 *  1. Our own format:
 *     {"category": "crypto", "difficulty": "easy", "question": "...",
 *      "correct": "...", "incorrect": ["...", "..."], "explanation": "..."}
 *
 *  2. Open Trivia DB format (what most free trivia datasets use):
 *     {"category": "...", "difficulty": "easy", "question": "...",
 *      "correct_answer": "...", "incorrect_answers": ["...", "..."]}
 *     Text there is HTML-encoded, so it is decoded on the way in.
 *
 * Duplicates (same question text, any category or source) are skipped.
 */
class QuestionImporter
{
    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{created: int, skipped: int, errors: array<int, string>}
     */
    public function import(
        array $rows,
        QuestionSource $source = QuestionSource::Import,
        ?string $forcedCategory = null,
        QuestionStatus $status = QuestionStatus::Published,
    ): array {
        $created = 0;
        $skipped = 0;
        $errors = [];

        foreach ($rows as $index => $raw) {
            try {
                $row = $this->normalize((array) $raw, $forcedCategory);
            } catch (InvalidArgumentException $e) {
                $errors[$index] = $e->getMessage();
                continue;
            }

            $fingerprint = sha1(mb_strtolower($row['question']));

            if (Question::where('fingerprint', $fingerprint)->exists()) {
                $skipped++;
                continue;
            }

            DB::transaction(function () use ($row, $fingerprint, $source, $status) {
                $question = Question::create([
                    'category_id' => $row['category']->id,
                    'body' => $row['question'],
                    'difficulty' => $row['difficulty'],
                    'explanation' => $row['explanation'],
                    'source' => $source,
                    'status' => $status,
                    'fingerprint' => $fingerprint,
                ]);

                $question->options()->createMany($row['options']);
            });

            $created++;
        }

        return ['created' => $created, 'skipped' => $skipped, 'errors' => $errors];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array{category: Category, difficulty: Difficulty, question: string, explanation: ?string, options: array<int, array<string, mixed>>}
     */
    private function normalize(array $raw, ?string $forcedCategory): array
    {
        $isOpenTdb = array_key_exists('correct_answer', $raw);

        $clean = fn (mixed $value): string => trim(
            $isOpenTdb
                ? html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8')
                : (string) $value
        );

        $question = $clean($raw['question'] ?? '');
        $correct = $clean($isOpenTdb ? ($raw['correct_answer'] ?? '') : ($raw['correct'] ?? ''));
        $incorrect = array_values(array_filter(
            array_map($clean, (array) ($isOpenTdb ? ($raw['incorrect_answers'] ?? []) : ($raw['incorrect'] ?? []))),
            fn (string $answer) => $answer !== ''
        ));

        if ($question === '') {
            throw new InvalidArgumentException('Question text is empty.');
        }
        if ($correct === '') {
            throw new InvalidArgumentException('Correct answer is empty.');
        }
        if (count($incorrect) < 1 || count($incorrect) > 5) {
            throw new InvalidArgumentException('A question needs between 1 and 5 wrong answers.');
        }

        $all = array_merge([$correct], $incorrect);
        if (count(array_unique(array_map('mb_strtolower', $all))) !== count($all)) {
            throw new InvalidArgumentException('Answer options must all be different.');
        }
        foreach ($all as $answer) {
            if (mb_strlen($answer) > 255) {
                throw new InvalidArgumentException('An answer option is longer than 255 characters.');
            }
        }

        $categoryName = $forcedCategory ?? (string) ($raw['category'] ?? '');
        $category = Category::where('slug', Str::slug($categoryName))->first();
        if (! $category) {
            throw new InvalidArgumentException("Unknown category [{$categoryName}].");
        }

        $explanation = isset($raw['explanation']) ? trim((string) $raw['explanation']) : null;

        // Stored with the correct answer first. The game always shuffles when
        // it serves a question, so the stored order is never shown to players.
        $options = [];
        foreach ($all as $position => $answer) {
            $options[] = [
                'body' => $answer,
                'is_correct' => $position === 0,
                'position' => $position,
            ];
        }

        return [
            'category' => $category,
            'difficulty' => Difficulty::fromLabel((string) ($raw['difficulty'] ?? 'easy')),
            'question' => $question,
            'explanation' => $explanation === '' ? null : $explanation,
            'options' => $options,
        ];
    }
}
