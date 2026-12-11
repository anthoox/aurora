<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BookingEmailDelivery extends Model
{
    protected $fillable = [
        'booking_id', 'event_key', 'event_type', 'recipient_email', 'payload',
        'status', 'attempts', 'last_error', 'available_at', 'sent_at',
    ];

    protected $casts = [
        'payload' => 'array',
        'available_at' => 'datetime',
        'sent_at' => 'datetime',
    ];

    public function booking()
    {
        return $this->belongsTo(Booking::class);
    }
}
