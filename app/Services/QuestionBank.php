<?php

namespace App\Services;

use App\Models\Question;
use App\Models\QuestionOption;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Questions and their options, read through the cache. Questions hardly ever change while people
 * play, yet every answer used to fetch them again from the database: two or three round trips per
 * tap, which adds up when the database is far from the server.
 *
 * Any change to a question or option (saving a model, the admin's bulk edits, an import) calls
 * flush(), which moves every key to a new version so nothing stale is served. Edits made straight
 * in the database bypass that; they show up within the TTLs below.
 *
 * Rows are cached as plain arrays: config/cache.php refuses to unserialize objects.
 */
class QuestionBank
{
    private const QUESTION_TTL = 3600;

    private const POOL_TTL = 600;

    /** @var array<int, array{0: Question, 1: Collection<int, QuestionOption>}|null> this request's lookups */
    private array $memo = [];

    private ?int $version = null;

    private bool $flushed = false;

    private bool $readSinceFlush = false;

    /**
     * A question with its options (all of them, correct flag included: never sent to the browser as is).
     *
     * @return array{0: Question, 1: Collection<int, QuestionOption>}|null
     */
    public function get(int $id): ?array
    {
        if (array_key_exists($id, $this->memo)) {
            return $this->memo[$id];
        }

        $row = $this->cache()->remember($this->key("q:{$id}"), self::QUESTION_TTL, fn () => $this->load($id));

        if (! $row) {
            return $this->memo[$id] = null;
        }

        return $this->memo[$id] = [
            Question::hydrate([$row['question']])->first(),
            QuestionOption::hydrate($row['options']),
        ];
    }

    /**
     * The question and its options in one query (a join) rather than two.
     *
     * @return array{question: array<string, mixed>, options: array<int, array<string, mixed>>}|false
     */
    private function load(int $id): array|false
    {
        $rows = DB::table('questions')
            ->leftJoin('question_options', 'question_options.question_id', '=', 'questions.id')
            ->where('questions.id', $id)
            ->orderBy('question_options.position')
            ->orderBy('question_options.id')
            ->select('questions.*')
            ->addSelect(array_map(fn ($c) => "question_options.{$c} as option_{$c}", self::OPTION_COLUMNS))
            ->get();

        // false, not null: remember() would not keep a null and would ask the database every time.
        if ($rows->isEmpty()) {
            return false;
        }

        $question = [];
        foreach ((array) $rows->first() as $column => $value) {
            if (! str_starts_with($column, 'option_')) {
                $question[$column] = $value;
            }
        }

        $options = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            if ($row['option_id'] === null) {
                continue; // a question with no options at all
            }
            $option = [];
            foreach (self::OPTION_COLUMNS as $c) {
                $option[$c] = $row["option_{$c}"];
            }
            $options[] = $option;
        }

        return ['question' => $question, 'options' => $options];
    }

    private const OPTION_COLUMNS = ['id', 'question_id', 'body', 'is_correct', 'position', 'created_at', 'updated_at'];

    /**
     * Ids of the published questions in a category at one difficulty.
     *
     * @return array<int, int>
     */
    public function publishedIds(int $categoryId, int $difficulty): array
    {
        return $this->cache()->remember($this->key("pool:{$categoryId}:{$difficulty}"), self::POOL_TTL, fn () => Question::published()
            ->where('category_id', $categoryId)
            ->where('difficulty', $difficulty)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all());
    }

    /**
     * Forget everything cached, after any change to questions or options. An import saves hundreds of
     * rows in a row; one new version covers them all until something is read again.
     */
    public function flush(): void
    {
        $this->memo = [];
        if ($this->flushed && ! $this->readSinceFlush) {
            return;
        }

        $this->version = $this->currentVersion() + 1;
        $this->cache()->forever('question-bank:version', $this->version);
        $this->flushed = true;
        $this->readSinceFlush = false;
    }

    private function key(string $suffix): string
    {
        $this->readSinceFlush = true;
        $this->version ??= $this->currentVersion();

        return "question-bank:{$this->version}:{$suffix}";
    }

    private function currentVersion(): int
    {
        return (int) $this->cache()->get('question-bank:version', 1);
    }

    private function cache(): Repository
    {
        return Cache::store(config('game.cache_store'));
    }
}
