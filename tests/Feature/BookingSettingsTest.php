<?php

namespace Tests\Feature;

use App\Filament\Pages\BookingSettings;
use App\Models\User;
use App\Services\BookingSettingsService;
use App\Support\CrmPermissions;
use Database\Seeders\RolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\Concerns\CreatesCrmUsers;
use Tests\TestCase;

class BookingSettingsTest extends TestCase
{
    use CreatesCrmUsers;
    use RefreshDatabase;

    private const DEFAULTS = ['reschedule_notice_hours' => 48, 'cancellation_notice_hours' => 48];

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_admin_can_manage_independent_global_settings_and_zero_is_persisted(): void
    {
        $this->actingAs($this->createCrmUser('admin'));
        $this->get(BookingSettings::getUrl())->assertOk();
        Livewire::test(BookingSettings::class)->assertSchemaStateSet(self::DEFAULTS, 'form')
            ->fillForm(['reschedule_notice_hours' => 0, 'cancellation_notice_hours' => 72])
            ->call('save')->assertHasNoFormErrors()->assertNotified('Antelación de reservas actualizada');
        $this->assertSame(['reschedule_notice_hours' => 0, 'cancellation_notice_hours' => 72], app(BookingSettingsService::class)->current());
        Livewire::test(BookingSettings::class)->assertSchemaStateSet(['reschedule_notice_hours' => 0, 'cancellation_notice_hours' => 72], 'form')
            ->fillForm(['reschedule_notice_hours' => 24, 'cancellation_notice_hours' => 0])->call('save')->assertHasNoFormErrors();
        $this->assertSame(['reschedule_notice_hours' => 24, 'cancellation_notice_hours' => 0], app(BookingSettingsService::class)->current());
    }

    public static function invalidValues(): iterable
    {
        foreach ([-1, 1.5, 'abc', null, '', 4294967296] as $value) {
            foreach (array_keys(self::DEFAULTS) as $field) {
                yield "$field: ".json_encode($value) => [$field, $value];
            }
        }
    }

    #[DataProvider('invalidValues')]
    public function test_form_and_service_reject_invalid_hours_atomically(string $field, mixed $value): void
    {
        $admin = $this->createCrmUser('admin');
        $this->actingAs($admin);
        $data = [...self::DEFAULTS, $field => $value];
        Livewire::test(BookingSettings::class)->fillForm($data)->call('save')->assertHasFormErrors([$field]);
        try {
            app(BookingSettingsService::class)->update($admin, $data);
            $this->fail('Invalid settings must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('data.'.$field, $exception->errors());
        }
        $this->assertSame(self::DEFAULTS, app(BookingSettingsService::class)->current());
    }

    public static function unauthorizedActors(): iterable
    {
        yield 'admin without permission' => ['admin'];
        yield 'manager even with permission' => ['manager'];
        yield 'operator even with permission' => ['operator'];
        yield 'no role even with permission' => [null];
    }

    #[DataProvider('unauthorizedActors')]
    public function test_admin_role_and_permission_are_required(?string $role): void
    {
        $this->seed(RolesSeeder::class);
        $user = User::factory()->create();
        if ($role) {
            $user->assignRole($role);
        }
        if ($role === 'admin') {
            Role::findByName('admin')->revokePermissionTo(CrmPermissions::MANAGE_BOOKING_SETTINGS);
        } else {
            $user->givePermissionTo(CrmPermissions::MANAGE_BOOKING_SETTINGS);
        }
        $this->actingAs($user);
        $this->assertFalse(BookingSettings::canAccess());
        $this->get(BookingSettings::getUrl())->assertForbidden();
        Livewire::test(BookingSettings::class)->assertForbidden();
        try {
            app(BookingSettingsService::class)->update($user, ['reschedule_notice_hours' => 0, 'cancellation_notice_hours' => 0]);
            $this->fail('Unauthorized settings write.');
        } catch (AuthorizationException) {
            $this->assertSame(self::DEFAULTS, app(BookingSettingsService::class)->current());
        }
    }

    public function test_guest_is_denied_and_permission_is_rechecked_after_mount(): void
    {
        $this->get(BookingSettings::getUrl())->assertRedirect('/admin/login');
        $admin = $this->createCrmUser('admin');
        $this->actingAs($admin);
        $page = Livewire::test(BookingSettings::class)->fillForm(['reschedule_notice_hours' => 0, 'cancellation_notice_hours' => 0]);
        Role::findByName('admin')->revokePermissionTo(CrmPermissions::MANAGE_BOOKING_SETTINGS);
        $page->call('save')->assertForbidden();
        $this->assertSame(self::DEFAULTS, app(BookingSettingsService::class)->current());
    }

    public function test_seeder_grants_settings_management_only_to_admin(): void
    {
        $this->seed(RolesSeeder::class);
        Role::findByName('manager')->givePermissionTo(CrmPermissions::MANAGE_BOOKING_SETTINGS);
        $this->seed(RolesSeeder::class);
        $this->seed(RolesSeeder::class);
        $this->assertTrue(Role::findByName('admin')->hasPermissionTo(CrmPermissions::MANAGE_BOOKING_SETTINGS));
        $this->assertFalse(Role::findByName('manager')->hasPermissionTo(CrmPermissions::MANAGE_BOOKING_SETTINGS));
        $this->assertFalse(Role::findByName('operator')->hasPermissionTo(CrmPermissions::MANAGE_BOOKING_SETTINGS));
    }
}
