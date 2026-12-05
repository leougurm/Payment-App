<?php

namespace App\Services\Gateway;

/** What the gateway told us about one charge attempt. */
final readonly class GatewayResult
{
    private function __construct(
        public bool $succeeded,
        public ?string $reference,
        public ?string $failureReason,
    ) {}

    public static function success(string $reference): self
    {
        return new self(true, $reference, null);
    }

    public static function failure(string $reason): self
    {
        return new self(false, null, $reason);
    }
}
