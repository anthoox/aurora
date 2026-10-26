<?php

namespace App\Rules;

use Illuminate\Validation\Rule;

class InteractionOriginalData
{
    /** Optional original data, also reusable by the future request endpoint. */
    public static function rules(): array
    {
        return [
            'booking_mode' => ['nullable', 'string', Rule::in(['request_only', 'date_only', 'time_slots'])],
            // Eloquent serializes date casts with midnight; both represent the same date.
            'requested_date' => ['nullable', 'date_format:Y-m-d,Y-m-d H:i:s'],
            'requested_time' => ['nullable', 'date_format:H:i,H:i:s'],
            'submitted_first_name' => ['nullable', 'string', 'max:255'],
            'submitted_last_name' => ['nullable', 'string', 'max:255'],
            'submitted_email' => ['nullable', 'string', 'email', 'max:255'],
            'submitted_phone' => ['nullable', 'string', 'max:255'],
            ...CustomFields::rules(),
        ];
    }
}
