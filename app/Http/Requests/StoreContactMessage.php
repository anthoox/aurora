<?php

namespace App\Http\Requests;

use App\Rules\CustomFields;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Validator as ValidationValidator;

class StoreContactMessage extends FormRequest
{
    public function authorize(): bool
    {
        return $this->attributes->has('contact_message_source');
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => trim($this->input('email'))]);
        }
    }

    public function rules(): array
    {
        return [
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:255'],
            'message' => ['required', 'string', 'max:5000'],
            ...CustomFields::rules(),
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
            if (Validator::make(['key' => $this->header('Idempotency-Key')], ['key' => ['required', 'string', 'uuid']])->fails()) {
                $validator->errors()->add('idempotency_key', 'Idempotency-Key debe ser un UUID valido.');
            }
        }];
    }
}
