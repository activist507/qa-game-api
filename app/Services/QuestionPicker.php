<?php

namespace App\Services;

use App\Models\Question;
use Illuminate\Support\Facades\DB;

/**
 * Chooses a fixed, ordered list of live questions for a duel or tournament.
 */
class QuestionPicker
{
    /**
     * Takes up to the wanted number of questions at each difficulty (easy first), then, if a
     * category is thin at some difficulty, fills the gap with whatever else it has, so a
     * category with 25 questions of any mix still yields 25. The list runs from easy to hard.
     *
     * @param  array<int, int>  $sequence  difficulty => how many
     * @return array<int, int> question ids
     */
    public function pick(int $categoryId, array $sequence): array
    {
        ksort($sequence);

        $ids = [];
        foreach ($sequence as $difficulty => $count) {
            $ids = array_merge($ids, Question::published()
                ->where('category_id', $categoryId)
                ->where('difficulty', $difficulty)
                ->inRandomOrder()
                ->limit($count)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all());
        }

        $missing = array_sum($sequence) - count($ids);
        if ($missing > 0) {
            $ids = array_merge($ids, Question::published()
                ->where('category_id', $categoryId)
                ->whereNotIn('id', $ids)
                ->inRandomOrder()
                ->limit($missing)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all());
        }

        if ($ids === []) {
            return [];
        }

        // Easy to hard, random within each difficulty.
        return DB::table('questions')
            ->whereIn('id', $ids)
            ->orderBy('difficulty')
            ->inRandomOrder()
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
