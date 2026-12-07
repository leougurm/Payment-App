<?php

namespace Tests\Feature;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\User;
use App\Services\Gateway\GatewayResult;
use App\Services\Gateway\PaymentGateway;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\WithFaker;
use Illuminate\Support\Facades\Log;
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

    public function test_only_eur_is_accepted(): void
    {
        $this->pay('tok_success', 'k-usd', ['currency' => 'USD'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['currency']);

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_unexpected_error_returns_generic_500_without_internals(): void
    {
        config(['app.debug' => false]);
        $this->mock(PaymentService::class)
            ->shouldReceive('pay')->andThrow(new RuntimeException('SQLSTATE secret detail'));

        $response = $this->pay('tok_success')->assertStatus(500);

        $this->assertSame(['message' => 'Server Error'], $response->json());
    }

    public function test_same_idempotency_key_returns_original_payment_and_charges_once(): void
    {
        $this->mock(PaymentGateway::class)
            ->shouldReceive('charge')->once()->andReturn(GatewayResult::success('ref_1'));

        $first = $this->pay('tok_success', 'same-key')->assertCreated();
        $second = $this->pay('tok_success', 'same-key')->assertOk();

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_reusing_a_key_with_a_different_amount_returns_422_and_does_not_charge(): void
    {
        $this->mock(PaymentGateway::class)
            ->shouldReceive('charge')->once()->andReturn(GatewayResult::success('ref_1'));

        $this->pay('tok_success', 'reused-key', ['amount' => 1500])->assertCreated();

        $this->pay('tok_success', 'reused-key', ['amount' => 9999])
            ->assertUnprocessable()
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'different request'));

        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseHas('payments', ['idempotency_key' => 'reused-key', 'amount' => 1500]);
    }

    public function test_same_key_from_different_users_creates_separate_payments(): void
    {
        $this->pay('tok_success', 'shared-key')->assertCreated();
        $this->pay('tok_success', 'shared-key', as: User::factory()->create())->assertCreated();

        $this->assertDatabaseCount('payments', 2);
    }

    public function test_gateway_outage_returns_502_and_marks_payment_failed(): void
    {
        $this->mock(PaymentGateway::class)
            ->shouldReceive('charge')->andThrow(new RuntimeException('timeout'));

        $this->pay('tok_success')
            ->assertStatus(502)
            ->assertJsonPath('data.failure_reason', PaymentService::GATEWAY_UNAVAILABLE);

        $this->assertDatabaseHas('payments', ['status' => 'failed']);
    }

    public function test_duplicate_request_while_first_is_pending_returns_409(): void
    {
        Payment::factory()->for($this->user)->create([
            'status' => PaymentStatus::Pending,
            'amount' => 1500,
            'idempotency_key' => 'in-flight',
        ]);

        $this->pay('tok_success', 'in-flight')->assertStatus(409);
    }

    public function test_missing_idempotency_key_returns_422(): void
    {
        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/payments', ['amount' => 100, 'currency' => 'EUR', 'payment_token' => 'tok_success'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['idempotency_key']);
    }

    public function test_payments_are_rate_limited_to_30_per_minute(): void
    {
        for ($i = 1; $i <= 30; $i++) {
            $this->pay('tok_success', "rate-{$i}")->assertCreated();
        }

        $this->pay('tok_success', 'rate-31')->assertStatus(429);
    }

    public function test_payments_require_authentication(): void
    {
        $this->postJson('/api/payments', [])->assertUnauthorized();
    }

    public function test_payment_outcome_is_logged_without_the_payment_token(): void
    {
        Log::spy();

        $this->pay('tok_declined', 'log-key')->assertStatus(402);

        Log::shouldHaveReceived('info')->withArgs(function (string $message, array $context) {
            return $message === 'Payment finished'
                && $context['status'] === 'failed'
                && $context['failure_reason'] === 'card_declined'
                && $context['idempotency_key'] === 'log-key'
                && ! in_array('tok_declined', $context, true)
                && ! array_key_exists('payment_token', $context);
        })->once();
    }

    public function test_response_carries_a_request_id(): void
    {
        $this->pay('tok_success')->assertHeader('X-Request-Id');
    }

    public function test_valid_incoming_request_id_is_echoed_back(): void
    {
        $this->withHeader('X-Request-Id', 'frontend-abc-123')
            ->pay('tok_success', 'k-echo')
            ->assertHeader('X-Request-Id', 'frontend-abc-123');
    }

    public function test_unsafe_incoming_request_id_is_replaced(): void
    {
        $response = $this->withHeader('X-Request-Id', "bad id\nfake log line")
            ->pay('tok_success', 'k-unsafe');

        $this->assertNotSame("bad id\nfake log line", $response->headers->get('X-Request-Id'));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9._-]{1,64}$/', $response->headers->get('X-Request-Id'));
    }

    public function test_user_can_view_own_payment_but_not_someone_elses(): void
    {
        $own = Payment::factory()->for($this->user)->create();
        $others = Payment::factory()->for(User::factory())->create();

        $this->actingAs($this->user, 'sanctum');

        $this->getJson("/api/payments/{$own->id}")->assertOk()->assertJsonPath('data.id', $own->id);
        $this->getJson("/api/payments/{$others->id}")
            ->assertNotFound()
            ->assertExactJson(['message' => 'Resource not found.']);
    }
}
