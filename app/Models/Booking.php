<?php

namespace App\Models;

use App\Models\Concerns\HasPublicReference;
use Illuminate\Database\Eloquent\Model;

class Booking extends Model
{
    use HasPublicReference;

    public const AVAILABILITY_BLOCKING_STATUSES = [
        'confirmada',
    ];

    protected $fillable = [
        'customer_id',
        'interaction_id',
        'service_id',
        'source_id',
        'booking_mode',
        'availability_policy',
        'requested_date',
        'starts_at',
        'ends_at',
        'status',
        'confirmation_cycle',
        'notes',
        'customer_message',
        'custom_fields',
        'google_event_id',
        'google_synced_at',
        'participants_count',
        'language',
        'level',
    ];

    protected $casts = [
        'custom_fields' => 'array',
        'requested_date' => 'date',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'google_synced_at' => 'datetime',
        'participants_count' => 'integer',
        'confirmation_cycle' => 'integer',
    ];

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function interaction()
    {
        return $this->belongsTo(Interaction::class);
    }

    public function service()
    {
        return $this->belongsTo(Service::class);
    }

    public function source()
    {
        return $this->belongsTo(Source::class);
    }

    public function canBeEdited(): bool
    {
        if (in_array($this->status, ['realizada', 'cancelada'])) {
            return false;
        }

        if ($this->status === 'confirmada' && $this->starts_at && $this->starts_at->isPast()) {
            return false;
        }

        return true;
    }

    public function events()
    {
        return $this->hasMany(BookingEvent::class);
    }
}
