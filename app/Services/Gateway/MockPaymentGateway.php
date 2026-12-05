<?php

namespace App\Services\Gateway;

use Illuminate\Support\Str;

/**
 * Stand-in for a real provider. The outcome is chosen by the token,
 * the same idea as Stripe's test cards.
 */
class MockPaymentGateway implements PaymentGateway
{
    public function charge(int $amount, string $currency, string $paymentToken): GatewayResult
    {
        return match ($paymentToken) {
            'tok_success' => GatewayResult::success('mock_' . Str::lower(Str::random(16))),
            'tok_declined' => GatewayResult::failure('card_declined'),
            'tok_insufficient_funds' => GatewayResult::failure('insufficient_funds'),
            default => GatewayResult::failure('invalid_payment_token'),
        };
    }
}
