<?php

namespace App\Services\Gateway;

use App\Services\Gateway\GatewayResult;

interface PaymentGateway
{
    public function charge(int $amount, string $currency, string $paymentToken): GatewayResult;
}
