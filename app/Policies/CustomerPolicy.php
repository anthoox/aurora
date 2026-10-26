<?php

namespace App\Policies;

use App\Models\Customer;
use App\Models\User;
use App\Support\CrmPermissions;
use Illuminate\Database\Eloquent\Model;

class CustomerPolicy extends CrmPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, CrmPermissions::VIEW_CUSTOMERS);
    }

    public function view(User $user, Customer $customer): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->allowsManagement($user, CrmPermissions::CREATE_CUSTOMER);
    }

    public function update(User $user, Model $record): bool
    {
        return $this->updateCustomer($user);
    }

    public function updateCustomer(User $user): bool
    {
        return $this->allowsManagement($user, CrmPermissions::UPDATE_CUSTOMER);
    }
}
