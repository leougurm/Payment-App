<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\User;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\WithFaker;
use RuntimeException;
use Tests\TestCase;

class PaymentTest extends TestCase
{

    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
    }

    private function pay(string $token, string $key = 'key-1', array $overrides = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->user, 'sanctum')
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/payments', array_merge([
                'amount' => 1500,
                'currency' => 'eur',
                'payment_token' => $token,
            ], $overrides));
    }

    public function test_successful_payment_returns_201_and_is_stored(): void
    {
        $this->pay('tok_success')
            ->assertCreated()
            ->assertJsonPath('data.status', 'succeeded')
            ->assertJsonPath('data.currency', 'EUR')
            ->assertJsonPath('data.amount', 1500);

        $this->assertDatabaseHas('payments', ['user_id' => $this->user->id, 'status' => 'succeeded']);
    }

    public function test_declined_card_returns_402_with_reason(): void
    {
        $this->pay('tok_declined')
            ->assertStatus(402)
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.failure_reason', 'card_declined');
    }

    public function test_insufficient_funds_returns_402(): void
    {
        $this->pay('tok_insufficient_funds')
            ->assertStatus(402)
            ->assertJsonPath('data.failure_reason', 'insufficient_funds');
    }


    public function test_validation_errors_return_422(): void
    {
        $this->pay('tok_success', 'k', ['amount' => -5, 'currency' => 'XXX'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['amount', 'currency']);
    }

    public function test_unexpected_error_returns_generic_500_without_internals(): void
    {
        config(['app.debug' => false]);
        $this->mock(PaymentService::class)
            ->shouldReceive('pay')->andThrow(new RuntimeException('SQLSTATE secret detail'));

        $response = $this->pay('tok_success')->assertStatus(500);

        $this->assertSame(['message' => 'Server Error'], $response->json());
    }

    public function test_user_can_view_own_payment_but_not_someone_elses(): void
    {
        $own = Payment::factory()->for($this->user)->create();
        $others = Payment::factory()->for(User::factory())->create();

        $this->actingAs($this->user, 'sanctum');

        $this->getJson("/api/payments/{$own->id}")->assertOk()->assertJsonPath('data.id', $own->id);
        $this->getJson("/api/payments/{$others->id}")->assertNotFound();
    }
}
