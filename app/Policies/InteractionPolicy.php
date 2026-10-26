<?php

namespace App\Policies;

use App\Models\Interaction;
use App\Models\User;
use App\Support\CrmPermissions;
use Illuminate\Database\Eloquent\Model;

class InteractionPolicy extends CrmPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, CrmPermissions::VIEW_INTERACTIONS);
    }

    public function view(User $user, Interaction $interaction): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, Model $record): bool
    {
        return $this->allowsManagement($user, CrmPermissions::UPDATE_INTERACTION);
    }

    public function createPendingBooking(User $user): bool
    {
        return $this->allows($user, CrmPermissions::CREATE_PENDING_BOOKING);
    }
}
