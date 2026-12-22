# webhook-idempotency-demo

Exactly-once handling of retried WhatsApp webhooks in Laravel.

A thin webhook controller, a queued job, one unique index, and one database
transaction: the same message delivered twice creates one appointment, not two.

## The problem

WhatsApp Cloud API delivers at least once, the same way Stripe, Twilio and most
other webhook senders do. If your endpoint is slow, returns a non-2xx, or the
connection drops before the provider reads the response, the provider sends the
same message again. Your handler sees the same payload twice, carrying the same
message id.

If the handler is not idempotent, the second delivery books the appointment a
second time. The customer gets two confirmations, the calendar gets two entries,
and nobody notices until the customer turns up.

## Why a prompt cannot enforce this

An AI prompt shapes what happens inside one request. It cannot see the other
delivery, because that arrives as a separate request, often on a different
worker, sometimes at the same moment.

Telling the model "check whether this message was already handled" does not fix
it either. That is a read followed by a write, and two deliveries can both read
"not handled yet" before either of them writes. The prompt is a request to a
model, not a constraint on the system, and a model is free to take a different
path on the retry than it took the first time.

Exactly-once is a property of the storage layer, not of the instructions. Only
the database sees both writes at the same instant, and only the database can
refuse one of them atomically. So the guarantee belongs in a unique index.

## The solution

A unique index on `processed_webhooks (provider, message_id)`, plus a claim and
its side effect in the same transaction.

1. The job tries to insert the claim row for the message id.
2. If that insert violates the unique index, this delivery is a duplicate. The
   exception is the duplicate signal: the transaction rolls back, nothing is
   written, and the job returns quietly.
3. If the insert succeeds, the appointment is written inside the same
   transaction, and the two commit together.

The transaction is not decoration. If you commit the claim first and write the
appointment afterwards, a crash in between loses the message for good: the
retry finds the claim, decides "already processed", and skips. Claim and effect
committing together is what makes the outcome exactly-once, instead of
at-most-once (messages lost) or at-least-once (duplicate bookings).

`insertOrIgnore()` expresses the same gate more quietly: it returns the number
of inserted rows, so `0` means duplicate and nothing is thrown. The version here
uses a plain insert and catches `UniqueConstraintViolationException`, because
that keeps other insert failures visible; `insertOrIgnore` ignores every
constraint violation, including the ones you would want to hear about. Either
way, keep the claim and the side effect in one transaction.

Under real concurrency the database does the arbitration: two workers handling
the same message at the same time, one wins the insert, the other waits on the
index and then gets the violation.

## Code map

| Path | What it does |
| --- | --- |
| `database/migrations/2026_01_05_000000_create_processed_webhooks_table.php` | The `processed_webhooks` table, with the unique index on `(provider, message_id)` |
| `database/migrations/2026_01_05_000001_create_appointments_table.php` | Illustrative `appointments` table, the side effect being protected |
| `app/Models/ProcessedWebhook.php` | The claim row as a model |
| `app/Models/Appointment.php` | Illustrative booking model |
| `app/Http/Controllers/WhatsAppWebhookController.php` | Validates the payload, dispatches one job per message, answers `200` fast |
| `app/Jobs/ProcessIncomingMessage.php` | Claims the message id and writes the appointment in one transaction |
| `tests/Feature/WebhookIdempotencyTest.php` | Posts the same payload twice, asserts exactly one appointment |

The controller stays thin on purpose: validating and queueing are request work,
while the idempotency decision needs a database transaction and belongs in the
job.

## How to run it

This repository holds the relevant files, not a full application skeleton. Drop
them into a fresh Laravel 11+ app at the same paths:

```bash
composer create-project laravel/laravel whatsapp-webhook-demo
cd whatsapp-webhook-demo
```

Copy the files from this repository into the matching paths, then register the
route:

```php
// routes/web.php
use App\Http\Controllers\WhatsAppWebhookController;

Route::post('/webhooks/whatsapp', WhatsAppWebhookController::class);
```

Run the migration and the test:

```bash
php artisan migrate
php artisan test --filter=WebhookIdempotencyTest
```

`phpunit.xml` sets `QUEUE_CONNECTION=sync` by default, so the dispatched job
runs inline and the two POSTs in the test exercise the controller, the job, the
transaction and the unique index exactly as production does.

## Notes and limits

- Signature verification (`X-Hub-Signature-256`) belongs in middleware and is
  left out here so the idempotency path stays readable. Do not ship the endpoint
  without it.
- `processed_webhooks` grows forever. Prune rows older than the provider's retry
  window (WhatsApp retries for a limited period, so a few weeks is plenty).
- Key the claim on an id the provider keeps stable across retries. A message id
  is the natural choice; a timestamp or a hash of the body is not.
- Outbound replies deserve the same treatment: send the confirmation from the
  delivery that won the claim, or key the send on the appointment, so a retry
  cannot send the customer two confirmations.

## Scope

This is a reference implementation of the pattern, extracted from a real
WhatsApp + AI agent integration. It is not that client codebase: no client code,
keys, or personal data appear here, and the models and names are generic.
