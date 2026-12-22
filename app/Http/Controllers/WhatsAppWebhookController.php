<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessIncomingMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Thin by design: validate the payload, hand each message to the queue,
 * answer 2xx fast. All idempotency logic lives in the job, where it can run
 * inside a transaction against the database.
 */
class WhatsAppWebhookController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $payload = $request->validate([
            'entry' => ['required', 'array'],
            'entry.*.changes' => ['required', 'array'],
            'entry.*.changes.*.value.messages' => ['required', 'array'],
            'entry.*.changes.*.value.messages.*.id' => ['required', 'string'],
            'entry.*.changes.*.value.messages.*.from' => ['required', 'string'],
            'entry.*.changes.*.value.messages.*.text.body' => ['required', 'string'],
        ]);

        foreach ($payload['entry'] as $entry) {
            foreach ($entry['changes'] as $change) {
                foreach ($change['value']['messages'] as $message) {
                    ProcessIncomingMessage::dispatch(
                        provider: 'whatsapp',
                        messageId: $message['id'],
                        sender: $message['from'],
                        text: $message['text']['body'],
                    );
                }
            }
        }

        // Anything other than a 2xx makes WhatsApp retry the delivery, which
        // is exactly why the handler has to tolerate the same message twice.
        return response()->json(['status' => 'accepted']);
    }
}
