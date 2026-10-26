<?php

namespace App\Policies;

use App\Models\ContactMessage;
use App\Models\User;
use App\Support\CrmPermissions;
use Illuminate\Database\Eloquent\Model;

class ContactMessagePolicy extends CrmPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, CrmPermissions::VIEW_INTERACTIONS);
    }

    public function view(User $user, ContactMessage $contact): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, Model $record): bool
    {
        return $this->viewAny($user) && ! $record->isConverted();
    }

    public function delete(User $user, Model $record): bool
    {
        return $this->viewAny($user) && ! $record->isConverted();
    }

    public function convertToInteraction(User $user, ContactMessage $contact): bool
    {
        return $this->allowsManagement($user, CrmPermissions::CONVERT_CONTACT);
    }
}
