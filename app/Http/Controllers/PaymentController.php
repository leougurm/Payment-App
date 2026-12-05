<?php

namespace App\Http\Controllers;

use App\Enums\PaymentStatus;
use App\Http\Requests\StorePaymentRequest;
use App\Http\Resources\PaymentResource;
use App\Models\Payment;
use App\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentController extends Controller
{
    public function __construct(private PaymentService $paymentService) {}

    public function store(StorePaymentRequest $request): JsonResponse
    {

        $data = $request->validated();

        $payment = $this->paymentService->pay(
            $request->user(),
            $data['amount'],
            $data['currency'],
            $data['payment_token'],
            $data['idempotency_key'],
        );

        return (new PaymentResource($payment))
            ->response()
            ->setStatusCode($this->statusFor($payment));
    }

    public function show(Request $request, int $id)
    {
        return new PaymentResource($request->user()->payments()->findOrFail($id));
    }

    private function statusFor(Payment $payment): int
    {
        return match ($payment->status) {
            PaymentStatus::Succeeded => $payment->wasRecentlyCreated ? 201 : 200,
            PaymentStatus::Failed => $payment->failure_reason === PaymentService::GATEWAY_UNAVAILABLE ? 502 : 402,
            PaymentStatus::Pending => 409, // a duplicate request arrived while the first is still running
        };
    }
}
