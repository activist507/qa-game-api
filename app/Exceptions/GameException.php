<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** A rule-of-the-game error. Rendered as JSON: {"error": "<code>", "message": "..."}. */
class GameException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 422,
        public readonly array $extra = [],
    ) {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json(
            ['error' => $this->errorCode, 'message' => $this->getMessage()] + $this->extra,
            $this->status
        );
    }
}
