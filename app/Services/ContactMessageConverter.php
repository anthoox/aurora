<?php

namespace App\Services;

use App\Models\ContactMessage;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Service;
use App\Models\Source;
use App\Models\User;
use App\Rules\InteractionOriginalData;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ContactMessageConverter
{
    public function convert(ContactMessage $contact, array $data, ?User $actor = null): Interaction
    {
        $this->gate($actor)->authorize('convertToInteraction', $contact);
        $this->fields($data, ['service_id', 'resolved_source_id']);
        $data = Validator::make($data, [
            'service_id' => ['required', 'integer', 'min:1'],
            'resolved_source_id' => ['nullable', 'integer', 'min:1'],
        ])->validate();

        return DB::transaction(function () use ($contact, $data, $actor): Interaction {
            // Keep service -> source order compatible with D2 and the booking scheduler.
            Service::query()->whereKey($data['service_id'])->lockForUpdate()->first();
            $locked = ContactMessage::query()->whereKey($contact->getKey())->lockForUpdate()->firstOrFail();
            $this->gate($actor)->authorize('convertToInteraction', $locked);
            if ($locked->isConverted()) {
                throw ValidationException::withMessages(['conversion' => 'Este contacto ya tiene una conversion registrada o historica.']);
            }
            Validator::make(['status' => $locked->status], ['status' => ['required', Rule::in(['nuevo', 'respondido', 'archivado'])]])->validate();
            if ($locked->source_id && isset($data['resolved_source_id'])) {
                throw ValidationException::withMessages(['resolved_source_id' => 'No se puede sustituir el origen del contacto.']);
            }
            $sourceId = $locked->source_id ?? ($data['resolved_source_id'] ?? null);
            if (! $sourceId) {
                throw ValidationException::withMessages(['resolved_source_id' => 'Selecciona expresamente una fuente para resolver el origen historico.']);
            }
            $source = Source::query()->whereKey($sourceId)->where('is_active', true)->lockForUpdate()->first();
            $service = $source?->services()->whereKey($data['service_id'])->wherePivot('is_active', true)->lockForUpdate()->first();
            if (! $source || ! $service) {
                throw ValidationException::withMessages(['service_id' => 'Selecciona un servicio activo para una fuente activa del contacto.']);
            }
            $originals = $this->originals($locked);
            $customer = $this->customer($locked, $actor);
            $interaction = Interaction::create([
                'customer_id' => $customer->id, 'source_id' => $source->id, 'service_id' => $service->id,
                'status' => 'nuevo', 'origin_type' => 'contact', ...$originals,
            ]);
            $this->gate($actor)->authorize('convertToInteraction', $locked);
            $oldStatus = $locked->status;
            $oldCustomerId = $locked->customer_id;
            $locked->update([
                'customer_id' => $customer->id, 'interaction_id' => $interaction->id,
                'status' => 'convertido', 'converted_at' => now(),
            ]);
            $locked->events()->create([
                'user_id' => $actor->id, 'type' => 'converted', 'description' => 'Contacto convertido manualmente en interaccion.',
                'old_value' => $oldStatus, 'new_value' => 'convertido',
                'metadata' => ['interaction_id' => $interaction->id, 'source_id' => $source->id,
                    'customer_id' => $customer->id, 'previous_customer_id' => $oldCustomerId,
                    'resolved_missing_source' => $locked->source_id === null],
            ]);

            return $interaction;
        }, 3);
    }

    public function updateStatus(ContactMessage $contact, array $data, ?User $actor = null): ContactMessage
    {
        $this->gate($actor)->authorize('update', $contact);
        $this->fields($data, ['status']);
        $validated = Validator::make($data, ['status' => ['required', Rule::in(['nuevo', 'respondido', 'archivado'])]])->validate();

        return DB::transaction(function () use ($contact, $validated, $actor): ContactMessage {
            $locked = ContactMessage::query()->whereKey($contact->id)->lockForUpdate()->firstOrFail();
            $this->gate($actor)->authorize('update', $locked);
            $locked->update($validated + ($validated['status'] === 'respondido' && ! $locked->responded_at ? ['responded_at' => now()] : []));

            return $locked;
        }, 3);
    }

    public function deleteUnconverted(ContactMessage $contact, ?User $actor = null): bool
    {
        $this->gate($actor)->authorize('delete', $contact);

        return DB::transaction(function () use ($contact, $actor): bool {
            $locked = ContactMessage::query()->whereKey($contact->id)->lockForUpdate()->firstOrFail();
            $this->gate($actor)->authorize('delete', $locked);

            return (bool) $locked->delete();
        }, 3);
    }

    private function originals(ContactMessage $contact): array
    {
        $raw = $contact->getRawOriginal('custom_fields');
        if ($raw !== null) {
            try {
                $decoded = json_decode($raw, false, flags: JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw ValidationException::withMessages(['custom_fields' => 'Los campos originales requieren revision; JSON invalido.']);
            }
            if ($decoded !== null && ! is_array($decoded)) {
                throw ValidationException::withMessages(['custom_fields' => 'Los campos originales deben ser una lista.']);
            }
        }
        $data = [
            'submitted_first_name' => $contact->first_name, 'submitted_last_name' => $contact->last_name,
            'submitted_email' => $contact->email, 'submitted_phone' => $contact->phone,
            'message' => $contact->message, 'custom_fields' => $contact->custom_fields,
        ];
        $rules = InteractionOriginalData::rules();
        $rules['submitted_first_name'][] = 'required';
        $rules['submitted_email'][] = 'required';
        $rules['message'] = ['nullable', 'string']; // Preserve historical messages, without a new length restriction.

        return Validator::make($data, $rules)->validate();
    }

    private function customer(ContactMessage $contact, User $actor): Customer
    {
        $email = mb_strtolower(trim($contact->email), 'UTF-8');
        $hash = hash('sha256', $email);
        // Share D2's mutex without changing its endpoint or receiver.
        DB::table('integration_customer_email_locks')->insertOrIgnore(['email_hash' => $hash]);
        DB::table('integration_customer_email_locks')->where('email_hash', $hash)->lockForUpdate()->first();
        $matches = fn () => Customer::query()->whereRaw('LOWER(TRIM(email)) = ?', [$email])->lockForUpdate()->get();
        $customers = $matches();
        if ($customers->count() > 1) {
            throw ValidationException::withMessages(['email' => 'La identidad historica requiere revision antes de convertir.']);
        }
        if ($customers->count() === 1) {
            return $customers->first();
        }
        try {
            return app(CustomerManager::class)->createManual([
                'first_name' => $contact->first_name, 'last_name' => $contact->last_name,
                'email' => $email, 'phone' => $contact->phone,
            ], $actor);
        } catch (UniqueConstraintViolationException $exception) {
            $customers = $matches();
            if ($customers->count() !== 1) {
                throw ValidationException::withMessages(['email' => 'No se pudo resolver la identidad de forma unica.']);
            }

            return $customers->first();
        } catch (ValidationException $exception) {
            if (array_keys($exception->errors()) === ['email'] && isset($exception->validator->failed()['email']['Unique'])) {
                $customers = $matches();
                if ($customers->count() === 1) {
                    return $customers->first();
                }
            }
            throw $exception;
        }
    }

    private function gate(?User $actor): GateContract
    {
        $current = $actor?->exists ? $actor->fresh() : null;
        if (! $current) {
            throw new AuthorizationException('La conversion manual requiere un actor autorizado.');
        }

        return Gate::forUser($current);
    }

    private function fields(array $data, array $allowed): void
    {
        if (array_diff(array_keys($data), $allowed) !== []) {
            throw new AuthorizationException('La operacion contiene campos no autorizados.');
        }
    }
}
