<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\User;
use App\Services\Gateway\PaymentGateway;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Throwable;

class PaymentService
{

    public const GATEWAY_UNAVAILABLE = 'gateway_unavailable';

    public function __construct(private PaymentGateway $gateway) {}

    public function pay(User $user, int $amount, string $currency, string $paymentToken, string $idempotencyKey): Payment
    {

        if ($existing = $this->findByKey($user, $idempotencyKey)) {
            return $existing;
        }

        try {
            $payment = $user->payments()->create([
                'amount' => $amount,
                'currency' => $currency,
                'status' => PaymentStatus::Pending,
                'idempotency_key' => $idempotencyKey,
            ]);
        } catch (UniqueConstraintViolationException) {
            return $this->findByKey($user, $idempotencyKey);
        }

        try {
            $result = $this->gateway->charge($amount, $currency, $paymentToken);
        } catch (Throwable $e) {
            Log::error('Payment gateway call failed', [
                'payment_id' => $payment->id,
                'user_id' => $user->id,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            $payment->update([
                'status' => PaymentStatus::Failed,
                'failure_reason' => self::GATEWAY_UNAVAILABLE,
            ]);

            return $payment;
        }

        $payment->update([
            'status' => $result->succeeded ? PaymentStatus::Succeeded : PaymentStatus::Failed,
            'gateway_reference' => $result->reference,
            'failure_reason' => $result->failureReason,
        ]);

        return $payment;
    }


    private function findByKey(User $user, string $idempotencyKey): ?Payment
    {
        return $user->payments()->where('idempotency_key', $idempotencyKey)->first();
    }
}
