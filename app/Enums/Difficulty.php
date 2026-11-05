<?php

namespace App\Enums;

use InvalidArgumentException;

enum Difficulty: int
{
    case Easy = 1;
    case Medium = 2;
    case Hard = 3;

    public static function fromLabel(string $label): self
    {
        return match (strtolower(trim($label))) {
            'easy', '1' => self::Easy,
            'medium', '2' => self::Medium,
            'hard', '3' => self::Hard,
            default => throw new InvalidArgumentException("Unknown difficulty [{$label}]."),
        };
    }
}
