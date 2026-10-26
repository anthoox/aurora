<?php

namespace App\Policies;

use App\Models\User;
use App\Support\CrmPermissions;
use Illuminate\Database\Eloquent\Model;

abstract class CrmPolicy
{
    protected function allows(User $user, string $permission): bool
    {
        return $user->hasAnyRole(CrmPermissions::ROLES) && $user->checkPermissionTo($permission, 'web');
    }

    protected function allowsManagement(User $user, string $permission): bool
    {
        return $user->hasAnyRole(CrmPermissions::MANAGEMENT_ROLES) && $this->allows($user, $permission);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, Model $record): bool
    {
        return false;
    }

    public function delete(User $user, Model $record): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function forceDelete(User $user, Model $record): bool
    {
        return false;
    }

    public function forceDeleteAny(User $user): bool
    {
        return false;
    }

    public function restore(User $user, Model $record): bool
    {
        return false;
    }

    public function restoreAny(User $user): bool
    {
        return false;
    }

    public function replicate(User $user, Model $record): bool
    {
        return false;
    }

    public function reorder(User $user): bool
    {
        return false;
    }

    public function attach(User $user, Model $record): bool
    {
        return false;
    }

    public function attachAny(User $user, Model $record): bool
    {
        return false;
    }

    public function detach(User $user, Model $record): bool
    {
        return false;
    }

    public function detachAny(User $user, Model $record): bool
    {
        return false;
    }

    public function associate(User $user, Model $record): bool
    {
        return false;
    }

    public function associateAny(User $user, Model $record): bool
    {
        return false;
    }

    public function dissociate(User $user, Model $record): bool
    {
        return false;
    }

    public function dissociateAny(User $user, Model $record): bool
    {
        return false;
    }
}
