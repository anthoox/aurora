<?php

namespace App\Models;

use App\Models\Concerns\HasPublicReference;
use App\Rules\CustomFields;
use App\Rules\InteractionOriginalData;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Validator;

class Interaction extends Model
{
    use HasPublicReference;

    protected $fillable = [
        'customer_id',
        'source_id',
        'service_id',
        'status',
        'origin_type',
        'message',
        'notes',
        'booking_mode',
        'requested_date',
        'requested_time',
        'submitted_first_name',
        'submitted_last_name',
        'submitted_email',
        'submitted_phone',
        'custom_fields',
    ];

    protected $casts = [
        'requested_date' => 'date',
        'custom_fields' => 'array',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $interaction): void {
            // Validate only changed originals so legacy data cannot block status/notes edits.
            $rules = array_intersect_key(InteractionOriginalData::rules(), $interaction->getDirty());
            if ($rules === []) {
                return;
            }
            $data = array_intersect_key($interaction->getAttributes(), $rules);
            if (array_key_exists('custom_fields', $rules)) {
                $data['custom_fields'] = $interaction->custom_fields;
            }
            Validator::make($data, $rules)->validate();
        });
    }

    public function hasSubmittedIdentity(): bool
    {
        foreach (['first_name', 'last_name', 'email', 'phone'] as $field) {
            if ($this->{'submitted_'.$field} !== null) {
                return true;
            }
        }

        return false;
    }

    public function submittedIdentityDifferences(): array
    {
        if (! $this->hasSubmittedIdentity() || ! $this->customer) {
            return [];
        }
        $differences = [];
        foreach (['first_name' => 'Nombre', 'last_name' => 'Apellidos', 'email' => 'Email', 'phone' => 'Teléfono'] as $field => $label) {
            if ($this->{'submitted_'.$field} !== $this->customer->{$field}) {
                $differences[] = $label;
            }
        }

        return $differences;
    }

    public function originalCustomFieldsForDisplay(): array
    {
        $fields = $this->custom_fields;
        if (! is_array($fields) || ! array_is_list($fields)
            || Validator::make(['custom_fields' => $fields], CustomFields::rules())->fails()) {
            return [];
        }

        return $fields;
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function source()
    {
        return $this->belongsTo(Source::class);
    }

    public function service()
    {
        return $this->belongsTo(Service::class);
    }

    public function bookings()
    {
        return $this->hasMany(Booking::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(InteractionEvent::class);
    }

    public function getCatalogPriceAttribute(): ?float
    {
        if (! $this->source_id || ! $this->service_id) {
            return null;
        }

        $service = $this->source
            ?->services()
            ->where('services.id', $this->service_id)
            ->first();

        return $service?->pivot?->price !== null
            ? (float) $service->pivot->price
            : null;
    }

    public function getCatalogDescriptionAttribute(): ?string
    {
        if (! $this->source_id || ! $this->service_id) {
            return null;
        }

        $service = $this->source
            ?->services()
            ->where('services.id', $this->service_id)
            ->first();

        return $service?->pivot?->description;
    }

    public function canBeEdited(): bool
    {
        return $this->status !== 'vendido';
    }
}
