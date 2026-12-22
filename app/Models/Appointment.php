<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Illustrative booking record. Replace with your own domain model.
 */
class Appointment extends Model
{
    protected $fillable = [
        'customer_phone',
        'notes',
    ];
}
