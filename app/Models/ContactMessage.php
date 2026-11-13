<?php

namespace App\Models;

use App\Models\Concerns\HasPublicReference;
use App\Observers\ContactMessageObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

#[ObservedBy(ContactMessageObserver::class)]
class ContactMessage extends Model
{
    use HasPublicReference;

    protected $fillable = [
        'customer_id',
        'interaction_id',
        'source_id',
        'first_name',
        'last_name',
        'email',
        'phone',
        'message',
        'custom_fields',
        'status',
        'responded_at',
        'converted_at',
    ];

    protected $casts = [
        'custom_fields' => 'array',
        'responded_at' => 'datetime',
        'converted_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $contact): void {
            if (! $contact->exists) {
                return; // Historical converted records may legitimately lack a result link.
            }
            $wasConverted = $contact->getOriginal('interaction_id') !== null
                || $contact->getOriginal('converted_at') !== null
                || $contact->getOriginal('status') === 'convertido';
            if ($wasConverted && $contact->isDirty(['status', 'interaction_id', 'converted_at'])) {
                throw ValidationException::withMessages(['status' => 'Una conversion registrada no puede alterarse.']);
            }
            if ($contact->isDirty(['status', 'interaction_id', 'converted_at']) && $contact->isConverted()
                && (! $contact->interaction_id || ! $contact->converted_at || $contact->status !== 'convertido')) {
                throw ValidationException::withMessages(['status' => 'Utiliza la accion de conversion para registrar el resultado.']);
            }
        });
    }

    public function isConverted(): bool
    {
        return $this->interaction_id !== null || $this->converted_at !== null || $this->status === 'convertido';
    }

    public function interaction()
    {
        return $this->belongsTo(Interaction::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function source()
    {
        return $this->belongsTo(Source::class);
    }

    public function events()
    {
        return $this->hasMany(ContactMessageEvent::class);
    }
}
