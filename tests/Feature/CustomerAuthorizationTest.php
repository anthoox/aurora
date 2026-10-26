<?php

namespace Tests\Feature;

use App\Filament\Resources\Customers\Pages\CreateCustomer;
use App\Filament\Resources\Customers\Pages\EditCustomer;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Service;
use App\Models\Source;
use App\Models\User;
use App\Services\BookingScheduler;
use App\Services\CustomerManager;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesCrmUsers;
use Tests\TestCase;

class CustomerAuthorizationTest extends TestCase
{
    use CreatesCrmUsers;
    use RefreshDatabase;

    private CustomerManager $customers;

    private User $manager;

    private Customer $customer;

    private Source $source;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->manager = $this->createCrmUser('manager');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->customers = app(CustomerManager::class);
        $this->customer = Customer::create([
            'first_name' => 'Maria', 'last_name' => 'Garcia', 'email' => 'maria@example.test',
            'phone' => '600111222', 'internal_notes' => 'Notas originales',
        ])->fresh();
        $this->source = Source::create(['name' => 'Web', 'slug' => 'web', 'api_token' => 'token', 'is_active' => true]);
        $this->service = Service::create(['name' => 'Consulta']);
        $this->source->services()->attach($this->service, ['is_active' => true, 'duration_minutes' => 45]);
        $lead = Interaction::create([
            'customer_id' => $this->customer->id, 'source_id' => $this->source->id,
            'service_id' => $this->service->id, 'status' => 'nuevo',
            'submitted_first_name' => 'Identidad original', 'message' => 'Solicitud original',
        ]);
        app(BookingScheduler::class)->createFromInteraction($lead, ['status' => 'pendiente'], $this->manager);
    }

    private function snapshot(bool $includeCustomers = true): array
    {
        $result = [];
        $tables = ['interactions', 'bookings', 'interaction_events', 'booking_events', 'notifications'];
        foreach ($includeCustomers ? ['customers', ...$tables] : $tables as $table) {
            $result[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        }

        return $result;
    }

    private function denied(callable $operation): void
    {
        $before = $this->snapshot();
        try {
            $operation();
            $this->fail('Expected authorization denial');
        } catch (AuthorizationException $exception) {
            $this->assertSame($before, $this->snapshot());
        }
    }

    private function notesAction(): TestAction
    {
        return TestAction::make('editNotes')->schemaComponent('customer_notes');
    }

    public static function roles(): iterable
    {
        yield 'admin' => ['admin', true];
        yield 'manager' => ['manager', true];
        yield 'operator' => ['operator', false];
        yield 'no role' => [null, false];
    }

    #[DataProvider('roles')]
    public function test_manual_service_creation_update_and_deletion_matrix(?string $role, bool $privileged): void
    {
        $actor = $role ? $this->createCrmUser($role) : User::factory()->create();
        $newData = ['first_name' => 'Nueva', 'last_name' => 'Ficha', 'email' => 'nueva@example.test', 'phone' => '+34 600 333 444', 'internal_notes' => 'Nota nueva'];
        if ($privileged) {
            $related = $this->snapshot(false);
            $created = $this->customers->createManual($newData, $actor);
            $this->assertSame('nueva@example.test', $created->email);
            $updated = $this->customers->updateManual($this->customer, [
                'first_name' => 'Maria actualizada', 'last_name' => 'Lopez', 'email' => 'actualizada@example.test',
                'phone' => '600444555', 'internal_notes' => 'Actualizada',
            ], $actor);
            $this->assertSame('Maria actualizada', $updated->first_name);
            $this->assertSame('Lopez', $updated->last_name);
            $this->assertSame('actualizada@example.test', $updated->email);
            $this->assertSame('600444555', $updated->phone);
            $this->customers->updateManual($updated, ['internal_notes' => 'Solo notas'], $actor);
            $this->assertSame('Solo notas', $updated->fresh()->internal_notes);
            $this->assertSame('actualizada@example.test', $updated->fresh()->email);
            $this->assertSame($related, $this->snapshot(false));
        } else {
            $this->denied(fn () => $this->customers->createManual($newData, $actor));
            foreach (['first_name' => 'Cambio', 'last_name' => 'Cambio', 'email' => 'otra@example.test', 'phone' => '999', 'internal_notes' => 'Cambio'] as $field => $value) {
                $this->denied(fn () => $this->customers->updateManual($this->customer, [$field => $value], $actor));
            }
        }
        $this->denied(fn () => $this->customers->deleteManual($this->customer, $actor));
    }

    #[DataProvider('roles')]
    public function test_pages_and_notes_action_follow_the_same_matrix(?string $role, bool $privileged): void
    {
        $actor = $role ? $this->createCrmUser($role) : User::factory()->create();
        $this->actingAs($actor);
        if ($role === null) {
            $this->get('/admin/customers')->assertForbidden();
            Livewire::test(ViewCustomer::class, ['record' => $this->customer->id])->assertForbidden();
            Livewire::test(EditCustomer::class, ['record' => $this->customer->id])->assertForbidden();
            Livewire::test(CreateCustomer::class)->assertForbidden();

            return;
        }
        Livewire::test(ListCustomers::class)->assertCanSeeTableRecords([$this->customer]);
        $view = Livewire::test(ViewCustomer::class, ['record' => $this->customer->id])->assertSee('Notas originales');
        if (! $privileged) {
            $before = $this->snapshot();
            $view->assertActionDoesNotExist($this->notesAction())
                ->call('mountAction', 'editNotes', [], ['schemaComponent' => 'infolist.customer_notes'])
                ->call('callMountedAction', ['internal_notes' => 'Manipulada']);
            Livewire::test(EditCustomer::class, ['record' => $this->customer->id])->assertForbidden();
            Livewire::test(CreateCustomer::class)->assertForbidden();
            $this->assertSame($before, $this->snapshot());

            return;
        }
        $related = $this->snapshot(false);
        $view->callAction($this->notesAction(), data: ['internal_notes' => 'Notas del panel'])->assertHasNoActionErrors();
        $this->assertSame('Notas del panel', $this->customer->fresh()->internal_notes);
        Livewire::test(EditCustomer::class, ['record' => $this->customer->id])
            ->assertActionDoesNotExist('delete')
            ->fillForm(['first_name' => 'Nombre desde panel', 'phone' => '600777888'])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame('Nombre desde panel', $this->customer->fresh()->first_name);
        $this->assertSame('600777888', $this->customer->fresh()->phone);
        Livewire::test(CreateCustomer::class)->fillForm(['first_name' => 'Nuevo panel', 'email' => 'panel@example.test'])
            ->call('create')->assertHasNoFormErrors();
        $this->assertDatabaseHas('customers', ['email' => 'panel@example.test']);
        $this->assertSame($related, $this->snapshot(false));
    }

    public function test_missing_actor_and_forged_fields_are_denied_even_with_a_manager_session(): void
    {
        $this->actingAs($this->manager);
        $this->denied(fn () => $this->customers->createManual(['first_name' => 'Nueva', 'email' => 'nueva@example.test']));
        $this->denied(fn () => $this->customers->updateManual($this->customer, ['internal_notes' => 'Cambio']));
        $this->denied(fn () => $this->customers->deleteManual($this->customer));
        foreach (['id', 'metadata', 'customer_id', 'bookings', 'interactions', 'role', 'actor', 'system'] as $field) {
            $this->denied(fn () => $this->customers->updateManual($this->customer, ['internal_notes' => 'Cambio', $field => 1], $this->manager));
        }
    }

    public function test_revoked_actor_is_rechecked_when_notes_action_executes(): void
    {
        $this->actingAs($this->manager);
        $page = Livewire::test(ViewCustomer::class, ['record' => $this->customer->id])->mountAction($this->notesAction());
        $before = $this->snapshot();
        $this->manager->removeRole('manager');
        $page->call('callMountedAction');
        $this->assertSame($before, $this->snapshot());
        $this->denied(fn () => $this->customers->updateManual($this->customer, ['internal_notes' => 'Cambio'], $this->manager));
    }

    public function test_validation_preserves_unique_email_and_does_not_clear_omitted_fields(): void
    {
        $this->customers->createManual(['first_name' => 'Otra', 'email' => 'otra@example.test'], $this->manager);
        $before = $this->snapshot();
        foreach ([['email' => 'otra@example.test'], ['first_name' => ''], ['phone' => str_repeat('1', 256)]] as $changes) {
            try {
                $this->customers->updateManual($this->customer, $changes, $this->manager);
                $this->fail('Expected validation failure');
            } catch (ValidationException $exception) {
                $this->assertSame($before, $this->snapshot());
            }
        }
        $this->customers->updateManual($this->customer, ['email' => $this->customer->email, 'internal_notes' => null], $this->manager);
        $this->assertSame('Maria', $this->customer->fresh()->first_name);
        $this->assertSame('600111222', $this->customer->fresh()->phone);
        $this->assertNull($this->customer->fresh()->internal_notes);
    }

    public function test_guest_cannot_access_customer_pages(): void
    {
        $this->get('/admin/customers')->assertRedirect('/admin/login');
        $this->get('/admin/customers/'.$this->customer->id)->assertRedirect('/admin/login');
    }

    public function test_legacy_token_endpoint_keeps_email_and_phone_matching_and_overwrites(): void
    {
        $this->customer->update(['metadata' => json_encode(['original' => true])]);
        $this->withHeader('X-Aurora-Token', 'token')->postJson('/api/v1/leads', [
            'email' => 'maria@example.test', 'first_name' => 'Nombre por email', 'last_name' => 'Nuevo apellido', 'phone' => '600333444',
        ])->assertCreated()->assertJsonPath('is_recurrent_customer', true);
        $this->assertSame('Nombre por email', $this->customer->fresh()->first_name);
        $this->assertSame('600333444', $this->customer->fresh()->phone);
        $this->assertNull($this->customer->fresh()->metadata);
        $this->withHeader('X-Aurora-Token', 'token')->postJson('/api/v1/leads', [
            'email' => 'distinto@example.test', 'first_name' => 'Nombre por telefono', 'phone' => '600333444',
        ])->assertCreated()->assertJsonPath('is_recurrent_customer', true);
        $this->assertSame('Nombre por telefono', $this->customer->fresh()->first_name);
        $this->assertSame('maria@example.test', $this->customer->fresh()->email);
        $this->assertNull($this->customer->fresh()->last_name);
        $this->assertDatabaseCount('customers', 1);
    }

    public function test_contact_and_booking_token_endpoints_keep_existing_customer_unchanged(): void
    {
        $before = $this->customer->getRawOriginal();
        $identity = ['first_name' => 'Otro nombre', 'email' => $this->customer->email, 'phone' => '999999999'];
        $this->withHeader('Idempotency-Key', (string) Str::uuid())->withHeader('X-Aurora-Token', 'token')->postJson('/api/contact-messages', [...$identity, 'message' => 'Consulta'])
            ->assertCreated();
        $this->postJson('/api/bookings', [...$identity, 'service_id' => $this->service->id, 'booking_mode' => 'request_only'])
            ->assertCreated();
        $this->assertSame($before, $this->customer->fresh()->getRawOriginal());
    }
}
