<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\User;
use App\Policies\BookingPolicy;
use App\Policies\CustomerPolicy;
use App\Policies\InteractionPolicy;
use App\Support\CrmPermissions;
use Database\Seeders\RolesSeeder;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Concerns\CreatesCrmUsers;
use Tests\TestCase;

class CrmAuthorizationTest extends TestCase
{
    use CreatesCrmUsers;
    use RefreshDatabase;

    public static function roles(): iterable
    {
        yield 'admin' => ['admin', true];
        yield 'manager' => ['manager', true];
        yield 'operator' => ['operator', false];
    }

    #[DataProvider('roles')]
    public function test_roles_access_panel_and_policies_match_matrix(string $role, bool $privileged): void
    {
        $user = $this->createCrmUser($role);
        $this->assertTrue($user->canAccessPanel(Filament::getPanel('admin')));
        $this->assertFalse($user->canAccessPanel(Panel::make()->id('other')));
        $this->actingAs($user)->get('/admin')->assertOk();
        $this->get('/admin/interactions')->assertOk();
        $this->get('/admin/bookings')->assertOk();
        $this->get('/admin/customers')->assertOk();
        $this->get('/admin/bookings/create')->assertOk();
        $response = $this->get('/admin/customers/create');
        $privileged ? $response->assertOk() : $response->assertForbidden();
        $gate = Gate::forUser($user);
        foreach ([Booking::class, Interaction::class, Customer::class] as $model) {
            $this->assertTrue($gate->allows('viewAny', $model));
            $this->assertTrue($gate->allows('view', new $model));
            foreach (['delete', 'forceDelete', 'restore', 'replicate', 'attach', 'detach', 'associate', 'dissociate'] as $ability) {
                $this->assertFalse($gate->allows($ability, new $model), "$role/$model/$ability");
            }
            foreach (['deleteAny', 'forceDeleteAny', 'restoreAny', 'reorder'] as $ability) {
                $this->assertFalse($gate->allows($ability, $model));
            }
        }
        $this->assertTrue($gate->allows('create', Booking::class));
        $this->assertTrue($gate->allows('createPendingBooking', Booking::class));
        $this->assertTrue($gate->allows('createPendingBooking', new Interaction));
        foreach (['confirmBooking', 'rescheduleBooking', 'cancelBooking'] as $ability) {
            $this->assertSame($privileged, $gate->allows($ability, new Booking), "$role/$ability");
        }
        $this->assertSame($privileged, $gate->allows('update', new Booking));
        $this->assertSame($privileged, $gate->allows('updateCustomer', new Customer));
        $this->assertSame($privileged, $gate->allows('update', new Customer));
        $this->assertSame($privileged, $gate->allows('create', Customer::class));
        $this->assertSame($privileged, $gate->allows('update', new Interaction));
        $this->assertFalse($gate->allows('create', Interaction::class));
        $actual = $user->getAllPermissions()->pluck('name')->sort()->values()->all();
        $expected = CrmPermissions::forRole($role);
        sort($expected);
        $this->assertSame($expected, $actual);
    }

    public function test_direct_permission_grants_cannot_turn_an_operator_into_a_manager(): void
    {
        $user = $this->createCrmUser('operator');
        $user->givePermissionTo(CrmPermissions::all());
        foreach (['confirmBooking', 'rescheduleBooking', 'cancelBooking', 'update'] as $ability) {
            $this->assertFalse(Gate::forUser($user)->allows($ability, new Booking));
        }
        $this->assertFalse(Gate::forUser($user)->allows('update', new Customer));
        $this->assertFalse(Gate::forUser($user)->allows('update', new Interaction));
    }

    public function test_guest_and_users_without_approved_roles_cannot_access_panel(): void
    {
        $this->get('/admin')->assertRedirect('/admin/login');
        $this->get('/admin/bookings')->assertRedirect('/admin/login');
        $this->seed(RolesSeeder::class);
        $user = User::factory()->create();
        $this->assertFalse($user->canAccessPanel(Filament::getPanel('admin')));
        $this->actingAs($user)->get('/admin')->assertForbidden();
        $this->get('/admin/bookings')->assertForbidden();
        $user->assignRole(Role::create(['name' => 'external', 'guard_name' => 'web']));
        $this->assertFalse($user->canAccessPanel(Filament::getPanel('admin')));
        $this->get('/admin')->assertForbidden();
        foreach ([Booking::class, Interaction::class, Customer::class] as $model) {
            $this->assertFalse(Gate::forUser($user)->allows('viewAny', $model));
            $this->assertFalse(Gate::forUser(null)->allows('viewAny', $model));
        }
    }

    public function test_seeding_is_idempotent_preserves_foreign_grants_and_never_assigns_users(): void
    {
        // MySQL does not rewind AUTO_INCREMENT when a previous test rolls back.
        // Explicitly exercise user ID 1 instead of depending on the sequence.
        $firstUser = User::factory()->create(['id' => 1]);
        $this->assertSame(1, $firstUser->id);
        $foreignRole = Role::create(['name' => 'external', 'guard_name' => 'web']);
        $secondUser = User::factory()->create()->assignRole($foreignRole);
        $this->seed(RolesSeeder::class);
        $operator = Role::findByName('operator', 'web');
        $unrelated = Permission::create(['name' => 'external.permission', 'guard_name' => 'web']);
        $operator->givePermissionTo([$unrelated, CrmPermissions::CONFIRM_BOOKING]);
        $foreignRole->givePermissionTo(CrmPermissions::CONFIRM_BOOKING);
        $permissionCount = Permission::count();
        $roleCount = Role::count();
        $this->seed(RolesSeeder::class);
        $this->seed(RolesSeeder::class);
        $this->assertSame($permissionCount, Permission::count());
        $this->assertSame($roleCount, Role::count());
        $this->assertTrue($operator->fresh()->hasPermissionTo('external.permission'));
        $this->assertFalse($operator->fresh()->hasPermissionTo(CrmPermissions::CONFIRM_BOOKING));
        $this->assertTrue($foreignRole->fresh()->hasPermissionTo(CrmPermissions::CONFIRM_BOOKING));
        $this->assertSame([], $firstUser->fresh()->getRoleNames()->all());
        $this->assertSame(['external'], $secondUser->fresh()->getRoleNames()->all());
    }

    public function test_policies_are_registered_and_missing_permissions_fail_closed(): void
    {
        $this->assertInstanceOf(BookingPolicy::class, Gate::getPolicyFor(Booking::class));
        $this->assertInstanceOf(InteractionPolicy::class, Gate::getPolicyFor(Interaction::class));
        $this->assertInstanceOf(CustomerPolicy::class, Gate::getPolicyFor(Customer::class));
        Role::create(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->create()->assignRole('admin');
        $this->assertFalse(Gate::forUser($user)->allows('confirmBooking', new Booking));
        $this->assertFalse(Gate::forUser($user)->allows('delete', new Booking));
    }
}
