# Small Payment API

A small payment api which users can register, login, make payment or see their payment.

## Features

- Laravel Sanctum for authentication(register, login, logout).
- `POST /api/payments` charges through a `PaymentGateway` interface. There is a mock gateway.
- Idempotency via the `Idempotency-Key` header, scoped per user. Concurrent duplicates are guarded by a unique constraint.
- Payments are only visible to the user who created them.
- Rate limiting on `register` (10/min), `login` (5/min) and `POST /api/payments` (30/min).
- Runs in Docker (PHP-FPM, nginx, MariaDB).

## Tech Spec

- Docker
- PHP-FPM
- Nginx
- MariaDB

## Request walkthrough (`POST /api/payments`)

- **Request comes in:** `routes/api.php` sends it to `PaymentController::store`, behind `auth:sanctum`.
- **Validation:** `StorePaymentRequest` checks the body and requires an `Idempotency-Key` header. The amount is an integer in minor units (1230 means 12.30), so there are no decimal problems.
- **Logic and database:** `PaymentService::pay` looks for an earlier payment with the same key. If there is none, it saves the payment as `pending`, calls the gateway, then saves the final status.
- **Mock gateway:** the `payment_token` decides the result: `tok_success`, `tok_declined`, `tok_insufficient_funds`, anything else is invalid.
- **Response goes out:** `PaymentResource` shapes the JSON, and `PaymentController::statusFor` picks the HTTP status.

### Where to find each topic

- **Error handling and logging:** `PaymentService::pay` (gateway `catch`, `logOutcome`), `AssignRequestId` middleware, `bootstrap/app.php`. Passwords and payment tokens are never logged.
- **Database credentials:** `.env` (git-ignored), read by Laravel and `docker-compose.yml`.
- **Login and permissions:** `AuthController::login` (`Hash::check`), Sanctum tokens, payments always read through `$user->payments()`.
- **Endpoints and protection:** `routes/api.php`. `register` and `login` are public, everything else needs `auth:sanctum`.
- **Database access:** Eloquent with bound parameters, no raw SQL.
- **Tests and CI:** `tests/Feature`, `.github/workflows`, Dependabot.

### Known weak spots

- No DB transaction around insert and charge, on purpose: the `pending` row must be committed before the gateway call. If the process dies in between, the payment stays `pending` and that key returns 409 until it is cleaned up. A timeout job would fix this.
- A gateway timeout is recorded as `failed`, but the charge might have succeeded at the provider. A real integration should send the idempotency key to the gateway and re-check status.
- The idempotency check only compares the amount. Reusing a key with a different payment token still returns the original payment. Comparing the token too would need a token hash stored on the payment.
- Sanctum tokens never expire. If wanted we can put expiration and people should login again.
- `.env.example` has development defaults (`APP_DEBUG=true`); production must set `APP_DEBUG=false`.

### Future improvements

Not built, but this is where I would take it next. The queue could be RabbitMQ (or Kafka for events).

- **Charge in the background.** Right now the gateway is called inside the request. I would save the payment as `pending`, put a "charge this payment" job on a queue and return 202. A worker does the charge, and the client checks `GET /api/payments/{id}`.
- **Retries and stuck payments.** Gateway failures would be retried with a delay and end up in a dead-letter queue if they keep failing. A delayed job would also check old `pending` payments with the provider, which fixes the stuck `pending` problem above.
- **Provider webhooks.** The endpoint would only check the signature, queue the event and answer quickly. A worker updates the payment, and a repeated webhook does no harm.
- **Events after a payment.** When a payment succeeds or fails, publish an event (receipts, invoices, notifications, analytics). To avoid saving the status but losing the event, I would write the event to an outbox table in the same transaction and publish it from there.
- **Smaller things:** support more currencies (each has its own number of decimals) and compare a token hash for idempotency, expire Sanctum tokens, and send logs as JSON to a central place with alerts.

## Run it

```sh
cp .env.example .env      # works as-is for local Docker; the passwords in it are throwaway dev values
docker compose up -d --build
docker compose exec payment-api composer install
docker compose exec payment-api php artisan key:generate
docker compose exec payment-api php artisan migrate
```

The API is served at `http://localhost:8002`. MariaDB is exposed on host port `3308`.

Run the tests (they use the `payments_test` database in the same MariaDB container):

```sh
docker compose exec payment-api php artisan test
```

## Endpoints

All requests should send `Accept: application/json`. Every route except `register` and `login` needs `Authorization: Bearer <token>`.

| Method | Path                | Auth | Description                                   |
|--------|---------------------|------|-----------------------------------------------|
| POST   | `/api/register`     | no   | Create a user. Returns the user and a token.  |
| POST   | `/api/login`        | no   | Returns a token.                              |
| POST   | `/api/logout`       | yes  | Revokes the current token (204).              |
| POST   | `/api/payments`     | yes  | Create a payment. Requires `Idempotency-Key`. |
| GET    | `/api/payments/{id}`| yes  | Show one of your own payments.                |

### Create a payment

```sh
curl -X POST http://localhost:8002/api/payments \
  -H "Authorization: Bearer <token>" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: 550e8400-e29b-41d4-a716-446655440000" \
  -d '{"amount": 1230, "currency": "EUR", "payment_token": "tok_success"}'
```

- `amount`: integer in minor units (1230 = 12.30), from 1 to 100,000,000.
- `currency`: only `EUR` for now (case-insensitive). Adding a currency means adding it to `StorePaymentRequest::CURRENCIES`.
- `payment_token`: token from the gateway.
- `Idempotency-Key` header: required, up to 100 characters. Use a new UUID per payment and reuse it only to retry the same payment.

## Mock gateway tokens

| `payment_token`          | Result                              |
|--------------------------|-------------------------------------|
| `tok_success`            | Succeeds                            |
| `tok_declined`           | Fails with `card_declined`          |
| `tok_insufficient_funds` | Fails with `insufficient_funds`     |
| anything else            | Fails with `invalid_payment_token`  |

To use a real provider, implement `App\Services\Gateway\PaymentGateway` and change the binding in `AppServiceProvider`.

