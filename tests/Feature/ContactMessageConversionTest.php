<?php

namespace Tests\Feature;

use App\Filament\Resources\ContactMessages\Pages\EditContactMessage;
use App\Filament\Resources\ContactMessages\Pages\ViewContactMessage;
use App\Models\ContactMessage;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Service;
use App\Models\Source;
use App\Models\User;
use App\Services\ContactMessageConverter;
use App\Services\GoogleCalendarService;
use App\Support\CrmPermissions;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesCrmUsers;
use Tests\TestCase;

class ContactMessageConversionTest extends TestCase
{
    use CreatesCrmUsers;
    use RefreshDatabase;

    private User $manager;

    private Source $source;

    private Service $service;

    private ContactMessage $contact;

    private ContactMessageConverter $converter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->manager = $this->createCrmUser();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->service = Service::create(['name' => 'Consulta']);
        $this->source = Source::create(['name' => 'Web', 'slug' => 'web', 'api_token' => 'contact-token', 'is_active' => true]);
        $this->source->services()->attach($this->service, ['is_active' => true, 'duration_minutes' => 30]);
        $this->contact = ContactMessage::create([
            'source_id' => $this->source->id, 'first_name' => 'María', 'last_name' => 'López',
            'email' => 'MARIA@EXAMPLE.TEST', 'phone' => '+34 600 333 444',
            'message' => '  Mensaje original  ', 'status' => 'nuevo', 'custom_fields' => self::fields(),
        ])->fresh();
        $this->converter = app(ContactMessageConverter::class);
        $calendar = Mockery::mock(GoogleCalendarService::class);
        $calendar->shouldNotReceive('createEventFromBooking');
        $calendar->shouldNotReceive('updateEventFromBooking');
        $calendar->shouldNotReceive('deleteEvent');
        $this->app->instance(GoogleCalendarService::class, $calendar);
    }

    private static function fields(): array
    {
        return [
            ['id' => 'zero', 'label' => 'Cero', 'type' => 'number', 'value' => 0],
            ['id' => 'decimal', 'label' => 'Decimal', 'type' => 'number', 'value' => 2.5],
            ['id' => 'bool', 'label' => 'Consentimiento', 'type' => 'checkbox', 'value' => false],
            ['id' => 'text', 'label' => '日本語', 'type' => 'text', 'value' => ''],
            ['id' => 'space', 'label' => 'Espacios', 'type' => 'textarea', 'value' => '  texto  '],
        ];
    }

    private function snapshot(): array
    {
        $tables = ['customers', 'contact_messages', 'interactions', 'contact_message_events', 'notifications', 'bookings', 'booking_events', 'integration_customer_email_locks'];
        $result = [];
        foreach ($tables as $table) {
            $result[$table] = DB::table($table)->orderBy($table === 'integration_customer_email_locks' ? 'email_hash' : 'id')->get()->map(fn ($row) => (array) $row)->all();
        }

        return $result;
    }

    private function convert(?ContactMessage $contact = null, ?User $actor = null, array $data = []): Interaction
    {
        return $this->converter->convert($contact ?? $this->contact, ['service_id' => $this->service->id, ...$data], $actor ?? $this->manager);
    }

    private function assertValidationFailure(callable $operation): void
    {
        $before = $this->snapshot();
        try {
            $operation();
            $this->fail('Expected validation failure');
        } catch (ValidationException) {
            $this->assertSame($before, $this->snapshot());
        }
    }

    private function assertDenied(callable $operation): void
    {
        $before = $this->snapshot();
        try {
            $operation();
            $this->fail('Expected authorization failure');
        } catch (AuthorizationException) {
            $this->assertSame($before, $this->snapshot());
        }
    }

    public static function roles(): iterable
    {
        yield 'admin' => ['admin', true];
        yield 'manager' => ['manager', true];
        yield 'operator' => ['operator', false];
        yield 'no role' => [null, false];
    }

    #[DataProvider('roles')]
    public function test_service_permissions_and_originals(?string $role, bool $allowed): void
    {
        $actor = $role ? $this->createCrmUser($role) : User::factory()->create();
        if (! $allowed) {
            $this->assertDenied(fn () => $this->convert(actor: $actor));

            return;
        }
        $original = $this->contact->getRawOriginal();
        $interaction = $this->convert(actor: $actor);
        $contact = $this->contact->fresh();
        $this->assertSame($interaction->id, $contact->interaction_id);
        $this->assertSame($interaction->customer_id, $contact->customer_id);
        $this->assertSame($interaction->id, $contact->interaction->id);
        $this->assertSame('convertido', $contact->status);
        $this->assertNotNull($contact->converted_at);
        foreach (['first_name', 'last_name', 'email', 'phone', 'message', 'custom_fields', 'source_id', 'created_at', 'responded_at'] as $field) {
            $this->assertSame($original[$field], $contact->getRawOriginal($field));
        }
        $this->assertSame('María', $interaction->submitted_first_name);
        $this->assertSame('López', $interaction->submitted_last_name);
        $this->assertSame('MARIA@EXAMPLE.TEST', $interaction->submitted_email);
        $this->assertSame('+34 600 333 444', $interaction->submitted_phone);
        $this->assertSame('  Mensaje original  ', $interaction->message);
        $this->assertSame('contact', $interaction->origin_type);
        $this->assertSame('nuevo', $interaction->status);
        $this->assertNull($interaction->booking_mode);
        foreach ($contact->custom_fields as $index => $field) {
            foreach ($field as $key => $value) {
                $this->assertSame($value, $interaction->custom_fields[$index][$key]);
            }
        }
        $this->assertSame('maria@example.test', $interaction->customer->email);
        $this->assertDatabaseHas('contact_message_events', ['contact_message_id' => $contact->id, 'user_id' => $actor->id, 'type' => 'converted']);
        $this->assertDatabaseCount('bookings', 0);
        $this->assertDatabaseCount('booking_events', 0);
    }

    #[DataProvider('roles')]
    public function test_livewire_conversion_and_manipulated_calls(?string $role, bool $allowed): void
    {
        $actor = $role ? $this->createCrmUser($role) : User::factory()->create();
        $this->actingAs($actor);
        if ($role === null) {
            Livewire::test(ViewContactMessage::class, ['record' => $this->contact->id])->assertForbidden();

            return;
        }
        $page = Livewire::test(ViewContactMessage::class, ['record' => $this->contact->id]);
        if (! $allowed) {
            $before = $this->snapshot();
            $page->assertActionHidden('convertToLead')
                ->call('mountAction', 'convertToLead')
                ->call('callMountedAction', ['service_id' => $this->service->id]);
            $this->assertSame($before, $this->snapshot());

            return;
        }
        $page->callAction('convertToLead', ['service_id' => $this->service->id])->assertHasNoActionErrors()
            ->assertNotified('Contacto convertido');
        $this->assertDatabaseCount('interactions', 1);
        Livewire::test(ViewContactMessage::class, ['record' => $this->contact->id])->assertActionHidden('convertToLead');
    }

    public function test_actor_is_explicit_and_permissions_are_rechecked(): void
    {
        $this->actingAs($this->manager);
        $this->assertDenied(fn () => $this->converter->convert($this->contact, ['service_id' => $this->service->id]));
        $page = Livewire::test(ViewContactMessage::class, ['record' => $this->contact->id])->mountAction('convertToLead');
        $this->manager->removeRole('manager');
        $before = $this->snapshot();
        $page->call('callMountedAction', ['service_id' => $this->service->id]);
        $this->assertSame($before, $this->snapshot());
        $this->assertDenied(fn () => $this->convert());
    }

    public function test_direct_permission_does_not_elevate_operator_and_missing_permission_denies_manager(): void
    {
        $operator = $this->createCrmUser('operator');
        $operator->givePermissionTo(CrmPermissions::CONVERT_CONTACT);
        $this->assertDenied(fn () => $this->convert(actor: $operator));
        $this->manager->roles()->first()->revokePermissionTo(CrmPermissions::CONVERT_CONTACT);
        $this->assertDenied(fn () => $this->convert());
    }

    public function test_customer_is_resolved_by_email_without_overwriting_master_data(): void
    {
        $customer = Customer::create(['first_name' => 'Ficha', 'last_name' => 'Original', 'email' => ' maria@example.test', 'phone' => '111', 'internal_notes' => 'Privadas'])->fresh();
        $this->contact->update(['customer_id' => $customer->id]);
        $original = $customer->getRawOriginal();
        $lead = $this->convert();
        $this->assertSame($customer->id, $lead->customer_id);
        $this->assertSame($original, $customer->fresh()->getRawOriginal());
        $this->assertSame('María', $lead->submitted_first_name);
    }

    public function test_shared_phone_and_stale_customer_pointer_do_not_override_email_resolution(): void
    {
        $other = Customer::create(['first_name' => 'Otro', 'email' => 'other@example.test', 'phone' => $this->contact->phone]);
        $this->contact->update(['customer_id' => $other->id]);
        $original = $other->fresh()->getRawOriginal();
        $lead = $this->convert();
        $this->assertNotSame($other->id, $lead->customer_id);
        $this->assertSame($lead->customer_id, $this->contact->fresh()->customer_id);
        $this->assertSame($original, $other->fresh()->getRawOriginal());
        $this->assertDatabaseCount('customers', 2);
    }

    public function test_ambiguous_email_does_not_choose_a_customer(): void
    {
        Customer::create(['first_name' => 'Uno', 'email' => 'maria@example.test']);
        Customer::create(['first_name' => 'Dos', 'email' => ' maria@example.test']);
        $this->assertValidationFailure(fn () => $this->convert());
    }

    public function test_service_and_source_are_checked_and_missing_source_requires_explicit_resolution(): void
    {
        $other = Service::create(['name' => 'Ajeno']);
        $this->assertValidationFailure(fn () => $this->convert(data: ['service_id' => $other->id]));
        $this->assertValidationFailure(fn () => $this->convert(data: ['service_id' => 99999]));
        $this->source->services()->updateExistingPivot($this->service->id, ['is_active' => false]);
        $this->assertValidationFailure(fn () => $this->convert());
        $this->source->services()->updateExistingPivot($this->service->id, ['is_active' => true]);
        $this->source->update(['is_active' => false]);
        $this->assertValidationFailure(fn () => $this->convert());
        $this->source->update(['is_active' => true]);
        $this->assertValidationFailure(fn () => $this->convert(data: ['resolved_source_id' => $this->source->id]));
        $this->contact->update(['source_id' => null]);
        $this->assertValidationFailure(fn () => $this->convert());
        $this->assertValidationFailure(fn () => $this->convert(data: ['resolved_source_id' => 99999]));
        $lead = $this->convert(data: ['resolved_source_id' => $this->source->id]);
        $this->assertSame($this->source->id, $lead->source_id);
        $this->assertNull($this->contact->fresh()->source_id);
        $this->assertTrue($this->contact->fresh()->events()->sole()->metadata['resolved_missing_source']);
    }

    public static function invalidOriginals(): iterable
    {
        yield 'missing name' => [['first_name' => '']];
        yield 'email' => [['email' => 'invalid']];
        yield 'email whitespace' => [['email' => ' maria@example.test ']];
        yield 'long phone' => [['phone' => str_repeat('1', 256)]];
        yield 'number string' => [['custom_fields' => [['id' => 'n', 'label' => 'N', 'type' => 'number', 'value' => '0']]]];
        yield 'wrong JSON shape' => [['custom_fields' => ['field' => 'wrong']]];
        yield 'unknown status' => [['status' => 'historical-unknown']];
    }

    #[DataProvider('invalidOriginals')]
    public function test_invalid_originals_are_not_silently_repaired(array $changes): void
    {
        if (isset($changes['phone']) && strlen($changes['phone']) > 255 && DB::getDriverName() === 'mysql') {
            // MySQL cannot persist this invalid historical value; verify its storage boundary.
            $this->expectException(QueryException::class);
        }
        $this->contact->update($changes);
        $this->assertValidationFailure(fn () => $this->convert());
    }

    public function test_second_conversion_and_legacy_markers_are_rejected(): void
    {
        $lead = $this->convert();
        $this->assertValidationFailure(fn () => $this->convert());
        $this->assertValidationFailure(fn () => $this->contact->fresh()->update(['status' => 'nuevo', 'interaction_id' => null, 'converted_at' => null]));
        $legacy = ContactMessage::create(['first_name' => 'Historico', 'email' => 'legacy@example.test', 'message' => 'Original', 'source_id' => $this->source->id, 'status' => 'convertido']);
        $this->assertValidationFailure(fn () => $this->convert($legacy));
        $legacy = ContactMessage::create(['first_name' => 'Historico', 'email' => 'legacy2@example.test', 'message' => 'Original', 'source_id' => $this->source->id, 'status' => 'nuevo', 'converted_at' => now()]);
        $this->assertValidationFailure(fn () => $this->convert($legacy));
        $this->assertSame($lead->id, $this->contact->fresh()->interaction_id);
        $this->assertDatabaseCount('interactions', 1);
    }

    public function test_manual_status_cannot_simulate_conversion_or_forge_result(): void
    {
        $this->assertValidationFailure(fn () => $this->converter->updateStatus($this->contact, ['status' => 'convertido'], $this->manager));
        $this->assertValidationFailure(fn () => $this->contact->update(['status' => 'convertido']));
        foreach (['interaction_id', 'customer_id', 'source_id', 'status', 'notes'] as $field) {
            $this->assertDenied(fn () => $this->convert(data: [$field => 123]));
        }
        $this->actingAs($this->manager);
        Livewire::test(EditContactMessage::class, ['record' => $this->contact->id])->fillForm(['status' => 'convertido'])
            ->call('save')->assertHasFormErrors(['status']);
        $this->assertNull($this->contact->fresh()->interaction_id);
        $this->assertDatabaseCount('interactions', 0);
    }

    public function test_regular_status_management_and_conversion_error_are_visible(): void
    {
        $this->actingAs($this->manager);
        Livewire::test(ViewContactMessage::class, ['record' => $this->contact->id])->callAction('markAsResponded');
        $this->assertSame('respondido', $this->contact->fresh()->status);
        $this->assertNotNull($this->contact->fresh()->responded_at);
        $this->contact->update(['email' => 'invalid']);
        Livewire::test(ViewContactMessage::class, ['record' => $this->contact->id])
            ->callAction('convertToLead', ['service_id' => $this->service->id])->assertHasActionErrors()
            ->assertNotified('No se pudo convertir el contacto');
    }

    public function test_error_after_interaction_creation_rolls_everything_back(): void
    {
        ContactMessage::updating(function (ContactMessage $contact): void {
            if ($contact->isDirty('interaction_id')) {
                throw new \RuntimeException('Injected failure after creating Interaction');
            }
        });
        $before = $this->snapshot();
        try {
            $this->convert();
            $this->fail('Expected injected failure');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Injected failure after creating Interaction', $exception->getMessage());
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function test_converted_history_remains_readable_and_cannot_be_deleted_or_edited(): void
    {
        $this->convert();
        $this->actingAs($this->manager);
        $page = Livewire::test(ViewContactMessage::class, ['record' => $this->contact->id])->assertSee('Mensaje original');
        $page->assertActionHidden('edit');
        Livewire::test(EditContactMessage::class, ['record' => $this->contact->id])->assertForbidden();
        $this->assertFalse(Gate::forUser($this->manager)->allows('delete', $this->contact->fresh()));
    }

    public function test_database_constraints_preserve_unique_result_and_prevent_result_deletion(): void
    {
        $lead = $this->convert();
        $other = ContactMessage::create(['first_name' => 'Otra', 'email' => 'other@example.test', 'message' => 'Original', 'status' => 'nuevo']);
        $before = $this->snapshot();
        foreach ([
            fn () => DB::table('contact_messages')->where('id', $other->id)->update(['interaction_id' => $lead->id]),
            fn () => DB::table('interactions')->where('id', $lead->id)->delete(),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Expected database constraint');
            } catch (QueryException) {
                $this->assertSame($before, $this->snapshot());
            }
        }
    }

    public function test_missing_source_can_be_resolved_explicitly_from_the_panel(): void
    {
        $this->contact->update(['source_id' => null]);
        $this->actingAs($this->manager);
        Livewire::test(ViewContactMessage::class, ['record' => $this->contact->id])
            ->callAction('convertToLead', ['resolved_source_id' => $this->source->id, 'service_id' => $this->service->id])
            ->assertHasNoActionErrors()->assertNotified('Contacto convertido');
        $this->assertSame($this->source->id, Interaction::sole()->source_id);
        $this->assertNull($this->contact->fresh()->source_id);
    }

    public function test_historical_nullable_originals_and_long_message_are_preserved(): void
    {
        $this->contact->update(['first_name' => '  Historica  ', 'last_name' => null, 'phone' => null, 'custom_fields' => null, 'message' => str_repeat('x', 8000)]);
        $lead = $this->convert();
        $this->assertSame('  Historica  ', $lead->submitted_first_name);
        $this->assertNull($lead->submitted_last_name);
        $this->assertNull($lead->submitted_phone);
        $this->assertNull($lead->custom_fields);
        $this->assertSame(str_repeat('x', 8000), $lead->message);
    }

    public function test_customer_creation_still_requires_c2_permission(): void
    {
        $this->manager->roles()->first()->revokePermissionTo(CrmPermissions::CREATE_CUSTOMER);
        $this->assertDenied(fn () => $this->convert());
        $customer = Customer::create(['first_name' => 'Existing', 'email' => 'maria@example.test']);
        $this->assertSame($customer->id, $this->convert()->customer_id);
    }

    public function test_stale_edit_and_delete_cannot_remove_or_reopen_converted_history(): void
    {
        $stale = ContactMessage::findOrFail($this->contact->id);
        $this->convert();
        $this->assertDenied(fn () => $this->converter->updateStatus($stale, ['status' => 'nuevo'], $this->manager));
        $this->assertDenied(fn () => $this->converter->deleteUnconverted($stale, $this->manager));
        $this->assertDenied(fn () => $this->converter->deleteUnconverted($stale));
        $this->assertDatabaseCount('contact_messages', 1);
        $this->assertDatabaseCount('contact_message_events', 1);
    }

    public function test_existing_unconverted_delete_action_still_works(): void
    {
        $this->actingAs($this->manager);
        Livewire::test(EditContactMessage::class, ['record' => $this->contact->id])->callAction('delete')->assertHasNoActionErrors();
        $this->assertDatabaseMissing('contact_messages', ['id' => $this->contact->id]);
    }
}
