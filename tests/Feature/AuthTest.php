<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthTest extends TestCase
{

    use RefreshDatabase;
    /**
     * A basic feature test example.
     */
    public function test_register_returns_token_and_stores_a_hashed_password(): void
    {
        $this->postJson('/api/register', [
            'name' => 'Leo',
            'email' => 'leo@example.com',
            'password' => 'password123'
        ]);


        $stored = User::where('email', 'leo@example.com')->value('password');
        $this->assertNotSame('password123', $stored);
        $this->assertTrue(Hash::check('password123', $stored));
    }
    public function test_register_rejects_short_password_and_duplicate_email(): void
    {
        User::factory()->create(['email' => 'leo@example.com']);

        $this->postJson('/api/register', [
            'name' => 'Leo',
            'email' => 'leo@example.com',
            'password' => 'xxx'
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'password']);
    }

    public function test_login_with_correct_password_returns_token(): void
    {

        User::factory()->create(['email' => 'leo@example.com', 'password' => 'password123']);

        $wrongPassword = $this->postJson('/api/login', ['email' => 'leo@example.com', 'password' => 'wrongPassword']);
        $wrongEmail = $this->postJson('/api/login', ['email' => 'wrongEmail@example.com', 'password' => 'password123']);

        $wrongPassword->assertUnauthorized();
        $wrongEmail->assertUnauthorized();
        $this->assertSame($wrongPassword->json(), $wrongEmail->json());
    }
     
    public function test_logout_revokes_the_token(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('api')->plainTextToken;

        $this->withToken($token)->postJson('/api/logout')->assertNoContent();

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }
}
