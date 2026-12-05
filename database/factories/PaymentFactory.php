<?php

namespace Database\Factories;

use App\Enums\PaymentStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<\App\Models\Payment> */
class PaymentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'amount' => fake()->numberBetween(100, 10000),
            'currency' => 'EUR',
            'status' => PaymentStatus::Succeeded,
            'gateway_reference' => 'mock_'.Str::lower(Str::random(16)),
            'idempotency_key' => (string) Str::uuid(),
        ];
    }
}
