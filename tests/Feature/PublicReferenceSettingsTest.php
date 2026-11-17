<?php

namespace Tests\Feature;

use App\Filament\Pages\PublicReferenceSettings;
use App\Models\ContactMessage;
use App\Models\User;
use App\Services\PublicReferenceSettingsService;
use App\Support\CrmPermissions;
use Database\Seeders\RolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Concerns\CreatesCrmUsers;
use Tests\TestCase;

class PublicReferenceSettingsTest extends TestCase
{
    use CreatesCrmUsers;
    use RefreshDatabase;

    private const DEFAULTS = ['contact' => 'CON', 'booking_request' => 'SOL', 'booking' => 'RES'];

    private function admin(): User
    {
        $user = $this->createCrmUser('admin');
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        return $user;
    }

    public function test_admin_page_saves_all_prefixes_without_changing_issued_references(): void
    {
        $this->admin();
        $contact = ContactMessage::create(['first_name' => 'Ana', 'email' => 'ana@example.test', 'message' => 'Hola']);
        $before = DB::table('public_references')->get()->toJson();
        $this->get(PublicReferenceSettings::getUrl())->assertOk();
        Livewire::test(PublicReferenceSettings::class)
            ->assertSchemaStateSet(self::DEFAULTS, 'form')
            ->fillForm(['contact' => 'WEB', 'booking_request' => 'PET', 'booking' => 'BOOK'])
            ->call('save')->assertHasNoFormErrors()->assertNotified('Prefijos actualizados');
        $this->assertEquals(['contact' => 'WEB', 'booking_request' => 'PET', 'booking' => 'BOOK'],
            app(PublicReferenceSettingsService::class)->current(auth()->user()));
        $this->assertSame($before, DB::table('public_references')->get()->toJson());
        $new = ContactMessage::create(['first_name' => 'Luis', 'email' => 'luis@example.test', 'message' => 'Hola']);
        $this->assertStringStartsWith('WEB-', $new->public_reference);
        $this->assertStringStartsWith('CON-', $contact->fresh()->public_reference);
        $this->assertDatabaseCount('public_reference_prefixes', 6);
    }

    public function test_historical_prefix_is_reusable_only_in_its_original_category_and_failed_save_is_atomic(): void
    {
        $admin = $this->admin();
        $service = app(PublicReferenceSettingsService::class);
        $service->update($admin, [...self::DEFAULTS, 'contact' => 'WEB']);
        $service->update($admin, self::DEFAULTS);
        $this->assertDatabaseCount('public_reference_prefixes', 4);
        $before = DB::table('public_reference_settings')->orderBy('entity_kind')->get()->toJson();
        Livewire::test(PublicReferenceSettings::class)
            ->fillForm([...self::DEFAULTS, 'contact' => 'NEW', 'booking_request' => 'WEB'])
            ->call('save')->assertHasFormErrors(['booking_request']);
        $this->assertSame($before, DB::table('public_reference_settings')->orderBy('entity_kind')->get()->toJson());
        $this->assertDatabaseMissing('public_reference_prefixes', ['prefix' => 'NEW']);
        $this->assertDatabaseHas('public_reference_prefixes', ['prefix' => 'WEB', 'entity_kind' => 'contact']);
        $this->assertDatabaseCount('public_reference_prefixes', 4);
        $service->update($admin, [...self::DEFAULTS, 'contact' => 'WEB']);
        $service->update($admin, [...self::DEFAULTS, 'contact' => 'WEB']);
        $this->assertDatabaseCount('public_reference_prefixes', 4);
    }

    public static function invalidPrefixes(): iterable
    {
        foreach (['A', 'ABCDEFGHI', 'abc', 'AbC', 'A1', 'ÁB', ' AB', 'AB ', "AB\n", 'A-B', ''] as $value) {
            yield json_encode($value) => [$value];
        }
    }

    #[DataProvider('invalidPrefixes')]
    public function test_service_rejects_invalid_prefixes_without_writes(string $value): void
    {
        $admin = $this->admin();
        try {
            app(PublicReferenceSettingsService::class)->update($admin, [...self::DEFAULTS, 'contact' => $value]);
            $this->fail('Expected prefix validation.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('data.contact', $error->errors());
        }
        $this->assertDatabaseCount('public_reference_prefixes', 3);
        $this->assertEquals(self::DEFAULTS, app(PublicReferenceSettingsService::class)->current($admin));
    }

    public function test_boundaries_are_accepted_and_duplicate_or_missing_categories_are_rejected(): void
    {
        $admin = $this->admin();
        $service = app(PublicReferenceSettingsService::class);
        $service->update($admin, ['contact' => 'AB', 'booking_request' => 'ABCDEFGH', 'booking' => 'RES']);
        foreach ([['contact' => 'SAME', 'booking_request' => 'SAME', 'booking' => 'RES'], ['contact' => 'AB']] as $invalid) {
            try {
                $service->update($admin, $invalid);
                $this->fail('Expected validation.');
            } catch (ValidationException) {
                $this->assertDatabaseMissing('public_reference_prefixes', ['prefix' => 'SAME']);
            }
        }
        $this->assertSame('ABCDEFGH', $service->current($admin)['booking_request']);
    }

    public static function unauthorizedActors(): iterable
    {
        yield 'admin without permission' => ['admin', false];
        yield 'manager even with direct permission' => ['manager', true];
        yield 'operator even with direct permission' => ['operator', true];
        yield 'no role even with direct permission' => [null, true];
    }

    #[DataProvider('unauthorizedActors')]
    public function test_role_and_permission_are_both_required_for_page_and_service(?string $role, bool $grant): void
    {
        $this->seed(RolesSeeder::class);
        if ($role === 'admin') {
            Role::findByName('admin')->revokePermissionTo(CrmPermissions::MANAGE_PUBLIC_REFERENCES);
        }
        $user = User::factory()->create();
        if ($role) {
            $user->assignRole($role);
        }
        if ($grant) {
            $user->givePermissionTo(CrmPermissions::MANAGE_PUBLIC_REFERENCES);
        }
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->assertFalse(PublicReferenceSettings::canAccess());
        $this->get(PublicReferenceSettings::getUrl())->assertForbidden();
        Livewire::test(PublicReferenceSettings::class)->assertForbidden();
        try {
            app(PublicReferenceSettingsService::class)->update($user, [...self::DEFAULTS, 'contact' => 'WEB']);
            $this->fail('Expected authorization failure.');
        } catch (AuthorizationException) {
            $this->assertDatabaseCount('public_reference_prefixes', 3);
        }
    }

    public static function revokedAccess(): iterable
    {
        yield 'role removed' => [true];
        yield 'permission removed' => [false];
    }

    #[DataProvider('revokedAccess')]
    public function test_guest_is_denied_and_save_rechecks_authorization_after_mount(bool $removeRole): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->assertFalse(PublicReferenceSettings::canAccess());
        $this->get(PublicReferenceSettings::getUrl())->assertRedirect('/admin/login');
        $admin = $this->admin();
        $page = Livewire::test(PublicReferenceSettings::class)->fillForm([...self::DEFAULTS, 'contact' => 'WEB']);
        if ($removeRole) {
            $admin->removeRole('admin');
        } else {
            Role::findByName('admin')->revokePermissionTo(CrmPermissions::MANAGE_PUBLIC_REFERENCES);
            $admin->unsetRelation('roles')->unsetRelation('permissions');
        }
        $page->call('save')->assertForbidden();
        $this->assertDatabaseMissing('public_reference_prefixes', ['prefix' => 'WEB']);
    }

    public function test_form_rejects_lowercase_prefixes(): void
    {
        $this->admin();
        Livewire::test(PublicReferenceSettings::class)
            ->fillForm([...self::DEFAULTS, 'contact' => 'abc'])
            ->call('save')->assertHasFormErrors(['contact' => 'regex']);
        $this->assertDatabaseCount('public_reference_prefixes', 3);
    }

    public function test_seeder_grants_only_admin_and_preserves_unrelated_grants_and_user_roles(): void
    {
        $admin = $this->admin();
        $manager = Role::findByName('manager');
        $external = Permission::create(['name' => 'external.permission', 'guard_name' => 'web']);
        $manager->givePermissionTo([$external, CrmPermissions::MANAGE_PUBLIC_REFERENCES]);
        $this->seed(RolesSeeder::class);
        $this->seed(RolesSeeder::class);
        $this->assertTrue($admin->fresh()->hasRole('admin'));
        $this->assertTrue(Gate::forUser($admin->fresh())->allows('managePublicReferences'));
        $this->assertTrue($manager->fresh()->hasPermissionTo('external.permission'));
        foreach (['manager', 'operator'] as $role) {
            $this->assertFalse(Role::findByName($role)->hasPermissionTo(CrmPermissions::MANAGE_PUBLIC_REFERENCES));
        }
        $this->assertSame(count(CrmPermissions::all()) + 1, Permission::count());
    }
}
