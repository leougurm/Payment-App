<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Exceptions\IdempotencyKeyReusedException;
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
            $this->assertSameAmount($existing, $amount);
            $this->logOutcome('Payment replayed for existing idempotency key', $existing);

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
            // A concurrent request with the same key inserted first.
            $existing = $this->findByKey($user, $idempotencyKey);
            $this->assertSameAmount($existing, $amount);
            $this->logOutcome('Payment replayed after concurrent insert', $existing);

            return $existing;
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

            $this->logOutcome('Payment finished', $payment);

            return $payment;
        }

        $payment->update([
            'status' => $result->succeeded ? PaymentStatus::Succeeded : PaymentStatus::Failed,
            'gateway_reference' => $result->reference,
            'failure_reason' => $result->failureReason,
        ]);

        $this->logOutcome('Payment finished', $payment);

        return $payment;
    }

    /**
     * One structured line per payment outcome, so monitoring can count and alert on them.
     * Only ids, amounts and statuses are logged: never the payment token or card data.
     */
    private function logOutcome(string $message, Payment $payment): void
    {
        Log::info($message, [
            'payment_id' => $payment->id,
            'user_id' => $payment->user_id,
            'status' => $payment->status->value,
            'failure_reason' => $payment->failure_reason,
            'amount' => $payment->amount,
            'currency' => $payment->currency,
            'idempotency_key' => $payment->idempotency_key,
        ]);
    }


    /**
     * A replay must be the same payment. We compare the amount with the row stored under
     * this key. Currency and payment token are not compared (known limitation, see README).
     */
    private function assertSameAmount(Payment $existing, int $amount): void
    {
        if ($existing->amount !== $amount) {
            Log::warning('Idempotency key reused with a different request', [
                'payment_id' => $existing->id,
                'user_id' => $existing->user_id,
                'idempotency_key' => $existing->idempotency_key,
            ]);

            throw new IdempotencyKeyReusedException();
        }
    }

    private function findByKey(User $user, string $idempotencyKey): ?Payment
    {
        return $user->payments()->where('idempotency_key', $idempotencyKey)->first();
    }
}
