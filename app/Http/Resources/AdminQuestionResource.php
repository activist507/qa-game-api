<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A question as admins see it, correct answer included.
 * Never used on player-facing routes.
 *
 * @mixin \App\Models\Question
 */
class AdminQuestionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'body' => $this->body,
            'difficulty' => $this->difficulty->value,
            'explanation' => $this->explanation,
            'source' => $this->source->value,
            'status' => $this->status->value,
            'category' => [
                'slug' => $this->category->slug,
                'name' => $this->category->name,
            ],
            'options' => $this->options->map(fn ($o) => [
                'id' => $o->id,
                'body' => $o->body,
                'is_correct' => (bool) $o->is_correct,
                'position' => (int) $o->position,
            ])->values(),
        ];
    }
}
