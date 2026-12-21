<?php

namespace App\Models;

use App\Services\QuestionBank;
use App\Enums\Difficulty;
use App\Enums\QuestionSource;
use App\Enums\QuestionStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Question extends Model
{
    protected $fillable = [
        'category_id',
        'body',
        'difficulty',
        'explanation',
        'source',
        'status',
        'fingerprint',
    ];

    /** Played rounds read questions through a cache: any change empties it. */
    protected static function booted(): void
    {
        $flush = fn () => app(QuestionBank::class)->flush();
        static::saved($flush);
        static::deleted($flush);
    }

    protected function casts(): array
    {
        return [
            'difficulty' => Difficulty::class,
            'source' => QuestionSource::class,
            'status' => QuestionStatus::class,
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function options(): HasMany
    {
        return $this->hasMany(QuestionOption::class)->orderBy('position');
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', QuestionStatus::Published->value);
    }
}
