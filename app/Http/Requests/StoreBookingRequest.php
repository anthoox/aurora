<?php

namespace App\Http\Requests;

use App\Rules\InteractionOriginalData;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator as ValidationValidator;

class StoreBookingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->attributes->has('booking_request_source');
    }

    protected function prepareForValidation(): void
    {
        // Only trim the email boundary; preserve its case and all other original values.
        if (is_string($this->input('email'))) {
            $this->merge(['email' => trim($this->input('email'))]);
        }
    }

    public function rules(): array
    {
        $original = InteractionOriginalData::rules();

        return [
            'first_name' => ['required', ...$original['submitted_first_name']],
            'last_name' => $original['submitted_last_name'],
            'email' => ['required', ...$original['submitted_email']],
            'phone' => $original['submitted_phone'],
            'service_id' => ['required', 'integer', 'min:1', function ($attribute, $value, $fail): void {
                if (! is_int($value)) {
                    $fail('service_id debe ser un entero JSON.');
                }
            }],
            'booking_mode' => ['required', 'string', Rule::in(['request_only', 'date_only', 'time_slots'])],
            'requested_date' => ['nullable', 'required_unless:booking_mode,request_only', 'date_format:Y-m-d'],
            'requested_time' => ['nullable', 'required_if:booking_mode,time_slots', 'date_format:H:i'],
            'message' => ['nullable', 'string', 'max:5000'],
            'custom_fields' => $original['custom_fields'],
        ];
    }

    public function after(): array
    {
        return [function (ValidationValidator $validator): void {
            if (! in_array($this->header('X-Aurora-Response-Version'), [null, '1', '2'], true)) {
                $validator->errors()->add('response_version', 'X-Aurora-Response-Version debe ser 1 o 2.');
            }
            foreach (array_diff(array_keys($this->all()), array_keys($this->rules())) as $field) {
                $validator->errors()->add($field, 'Campo no admitido.');
            }
            if ($this->query->count() > 0) {
                $validator->errors()->add('query', 'No se admiten parametros de consulta.');
            }
            foreach (['requested_date', 'requested_time'] as $field) {
                $forbidden = $this->input('booking_mode') === 'request_only'
                    || ($field === 'requested_time' && $this->input('booking_mode') === 'date_only');
                if ($forbidden && $this->input($field) !== null) {
                    $validator->errors()->add($field, 'No corresponde a esta modalidad.');
                }
            }
            if (Validator::make(['key' => $this->header('Idempotency-Key')], ['key' => ['required', 'string', 'uuid']])->fails()) {
                $validator->errors()->add('idempotency_key', 'Idempotency-Key debe ser un UUID valido.');
            }
        }];
    }
}
