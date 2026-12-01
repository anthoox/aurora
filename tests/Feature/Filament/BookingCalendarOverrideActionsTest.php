<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Bookings\Pages\CreateBooking;
use App\Filament\Resources\Bookings\Pages\EditBooking;
use App\Filament\Resources\Bookings\Pages\ViewBooking;
use App\Filament\Resources\Interactions\Pages\ViewInteraction;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Service;
use App\Models\Source;
use App\Models\User;
use App\Services\BookingScheduler;
use App\Services\GoogleCalendarService;
use App\Support\CrmPermissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\Concerns\ConfiguresManualBookingCalendar;
use Tests\Concerns\CreatesCrmUsers;
use Tests\TestCase;

class BookingCalendarOverrideActionsTest extends TestCase
{
    use ConfiguresManualBookingCalendar;
    use CreatesCrmUsers;
    use RefreshDatabase;

    private User $admin;

    private Source $source;

    private Service $service;

    private Customer $customer;

    private BookingScheduler $scheduler;

    protected function setUp(): void
    {
        parent::setUp();
        // Keep calendar exception scenarios independent of the notice deadline.
        $this->travelTo(now()->startOfDay());
        $this->admin = $this->createCrmUser('admin');
        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->source = Source::create(['name' => 'Web', 'slug' => 'filament-override', 'api_token' => 'test', 'is_active' => true]);
        $this->configureManualBookingCalendar($this->source);
        $this->service = Service::create(['name' => 'Consulta']);
        $this->source->services()->attach($this->service, ['is_active' => true, 'duration_minutes' => 45]);
        $this->customer = Customer::create(['first_name' => 'Ana', 'email' => 'filament-override@example.test']);
        $calendar = Mockery::mock(GoogleCalendarService::class);
        $calendar->shouldReceive('createEventFromBooking')->andReturn('filament-override-event');
        $calendar->shouldReceive('updateEventFromBooking')->andReturnNull();
        $calendar->shouldReceive('deleteEvent')->andReturnNull();
        $this->app->instance(GoogleCalendarService::class, $calendar);
        $this->scheduler = app(BookingScheduler::class);
    }

    private function pending(?string $time = '21:10'): Booking
    {
        $start = $time === null ? null : now()->addDays(2)->setTimeFromTimeString($time);

        return $this->scheduler->createManual([
            'customer_id' => $this->customer->id, 'source_id' => $this->source->id, 'service_id' => $this->service->id,
            'status' => 'pendiente', 'starts_at' => $start, 'ends_at' => $start?->copy()->addMinutes(45),
        ], $this->admin)->fresh();
    }

    private function lead(): Interaction
    {
        return Interaction::create([
            'customer_id' => $this->customer->id, 'source_id' => $this->source->id,
            'service_id' => $this->service->id, 'status' => 'nuevo', 'message' => 'Solicitud original',
        ]);
    }

    private function overrideFields(): array
    {
        return ['authorize_calendar_override' => true, 'calendar_override_reason' => 'Acuerdo excepcional'];
    }

    private function scheduleFields(string $time = '21:10'): array
    {
        return ['booking_date' => now()->addDays(2)->toDateString(), 'start_time' => $time, 'duration_minutes' => 45];
    }

    public function test_confirmation_requires_explicit_choice_and_reason(): void
    {
        $booking = $this->pending();
        Livewire::test(ViewBooking::class, ['record' => $booking->id])
            ->mountAction('confirmRequest')
            ->assertActionDataSet(['authorize_calendar_override' => false])
            ->assertSchemaComponentVisible('authorize_calendar_override')
            ->assertSchemaComponentHidden('calendar_override_reason');
        Livewire::test(ViewBooking::class, ['record' => $booking->id])
            ->callAction('confirmRequest')->assertNotified('No se pudo guardar la reserva');
        Livewire::test(ViewBooking::class, ['record' => $booking->id])
            ->callAction('confirmRequest', data: ['authorize_calendar_override' => true])
            ->assertHasActionErrors(['calendar_override_reason' => 'required']);
        $this->assertSame('pendiente', $booking->fresh()->status);
        Livewire::test(ViewBooking::class, ['record' => $booking->id])
            ->callAction('confirmRequest', data: $this->overrideFields())->assertHasNoActionErrors();
        $this->assertSame('confirmada', $booking->fresh()->status);
        $this->assertSame('Acuerdo excepcional', $booking->events()->where('type', 'calendar_override')->sole()->metadata['reason']);
    }

    public function test_assigning_a_schedule_and_confirming_passes_the_override(): void
    {
        $booking = $this->pending(null);
        Livewire::test(ViewBooking::class, ['record' => $booking->id])
            ->callAction('scheduleAndConfirm', data: [...$this->scheduleFields(), ...$this->overrideFields()])
            ->assertHasNoActionErrors();
        $this->assertSame('confirmada', $booking->fresh()->status);
        $this->assertSame('schedule_and_confirm', $booking->events()->where('type', 'calendar_override')->sole()->metadata['operation']);
    }

    public function test_creation_conversion_and_schedule_confirmation_require_a_reason(): void
    {
        $fields = [...$this->scheduleFields(), 'authorize_calendar_override' => true];
        Livewire::test(CreateBooking::class)->fillForm([
            'customer_id' => $this->customer->id, 'source_id' => $this->source->id,
            'service_id' => $this->service->id, 'status' => 'confirmada', ...$fields,
        ])->call('create')->assertHasFormErrors(['calendar_override_reason' => 'required']);

        Livewire::test(ViewInteraction::class, ['record' => $this->lead()->id])
            ->callAction('createBooking', data: ['status' => 'confirmada', ...$fields])
            ->assertHasActionErrors(['calendar_override_reason' => 'required']);

        $booking = $this->pending(null);
        Livewire::test(ViewBooking::class, ['record' => $booking->id])
            ->callAction('scheduleAndConfirm', data: $fields)
            ->assertHasActionErrors(['calendar_override_reason' => 'required']);

        $this->assertSame('pendiente', $booking->fresh()->status);
        $this->assertNull($booking->fresh()->starts_at);
        $this->assertSame(1, Booking::count());
        $this->assertDatabaseMissing('booking_events', ['type' => 'calendar_override']);
    }

    public function test_a_reason_does_not_allow_a_filament_confirmation_to_overlap(): void
    {
        $this->scheduler->confirm($this->pending(), $this->admin, 'Primera reserva');
        $overlapping = $this->pending('21:25');
        Livewire::test(ViewBooking::class, ['record' => $overlapping->id])
            ->callAction('confirmRequest', data: $this->overrideFields())
            ->assertNotified('No se pudo guardar la reserva');

        $this->assertSame('pendiente', $overlapping->fresh()->status);
        $this->assertSame(0, $overlapping->events()->where('type', 'calendar_override')->count());
    }

    public function test_direct_creation_of_a_confirmed_booking_passes_the_override(): void
    {
        Livewire::test(CreateBooking::class)
            ->assertFormSet(['status' => 'pendiente', 'authorize_calendar_override' => false])
            ->assertFormFieldHidden('authorize_calendar_override')
            ->fillForm([
                'customer_id' => $this->customer->id, 'source_id' => $this->source->id, 'service_id' => $this->service->id,
                'status' => 'confirmada', ...$this->scheduleFields(), ...$this->overrideFields(),
            ])->call('create')->assertHasNoFormErrors();
        $booking = Booking::sole();
        $this->assertSame('confirmada', $booking->status);
        $this->assertSame('create', $booking->events()->where('type', 'calendar_override')->sole()->metadata['operation']);
    }

    public function test_interaction_conversion_passes_the_override_and_preserves_the_lead(): void
    {
        $lead = $this->lead();
        Livewire::test(ViewInteraction::class, ['record' => $lead->id])
            ->mountAction('createBooking')->assertActionDataSet(['authorize_calendar_override' => false])
            ->assertSchemaComponentHidden('authorize_calendar_override');
        Livewire::test(ViewInteraction::class, ['record' => $lead->id])
            ->callAction('createBooking', data: ['status' => 'confirmada', ...$this->scheduleFields(), ...$this->overrideFields()])
            ->assertHasNoActionErrors();
        $booking = $lead->bookings()->sole();
        $this->assertSame('confirmada', $booking->status);
        $this->assertSame('create_from_interaction', $booking->events()->where('type', 'calendar_override')->sole()->metadata['operation']);
        $this->assertSame('Solicitud original', $lead->fresh()->message);
    }

    public function test_editing_and_reprogramming_never_preloads_or_reuses_authorization(): void
    {
        $booking = $this->scheduler->confirm($this->pending(), $this->admin, 'Autorización anterior')->fresh();
        $page = Livewire::test(EditBooking::class, ['record' => $booking->id])
            ->assertFormSet(['authorize_calendar_override' => false, 'calendar_override_reason' => null])
            ->fillForm([...$this->scheduleFields('22:10'), ...$this->overrideFields()])
            ->call('save')->assertHasNoFormErrors()
            ->assertFormSet(['authorize_calendar_override' => false, 'calendar_override_reason' => null]);
        $this->assertSame('22:10', $booking->fresh()->starts_at->format('H:i'));
        $this->assertSame(2, $booking->events()->where('type', 'calendar_override')->count());
        $page->fillForm($this->scheduleFields('23:10'))->call('save')->assertNotified('No se pudo guardar la reserva');
        $this->assertSame('22:10', $booking->fresh()->starts_at->format('H:i'));
        $page->fillForm($this->overrideFields())->call('save')->assertHasNoFormErrors();
        $this->assertSame('23:10', $booking->fresh()->starts_at->format('H:i'));
        $this->assertSame(3, $booking->events()->where('type', 'calendar_override')->count());
        Livewire::test(EditBooking::class, ['record' => $booking->id])
            ->assertFormSet(['authorize_calendar_override' => false, 'calendar_override_reason' => null]);
    }

    public static function restrictedRoles(): iterable
    {
        yield 'manager' => ['manager'];
        yield 'operator' => ['operator'];
    }

    #[DataProvider('restrictedRoles')]
    public function test_fields_are_hidden_without_permission_in_forms_and_actions(string $role): void
    {
        $this->actingAs(User::factory()->create()->assignRole($role));
        $booking = $this->pending();
        Livewire::test(CreateBooking::class)->fillForm(['status' => 'confirmada'])
            ->assertFormFieldHidden('authorize_calendar_override')->assertFormFieldHidden('calendar_override_reason');
        if ($role === 'manager') {
            Livewire::test(ViewBooking::class, ['record' => $booking->id])->mountAction('confirmRequest')
                ->assertSchemaComponentHidden('authorize_calendar_override')->assertSchemaComponentHidden('calendar_override_reason');
            Livewire::test(EditBooking::class, ['record' => $booking->id])->fillForm(['status' => 'confirmada'])
                ->assertFormFieldHidden('authorize_calendar_override');
        } else {
            Livewire::test(ViewBooking::class, ['record' => $booking->id])
                ->assertActionHidden('confirmRequest')->assertActionHidden('scheduleAndConfirm');
        }
        Livewire::test(ViewInteraction::class, ['record' => $this->lead()->id])->mountAction('createBooking')
            ->fillForm(['status' => 'confirmada'])->assertSchemaComponentHidden('authorize_calendar_override');
    }

    public function test_a_forged_hidden_override_is_rejected_on_the_server(): void
    {
        $booking = $this->pending();
        $this->actingAs(User::factory()->create()->assignRole('manager'));
        $before = $booking->getAttributes();
        Livewire::test(ViewBooking::class, ['record' => $booking->id])
            ->callAction('confirmRequest', data: $this->overrideFields())->assertForbidden();
        $this->assertSame($before, $booking->fresh()->getAttributes());
        $this->assertSame(0, $booking->events()->where('type', 'calendar_override')->count());
    }

    public function test_revoked_permission_after_opening_the_modal_is_rechecked(): void
    {
        $booking = $this->pending();
        $page = Livewire::test(ViewBooking::class, ['record' => $booking->id])
            ->mountAction('confirmRequest')->fillForm($this->overrideFields());
        Role::findByName('admin', 'web')->revokePermissionTo(CrmPermissions::OVERRIDE_BOOKING_CALENDAR);
        $page->callMountedAction()->assertForbidden();
        $this->assertSame('pendiente', $booking->fresh()->status);
        $this->assertSame(0, $booking->events()->where('type', 'calendar_override')->count());
    }

    public function test_disabled_override_ignores_a_stale_reason_and_rejects_unnecessary_exceptions(): void
    {
        $booking = $this->pending('10:00');
        Livewire::test(ViewBooking::class, ['record' => $booking->id])->callAction('confirmRequest', data: [
            'authorize_calendar_override' => true, 'calendar_override_reason' => 'Innecesaria',
        ])->assertNotified('No se pudo guardar la reserva');
        Livewire::test(ViewBooking::class, ['record' => $booking->id])->callAction('confirmRequest', data: [
            'authorize_calendar_override' => false, 'calendar_override_reason' => 'No debe autorizar',
        ])->assertHasNoActionErrors();
        $this->assertSame('confirmada', $booking->fresh()->status);
        $this->assertSame(0, $booking->events()->where('type', 'calendar_override')->count());
    }

    public function test_pending_and_cancellation_flows_ignore_stale_override_state(): void
    {
        $booking = $this->pending();
        Livewire::test(EditBooking::class, ['record' => $booking->id])->fillForm([
            'notes' => 'Propuesta pendiente', ...$this->overrideFields(),
        ])->call('save')->assertHasNoFormErrors();
        $this->assertSame('pendiente', $booking->fresh()->status);
        $confirmed = $this->scheduler->confirm($booking->fresh(), $this->admin, 'Confirmación excepcional')->fresh();
        Livewire::test(EditBooking::class, ['record' => $confirmed->id])->fillForm([
            'status' => 'cancelada', ...$this->overrideFields(),
        ])->call('save')->assertHasNoFormErrors();
        $this->assertSame('cancelada', $booking->fresh()->status);
        $this->assertSame(1, $booking->events()->where('type', 'calendar_override')->count());
    }

    public function test_live_status_changes_clear_the_choice_and_reason(): void
    {
        Livewire::test(CreateBooking::class)->fillForm(['status' => 'confirmada', ...$this->overrideFields()])
            ->set('data.status', 'pendiente')
            ->assertFormSet(['authorize_calendar_override' => false, 'calendar_override_reason' => null]);
    }

    public function test_notes_only_edits_hide_the_exception_and_ignore_an_unfinished_choice(): void
    {
        $booking = $this->scheduler->confirm($this->pending(), $this->admin, 'Autorización inicial')->fresh();
        Livewire::test(EditBooking::class, ['record' => $booking->id])
            ->assertFormFieldHidden('authorize_calendar_override')
            ->fillForm(['notes' => 'Solo notas', 'authorize_calendar_override' => true, 'calendar_override_reason' => null])
            ->assertFormFieldHidden('calendar_override_reason')
            ->call('save')->assertHasNoFormErrors();

        $this->assertSame('Solo notas', $booking->fresh()->notes);
        $this->assertSame(1, $booking->events()->where('type', 'calendar_override')->count());
    }

    public function test_a_manager_can_edit_notes_and_cancel_an_exceptional_booking_without_override_permission(): void
    {
        $booking = $this->scheduler->confirm($this->pending(), $this->admin, 'Autorización inicial')->fresh();
        $this->actingAs(User::factory()->create()->assignRole('manager'));
        Livewire::test(EditBooking::class, ['record' => $booking->id])
            ->assertFormFieldHidden('authorize_calendar_override')
            ->fillForm(['notes' => 'Seguimiento sin reprogramar'])
            ->call('save')->assertHasNoFormErrors();
        Livewire::test(EditBooking::class, ['record' => $booking->id])
            ->fillForm(['status' => 'cancelada'])
            ->assertFormFieldHidden('calendar_override_reason')
            ->call('save')->assertHasNoFormErrors();

        $this->assertSame('cancelada', $booking->fresh()->status);
        $this->assertSame('Seguimiento sin reprogramar', $booking->fresh()->notes);
        $this->assertSame(1, $booking->events()->where('type', 'calendar_override')->count());
    }

    public function test_reverting_a_schedule_change_does_not_request_an_exception(): void
    {
        $booking = $this->scheduler->confirm($this->pending(), $this->admin, 'Autorización inicial')->fresh();
        Livewire::test(EditBooking::class, ['record' => $booking->id])
            ->fillForm($this->scheduleFields('22:10'))
            ->assertFormFieldVisible('authorize_calendar_override')
            ->fillForm(['authorize_calendar_override' => true])
            ->assertFormFieldVisible('calendar_override_reason')
            ->fillForm($this->scheduleFields())
            ->assertFormFieldHidden('authorize_calendar_override')
            ->assertFormFieldHidden('calendar_override_reason')
            ->call('save')->assertHasNoFormErrors();

        $this->assertSame('21:10', $booking->fresh()->starts_at->format('H:i'));
        $this->assertSame(1, $booking->events()->where('type', 'calendar_override')->count());
    }

    public function test_history_is_visible_read_only_and_escapes_the_reason(): void
    {
        $booking = $this->pending();
        $unsafe = '<script>alert("historial")</script>';
        Livewire::test(ViewBooking::class, ['record' => $booking->id])->assertDontSee('Excepciones de calendario');
        $booking = $this->scheduler->confirm($booking, $this->admin, $unsafe)->fresh();
        $before = DB::table('booking_events')->where('booking_id', $booking->id)->orderBy('id')->get()->toJson();
        $reader = User::factory()->create()->assignRole('operator');
        $this->actingAs($reader);
        Livewire::test(ViewBooking::class, ['record' => $booking->id])
            ->assertSee('Excepciones de calendario')->assertSee($this->admin->name)
            ->assertSee('Responsable')->assertSee('Motivo')->assertSee('Operación')
            ->assertSee('Confirmación')->assertSee('Inicio anterior')->assertSee('Nuevo inicio')
            ->assertSee($booking->starts_at->format('d/m/Y H:i'))
            ->assertSee(e($unsafe), escape: false)->assertDontSee($unsafe, escape: false);
        $this->assertSame($before, DB::table('booking_events')->where('booking_id', $booking->id)->orderBy('id')->get()->toJson());
    }

    public function test_histories_and_form_fields_never_include_another_bookings_authorization(): void
    {
        $booking = $this->scheduler->confirm($this->pending(), $this->admin, 'Solo esta reserva')->fresh();
        $other = $this->pending('23:10');
        Livewire::test(ViewBooking::class, ['record' => $other->id])->assertDontSee('Solo esta reserva');
        Livewire::test(EditBooking::class, ['record' => $booking->id])
            ->assertFormSet(['authorize_calendar_override' => false, 'calendar_override_reason' => null]);
    }
}
