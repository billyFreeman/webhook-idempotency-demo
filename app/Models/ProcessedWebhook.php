<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One row per webhook message we have claimed.
 *
 * The row is not a log. It is a lock: the unique index on
 * (provider, message_id) is what stops a retried delivery from doing the
 * work a second time.
 */
class ProcessedWebhook extends Model
{
    protected $fillable = [
        'provider',
        'message_id',
    ];
}
