<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\ProcessedWebhook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Run with: php artisan test --filter=WebhookIdempotencyTest
 *
 * QUEUE_CONNECTION=sync in phpunit.xml makes the dispatched job run inline,
 * so a POST here exercises the controller, the job, the transaction and the
 * unique index exactly as production does.
 */
class WebhookIdempotencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_same_delivery_twice_creates_exactly_one_appointment(): void
    {
        $payload = $this->messagePayload('wamid.TEST-0001');

        // First delivery: normal path.
        $this->postJson('/webhooks/whatsapp', $payload)
            ->assertOk()
            ->assertJson(['status' => 'accepted']);

        // Second delivery of the identical message, as the provider retries it.
        $this->postJson('/webhooks/whatsapp', $payload)
            ->assertOk()
            ->assertJson(['status' => 'accepted']);

        // The retry was acknowledged and ignored: one booking, one claim.
        $this->assertSame(1, Appointment::query()->count());
        $this->assertSame(1, ProcessedWebhook::query()->count());
    }

    public function test_a_different_message_is_still_processed(): void
    {
        $this->postJson('/webhooks/whatsapp', $this->messagePayload('wamid.TEST-0001'))
            ->assertOk();
        $this->postJson('/webhooks/whatsapp', $this->messagePayload('wamid.TEST-0002'))
            ->assertOk();

        // Idempotency must not turn into "ignore everything after the first".
        $this->assertSame(2, Appointment::query()->count());
        $this->assertSame(2, ProcessedWebhook::query()->count());
    }

    /**
     * A minimal WhatsApp Cloud API text-message payload.
     */
    private function messagePayload(string $messageId): array
    {
        return [
            'object' => 'whatsapp_business_account',
            'entry' => [
                [
                    'id' => '000000000000000',
                    'changes' => [
                        [
                            'field' => 'messages',
                            'value' => [
                                'messaging_product' => 'whatsapp',
                                'messages' => [
                                    [
                                        'id' => $messageId,
                                        'from' => '15550001111',
                                        'timestamp' => '1767225600',
                                        'type' => 'text',
                                        'text' => [
                                            'body' => 'Hi, can I book a table for two on Friday?',
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }
}
