<?php

namespace App\Models;

use App\Services\QuestionBank;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QuestionOption extends Model
{
    protected $fillable = ['question_id', 'body', 'is_correct', 'position'];

    /** Played rounds read questions through a cache: any change empties it. */
    protected static function booted(): void
    {
        $flush = fn () => app(QuestionBank::class)->flush();
        static::saved($flush);
        static::deleted($flush);
    }

    protected function casts(): array
    {
        return ['is_correct' => 'boolean'];
    }

    public function question(): BelongsTo
    {
        return $this->belongsTo(Question::class);
    }
}
