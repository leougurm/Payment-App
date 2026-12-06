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

- **Error handling:** the risky part is the gateway call in `PaymentService::pay`. If it throws, I catch it, mark the payment `failed` and return a 502, so the user gets a clear answer instead of a crash. Anything unexpected becomes a plain "Server Error" 500 with no internals. `bootstrap/app.php` makes sure API errors are always JSON and never a redirect. `PaymentTest` has a test for the 500 case.
- **Error logging:** logs go to `storage/logs/laravel.log`. `AssignRequestId` (`app/Http/Middleware`) gives every API request an id, adds it to every log line and returns it in the `X-Request-Id` header, so one customer request can be traced. `PaymentService::logOutcome` writes one line per payment outcome (payment id, user id, status, failure reason, amount, currency, idempotency key), and gateway failures log at error level with the exception class. `AuthController::login` logs failed logins with a hash of the email plus the IP. I deliberately keep passwords, payment tokens and card data out of the logs.
- **Idempotency:** a replay returns the original payment. If the stored payment for that key has a different amount than the new request, the API returns 422 (`IdempotencyKeyReusedException`) instead of silently returning the old payment. The check is in `PaymentService::assertSameAmount`.
- **Database credentials:** they live in `.env`, which is git-ignored. Laravel's config and `docker-compose.yml` both read from it. `.env.example` only has throwaway local values.
- **Password check:** `Hash::check` in `AuthController::login` compares the password. The hashing itself happens on write through the `hashed` cast in `app/Models/User.php`, so no controller ever hashes by hand.
- **Who the user is:** every protected request carries a Sanctum bearer token, and `$request->user()` gives me the owner. Payments are always read through `$user->payments()`, so a user can never see someone else's.
- **Endpoints and protection:** all routes are in `routes/api.php`. `register` and `login` are public but rate limited. Everything else sits behind `auth:sanctum`.
- **Database access:** I use Eloquent, which binds parameters for me. There is no raw SQL and no string-built queries.
- **Tests:** `tests/Feature/AuthTest.php` and `tests/Feature/PaymentTest.php`. Between them they cover login, logout, validation, idempotent retries and the failure paths.
- **Dependencies and CI:** `.github/dependabot.yml` keeps dependencies updated, and the workflow in `.github/workflows` runs the checks.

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

Run the tests (they use in-memory SQLite):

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

