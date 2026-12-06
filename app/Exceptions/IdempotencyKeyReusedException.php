<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;

/** The same Idempotency-Key was sent again with a different amount, currency or payment token. */
class IdempotencyKeyReusedException extends Exception
{
    public function render(): JsonResponse
    {
        return response()->json([
            'message' => 'This Idempotency-Key was already used with a different request. Use a new key for a new payment.',
        ], 422);
    }
}
