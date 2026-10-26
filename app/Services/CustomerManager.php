<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class CustomerManager
{
    public function createManual(array $data, ?User $actor = null): Customer
    {
        $this->manualGate($actor)->authorize('create', Customer::class);
        $this->assertManualFields($data);

        return DB::transaction(function () use ($data, $actor): Customer {
            $this->manualGate($actor)->authorize('create', Customer::class);
            $validated = Validator::make($data, $this->rules())->validate();

            return Customer::create($validated);
        }, 3);
    }

    public function updateManual(Customer $customer, array $data, ?User $actor = null): Customer
    {
        $this->manualGate($actor)->authorize('updateCustomer', $customer);
        $this->assertManualFields($data);

        return DB::transaction(function () use ($customer, $data, $actor): Customer {
            $locked = Customer::query()->whereKey($customer->getKey())->lockForUpdate()->firstOrFail();
            $this->manualGate($actor)->authorize('updateCustomer', $locked);
            $validated = Validator::make($data, $this->rules($locked))->validate();
            $locked->fill($validated)->save();

            return $locked;
        }, 3);
    }

    public function deleteManual(Customer $customer, ?User $actor = null): never
    {
        $this->manualGate($actor)->authorize('delete', $customer);
        // No ordinary manual deletion, even if an unrelated Gate callback grants it.
        throw new AuthorizationException('La eliminacion manual de clientes no esta permitida.');
    }

    private function manualGate(?User $actor): GateContract
    {
        $currentActor = $actor?->exists ? $actor->fresh() : null;
        if (! $currentActor) {
            throw new AuthorizationException('Las operaciones manuales requieren un actor autorizado.');
        }

        return Gate::forUser($currentActor);
    }

    private function assertManualFields(array $data): void
    {
        if (array_diff(array_keys($data), ['first_name', 'last_name', 'email', 'phone', 'internal_notes']) !== []) {
            throw new AuthorizationException('La operacion contiene campos no autorizados.');
        }
    }

    private function rules(?Customer $customer = null): array
    {
        return [
            'first_name' => [...($customer ? ['sometimes'] : []), 'required', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'email' => [...($customer ? ['sometimes'] : []), 'required', 'email', 'max:255', Rule::unique('customers', 'email')->ignore($customer?->getKey())],
            'phone' => ['nullable', 'string', 'max:255'],
            'internal_notes' => ['nullable', 'string'],
        ];
    }
}
