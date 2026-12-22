<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('processed_webhooks', function (Blueprint $table) {
            $table->id();
            $table->string('provider');    // the sender of the webhook, e.g. "whatsapp"
            $table->string('message_id');  // the provider's own id for the message
            $table->timestamps();

            // The guarantee lives here. The database itself refuses a second
            // row for the same (provider, message_id), whatever the number of
            // deliveries, workers or retries. Nothing in application code can
            // make this check wrong under concurrency.
            $table->unique(['provider', 'message_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('processed_webhooks');
    }
};
