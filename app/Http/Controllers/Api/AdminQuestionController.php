<?php

namespace App\Http\Controllers\Api;

use App\Enums\QuestionStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\AdminQuestionResource;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Services\QuestionBank;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Review screen backend: look through questions, fix them, and move them
 * between draft, published (live) and retired (rejected).
 */
class AdminQuestionController extends Controller
{
    /** Counts per category and status, for the dashboard strip. */
    public function stats(): JsonResponse
    {
        $rows = Question::query()
            ->join('categories', 'categories.id', '=', 'questions.category_id')
            ->selectRaw('categories.slug as category, questions.status as status, count(*) as total')
            ->groupBy('categories.slug', 'questions.status')
            ->get();

        return response()->json(['data' => $rows]);
    }

    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::enum(QuestionStatus::class)],
            'category' => ['nullable', 'string', 'max:50'],
            'difficulty' => ['nullable', 'integer', 'between:1,3'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'between:5,100'],
        ]);

        $query = Question::query()
            ->with(['category', 'options'])
            ->where('status', $filters['status'] ?? QuestionStatus::Draft->value)
            ->orderBy('id');

        if (! empty($filters['category'])) {
            $query->whereHas('category', fn ($q) => $q->where('slug', $filters['category']));
        }
        if (! empty($filters['difficulty'])) {
            $query->where('difficulty', (int) $filters['difficulty']);
        }
        if (! empty($filters['search'])) {
            $query->where('body', 'like', '%'.$filters['search'].'%');
        }

        return AdminQuestionResource::collection($query->paginate($filters['per_page'] ?? 20));
    }

    public function update(Request $request, Question $question): AdminQuestionResource
    {
        $data = $request->validate([
            'body' => ['sometimes', 'required', 'string', 'max:1000'],
            'difficulty' => ['sometimes', 'integer', 'between:1,3'],
            'explanation' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'status' => ['sometimes', Rule::enum(QuestionStatus::class)],
            'options' => ['sometimes', 'array'],
            'options.*.id' => ['required', 'integer'],
            'options.*.body' => ['required', 'string', 'max:255'],
            'options.*.is_correct' => ['required', 'boolean'],
        ]);

        $question->load('options');

        if (array_key_exists('options', $data)) {
            $this->assertOptionsValid($question, $data['options']);
        }

        $fingerprint = null;
        if (isset($data['body'])) {
            $fingerprint = sha1(mb_strtolower(trim($data['body'])));

            $taken = Question::where('fingerprint', $fingerprint)->whereKeyNot($question->id)->exists();
            if ($taken) {
                throw ValidationException::withMessages(['body' => ['Another question already has this text.']]);
            }
        }

        DB::transaction(function () use ($question, $data, $fingerprint) {
            $fill = Arr::only($data, ['difficulty', 'explanation', 'status']);

            if ($fingerprint !== null) {
                $fill['body'] = trim($data['body']);
                $fill['fingerprint'] = $fingerprint;
            }

            $question->fill($fill)->save();

            // Options are edited in place, never recreated, so a round that is
            // being played right now keeps pointing at valid option ids.
            foreach ($data['options'] ?? [] as $option) {
                QuestionOption::where('question_id', $question->id)
                    ->whereKey($option['id'])
                    ->update([
                        'body' => trim($option['body']),
                        'is_correct' => (bool) $option['is_correct'],
                    ]);
            }
        });

        // The option rows above were changed with plain queries, which fire no model events.
        app(QuestionBank::class)->flush();

        return new AdminQuestionResource($question->fresh(['category', 'options']));
    }

    /** Approve, reject or restore many questions at once. */
    public function bulkStatus(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer'],
            'status' => ['required', Rule::enum(QuestionStatus::class)],
        ]);

        $updated = Question::whereIn('id', $data['ids'])->update(['status' => $data['status']]);
        app(QuestionBank::class)->flush();

        return response()->json(['data' => ['updated' => $updated]]);
    }

    /**
     * The edited options must be exactly the question's own options, with one
     * correct answer, all different.
     *
     * @param  array<int, array<string, mixed>>  $options
     */
    private function assertOptionsValid(Question $question, array $options): void
    {
        $incoming = collect($options);
        $existingIds = $question->options->pluck('id')->sort()->values()->all();
        $incomingIds = $incoming->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();

        if ($incomingIds !== $existingIds) {
            throw ValidationException::withMessages(['options' => ['Send every option of this question, and no others.']]);
        }

        if ($incoming->filter(fn ($o) => (bool) $o['is_correct'])->count() !== 1) {
            throw ValidationException::withMessages(['options' => ['Mark exactly one option as correct.']]);
        }

        $bodies = $incoming->map(fn ($o) => mb_strtolower(trim($o['body'])));
        if ($bodies->unique()->count() !== $bodies->count()) {
            throw ValidationException::withMessages(['options' => ['Every option must be different.']]);
        }
    }
}
