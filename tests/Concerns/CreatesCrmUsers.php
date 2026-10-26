<?php

namespace Tests\Concerns;

use App\Models\User;
use Database\Seeders\RolesSeeder;

trait CreatesCrmUsers
{
    private ?User $manualBookingActor = null;

    protected function bookingActor(): User
    {
        return $this->manualBookingActor ??= $this->createCrmUser('manager');
    }

    protected function createCrmUser(string $role = 'manager'): User
    {
        $this->seed(RolesSeeder::class);

        return User::factory()->create()->assignRole($role);
    }
}
