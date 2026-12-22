<?php

namespace App\Jobs;

use App\Models\Appointment;
use App\Models\ProcessedWebhook;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Handles one inbound WhatsApp message, at most once.
 *
 * The unique index on processed_webhooks (provider, message_id) is the
 * claim. Inserting the claim and writing the appointment happen in the same
 * transaction, so the two either both commit or neither does:
 *
 *   - duplicate delivery  -> the claim insert violates the unique index,
 *                            the transaction rolls back, nothing is written.
 *   - crash mid-work      -> the transaction rolls back, the claim is gone,
 *                            so the provider's retry is free to process it.
 *
 * That combination is what makes the effect exactly-once instead of
 * at-most-once (message lost) or at-least-once (two appointments).
 */
class ProcessIncomingMessage implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $provider,
        public string $messageId,
        public string $sender,
        public string $text,
    ) {}

    public function handle(): void
    {
        try {
            DB::transaction(function (): void {
                // 1. Claim the message id. On a retried delivery this throws.
                ProcessedWebhook::query()->create([
                    'provider' => $this->provider,
                    'message_id' => $this->messageId,
                ]);

                // 2. Only the delivery that won the claim reaches this line.
                Appointment::query()->create([
                    'customer_phone' => $this->sender,
                    'notes' => $this->text,
                ]);
            });
        } catch (UniqueConstraintViolationException $e) {
            // The duplicate signal. The transaction has already rolled back,
            // so the claim is not left behind and no appointment was created.
            //
            // If you have other unique constraints inside this transaction,
            // check $e->errorInfo / the constraint name here and rethrow the
            // ones that are not the processed_webhooks claim.
            return;
        }
    }
}
