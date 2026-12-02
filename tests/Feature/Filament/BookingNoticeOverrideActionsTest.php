<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Bookings\Pages\CreateBooking;
use App\Filament\Resources\Bookings\Pages\EditBooking;
use App\Filament\Resources\Bookings\Pages\ViewBooking;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\Service;
use App\Models\Source;
use App\Models\User;
use App\Services\BookingScheduler;
use App\Services\BookingSettingsService;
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

class BookingNoticeOverrideActionsTest extends TestCase
{
    use ConfiguresManualBookingCalendar;
    use CreatesCrmUsers;
    use RefreshDatabase;

    private User $admin;

    private Booking $booking;

    private BookingScheduler $scheduler;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2030, 1, 10)->setTime(10, 0));
        $this->admin = $this->createCrmUser('admin');
        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $source = Source::create(['name' => 'Web', 'slug' => 'filament-notice', 'api_token' => 'filament-notice', 'is_active' => true]);
        $this->configureManualBookingCalendar($source);
        $service = Service::create(['name' => 'Consulta']);
        $source->services()->attach($service, ['is_active' => true, 'duration_minutes' => 45]);
        $calendar = Mockery::mock(GoogleCalendarService::class);
        $calendar->shouldReceive('createEventFromBooking')->andReturn('test-event');
        $calendar->shouldReceive('updateEventFromBooking')->andReturnNull();
        $calendar->shouldReceive('deleteEvent')->andReturnNull();
        $this->app->instance(GoogleCalendarService::class, $calendar);
        $this->scheduler = app(BookingScheduler::class);
        $customer = Customer::create(['first_name' => 'Ana', 'email' => 'filament-notice@example.test']);
        $this->booking = $this->scheduler->createManual([
            'customer_id' => $customer->id, 'source_id' => $source->id, 'service_id' => $service->id,
            'status' => 'confirmada', 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addMinutes(45),
        ], $this->admin)->fresh();
    }

    private function schedule(string $time = '11:00'): array
    {
        return ['booking_date' => now()->addDays(3)->toDateString(), 'start_time' => $time, 'duration_minutes' => 45];
    }

    private function authorization(): array
    {
        return ['authorize_notice_override' => true, 'notice_override_reason' => 'Urgencia acordada'];
    }

    public static function operations(): iterable
    {
        yield ['reschedule'];
        yield ['cancel'];
    }

    #[DataProvider('operations')]
    public function test_explicit_choice_reason_warning_and_audit(string $operation): void
    {
        $fields = $operation === 'cancel' ? ['status' => 'cancelada'] : $this->schedule();
        $page = Livewire::test(EditBooking::class, ['record' => $this->booking->id])
            ->assertFormSet(['authorize_notice_override' => false, 'notice_override_reason' => null])
            ->assertFormFieldHidden('authorize_notice_override')
            ->fillForm($fields)
            ->assertFormFieldVisible('authorize_notice_override')
            ->assertFormFieldHidden('notice_override_reason')
            ->assertSee('Se incumple el plazo configurado de 48 horas')
            ->call('save')->assertNotified('No se pudo guardar la reserva');
        $page->fillForm(['authorize_notice_override' => true])
            ->assertFormFieldVisible('notice_override_reason')
            ->call('save')->assertHasFormErrors(['notice_override_reason' => 'required']);
        $page->fillForm($this->authorization())->call('save')->assertHasNoFormErrors()
            ->assertFormSet(['authorize_notice_override' => false, 'notice_override_reason' => null]);
        $event = $this->booking->events()->where('type', 'notice_override')->sole();
        $this->assertSame($this->admin->id, $event->user_id);
        $this->assertSame('Urgencia acordada', $event->metadata['reason']);
        $this->assertSame($operation, $event->metadata['operation']);
    }

    public function test_no_reuse_after_save_or_reopening_and_notes_do_not_need_authorization(): void
    {
        $page = Livewire::test(EditBooking::class, ['record' => $this->booking->id])
            ->fillForm(['booking_date' => now()->addDay()->toDateString(), 'start_time' => '11:00', ...$this->authorization()])
            ->call('save')->assertHasNoFormErrors();
        $page->fillForm(['start_time' => '12:00'])->call('save')->assertNotified('No se pudo guardar la reserva');
        $this->assertSame('11:00', $this->booking->fresh()->starts_at->format('H:i'));
        Livewire::test(EditBooking::class, ['record' => $this->booking->id])
            ->assertFormSet(['authorize_notice_override' => false, 'notice_override_reason' => null])
            ->fillForm(['notes' => 'Solo seguimiento', 'authorize_notice_override' => true, 'notice_override_reason' => null])
            ->assertFormFieldHidden('authorize_notice_override')->assertFormFieldHidden('notice_override_reason')
            ->assertDontSee('Se incumple el plazo configurado')
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame('Solo seguimiento', $this->booking->fresh()->notes);
        $this->assertSame(1, $this->booking->events()->where('type', 'notice_override')->count());
    }

    #[DataProvider('operations')]
    public function test_unauthorized_controls_are_hidden_and_forged_authorization_is_denied(string $operation): void
    {
        $manager = User::factory()->create()->assignRole('manager');
        $this->assertFalse($manager->checkPermissionTo(CrmPermissions::OVERRIDE_BOOKING_NOTICE));
        $this->actingAs($manager);
        $before = $this->booking->getAttributes();
        $events = $this->booking->events()->orderBy('id')->get()->toJson();
        $fields = $operation === 'cancel' ? ['status' => 'cancelada'] : $this->schedule();
        $page = Livewire::test(EditBooking::class, ['record' => $this->booking->id])->fillForm($fields)
            ->assertFormFieldHidden('authorize_notice_override')->assertFormFieldHidden('notice_override_reason')
            ->assertSee('Se incumple el plazo configurado de 48 horas')
            ->call('save')->assertHasErrors([$operation === 'cancel' ? 'status' : 'start_time'])
            ->assertNotified('No se pudo guardar la reserva');
        $this->assertSame($before, $this->booking->fresh()->getAttributes());
        $page->fillForm($this->authorization())->call('save')->assertForbidden();
        $this->assertSame($before, $this->booking->fresh()->getAttributes());
        $this->assertSame($events, $this->booking->events()->orderBy('id')->get()->toJson());
        Livewire::test(EditBooking::class, ['record' => $this->booking->id])
            ->fillForm(['notes' => 'Seguimiento del manager'])->call('save')->assertHasNoFormErrors();
    }

    public function test_revocation_after_opening_is_enforced(): void
    {
        $page = Livewire::test(EditBooking::class, ['record' => $this->booking->id])
            ->fillForm([...$this->schedule(), ...$this->authorization()]);
        Role::findByName('admin')->revokePermissionTo(CrmPermissions::OVERRIDE_BOOKING_NOTICE);
        $page->call('save')->assertForbidden();
        $this->assertSame(0, $this->booking->events()->where('type', 'notice_override')->count());
    }

    public function test_both_exceptions_have_independent_reasons_and_can_be_combined(): void
    {
        $page = Livewire::test(EditBooking::class, ['record' => $this->booking->id])
            ->fillForm([...$this->schedule('22:00'), ...$this->authorization(), 'authorize_calendar_override' => true])
            ->call('save')->assertHasFormErrors(['calendar_override_reason' => 'required']);
        $page->fillForm(['calendar_override_reason' => 'Horario extraordinario'])->call('save')->assertHasNoFormErrors()
            ->assertFormSet(['authorize_calendar_override' => false, 'calendar_override_reason' => null,
                'authorize_notice_override' => false, 'notice_override_reason' => null]);
        $this->assertSame('Urgencia acordada', $this->booking->events()->where('type', 'notice_override')->sole()->metadata['reason']);
        $this->assertSame('Horario extraordinario', $this->booking->events()->where('type', 'calendar_override')->sole()->metadata['reason']);
    }

    public function test_disabling_and_status_changes_clear_the_notice_reason(): void
    {
        Livewire::test(EditBooking::class, ['record' => $this->booking->id])
            ->fillForm([...$this->schedule(), ...$this->authorization()])
            ->set('data.authorize_notice_override', false)
            ->assertFormSet(['notice_override_reason' => null])
            ->fillForm($this->authorization())->set('data.status', 'cancelada')
            ->assertFormSet(['authorize_notice_override' => false, 'notice_override_reason' => null]);
    }

    public function test_reverting_changes_hides_controls_and_ignores_an_unfinished_choice(): void
    {
        Livewire::test(EditBooking::class, ['record' => $this->booking->id])
            ->fillForm([...$this->schedule(), 'authorize_notice_override' => true])
            ->fillForm(['booking_date' => $this->booking->starts_at->toDateString(), 'start_time' => '10:00'])
            ->assertFormFieldHidden('authorize_notice_override')->assertFormFieldHidden('notice_override_reason')
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame(0, $this->booking->events()->where('type', 'notice_override')->count());
    }

    public function test_unnecessary_exception_is_rejected_and_disabled_choice_ignores_stale_reason(): void
    {
        app(BookingSettingsService::class)->update($this->admin, ['reschedule_notice_hours' => 0, 'cancellation_notice_hours' => 48]);
        $page = Livewire::test(EditBooking::class, ['record' => $this->booking->id])
            ->fillForm([...$this->schedule(), ...$this->authorization()])
            ->assertDontSee('Se incumple el plazo configurado')
            ->call('save')->assertNotified('No se pudo guardar la reserva');
        $page->fillForm(['authorize_notice_override' => false, 'notice_override_reason' => 'No autoriza'])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame(0, $this->booking->events()->where('type', 'notice_override')->count());
    }

    public function test_time_and_policy_are_rechecked_after_opening(): void
    {
        app(BookingSettingsService::class)->update($this->admin, ['reschedule_notice_hours' => 12, 'cancellation_notice_hours' => 48]);
        $page = Livewire::test(EditBooking::class, ['record' => $this->booking->id])->fillForm($this->schedule());
        app(BookingSettingsService::class)->update($this->admin, ['reschedule_notice_hours' => 24, 'cancellation_notice_hours' => 48]);
        $page->call('save')->assertHasNoFormErrors(); // Equality remains allowed.
        $booking = $this->booking->fresh();
        $page = Livewire::test(EditBooking::class, ['record' => $booking->id])->fillForm(['start_time' => '12:00']);
        $this->travelTo($booking->starts_at->copy()->subHours(24)->addSecond());
        $page->call('save')->assertNotified('No se pudo guardar la reserva');
        $this->assertSame('11:00', $booking->fresh()->starts_at->format('H:i'));
    }

    public function test_pending_and_create_flows_do_not_require_or_pass_notice_controls(): void
    {
        Livewire::test(CreateBooking::class)
            ->assertFormFieldHidden('authorize_notice_override')->assertFormFieldHidden('notice_override_reason')
            ->fillForm(['customer_id' => $this->booking->customer_id, 'source_id' => $this->booking->source_id,
                'service_id' => $this->booking->service_id, ...$this->schedule()])
            ->call('create')->assertHasNoFormErrors();
        $pending = Booking::where('status', 'pendiente')->sole();
        Livewire::test(EditBooking::class, ['record' => $pending->id])
            ->fillForm(['status' => 'cancelada', ...$this->authorization()])
            ->assertFormFieldHidden('authorize_notice_override')->call('save')->assertHasNoFormErrors();
        $this->assertSame('cancelada', $pending->fresh()->status);
    }

    #[DataProvider('operations')]
    public function test_notice_choice_cannot_bypass_ordinary_permissions(string $operation): void
    {
        Role::findByName('admin')->revokePermissionTo($operation === 'cancel' ? CrmPermissions::CANCEL_BOOKING : CrmPermissions::RESCHEDULE_BOOKING);
        $page = Livewire::test(EditBooking::class, ['record' => $this->booking->id]);
        if ($operation === 'cancel') {
            // Bypass the select options to verify the server's ordinary authorization.
            $page->set('data.status', 'cancelada');
        } else {
            $page->fillForm($this->schedule());
        }
        $page->fillForm($this->authorization())->call('save');
        $this->assertSame('confirmada', $this->booking->fresh()->status);
        $this->assertSame('10:00', $this->booking->fresh()->starts_at->format('H:i'));
        $this->assertSame(0, $this->booking->events()->where('type', 'notice_override')->count());
    }

    public function test_overlap_is_rejected_even_with_both_choices(): void
    {
        $other = $this->booking->replicate();
        $other->customer_id = Customer::create(['first_name' => 'Otra', 'email' => 'other-notice@example.test'])->id;
        $other->starts_at = now()->addDays(3)->setTime(22, 0);
        $other->ends_at = $other->starts_at->copy()->addMinutes(45);
        $other->save();
        Livewire::test(EditBooking::class, ['record' => $this->booking->id])
            ->fillForm([...$this->schedule('22:00'), ...$this->authorization(),
                'authorize_calendar_override' => true, 'calendar_override_reason' => 'Horario ampliado'])
            ->call('save')->assertNotified('No se pudo guardar la reserva');
        $this->assertSame('10:00', $this->booking->fresh()->starts_at->format('H:i'));
        $this->assertSame(0, $this->booking->events()->whereIn('type', ['notice_override', 'calendar_override'])->count());
    }

    private function pendingBooking(): Booking
    {
        return $this->scheduler->createManual([
            'customer_id' => Customer::create(['first_name' => 'Otra', 'email' => 'pending-notice@example.test'])->id,
            'source_id' => $this->booking->source_id,
            'service_id' => $this->booking->service_id,
            'status' => 'pendiente',
            'starts_at' => now()->addDay()->setTime(12, 0),
            'ends_at' => now()->addDay()->setTime(12, 45),
        ], $this->admin)->fresh();
    }

    public function test_pending_overlap_is_allowed_but_confirmation_is_blocked(): void
    {
        $pending = $this->pendingBooking();
        $this->actingAs(User::factory()->create()->assignRole('manager'));
        $page = Livewire::test(EditBooking::class, ['record' => $pending->id])
            ->assertSee('Las reservas pendientes no bloquean disponibilidad.')
            ->assertSee('reservas previamente confirmadas')
            ->fillForm(['booking_date' => now()->addDay()->toDateString(), 'start_time' => '10:00'])
            ->assertFormFieldHidden('authorize_notice_override')->assertFormFieldHidden('notice_override_reason')
            ->call('save')->assertHasNoErrors();
        $this->assertSame('pendiente', $pending->fresh()->status);
        $this->assertEquals($this->booking->starts_at, $pending->fresh()->starts_at);
        $this->assertEquals($this->booking->ends_at, $pending->fresh()->ends_at);
        $before = $pending->fresh()->getAttributes();
        $events = $pending->events()->orderBy('id')->get()->toJson();

        $page->fillForm(['status' => 'confirmada'])->assertFormFieldHidden('authorize_notice_override')
            ->call('save')->assertHasErrors(['booking'])->assertNotified('No se pudo guardar la reserva');

        $this->assertSame($before, $pending->fresh()->getAttributes());
        $this->assertSame($events, $pending->events()->orderBy('id')->get()->toJson());
    }

    public static function calendarConfiguration(): iterable
    {
        yield 'within opening hours' => [true];
        yield 'without opening hours' => [false];
    }

    #[DataProvider('calendarConfiguration')]
    public function test_pending_confirmation_over_cancelled_booking_does_not_require_notice(bool $hasOpeningHours): void
    {
        $this->scheduler->updateManual($this->booking, ['status' => 'cancelada'], $this->admin,
            noticeOverrideReason: 'Cancelación acordada');
        if (! $hasOpeningHours) {
            $this->booking->source->openingHours()->delete();
        }
        $pending = $this->pendingBooking();
        // Isolate calendar authorization from the absent notice permission.
        $manager = User::factory()->create()->assignRole('manager')->givePermissionTo(CrmPermissions::OVERRIDE_BOOKING_CALENDAR);
        $this->assertFalse($manager->checkPermissionTo(CrmPermissions::OVERRIDE_BOOKING_NOTICE));
        $this->actingAs($manager);
        $page = Livewire::test(EditBooking::class, ['record' => $pending->id])
            ->fillForm(['booking_date' => now()->addDay()->toDateString(), 'start_time' => '10:00', 'status' => 'confirmada'])
            ->assertFormFieldHidden('authorize_notice_override')->assertFormFieldHidden('notice_override_reason');
        if (! $hasOpeningHours) {
            $page->call('save')->assertHasErrors(['booking']);
            $this->assertSame('pendiente', $pending->fresh()->status);
            $page->fillForm(['authorize_calendar_override' => true, 'calendar_override_reason' => 'Horario extraordinario']);
        }
        $page->call('save')->assertHasNoErrors();

        $this->assertSame('confirmada', $pending->fresh()->status);
        $this->assertEquals($this->booking->starts_at, $pending->fresh()->starts_at);
        $this->assertEquals($this->booking->ends_at, $pending->fresh()->ends_at);
        $this->assertSame(0, $pending->events()->where('type', 'notice_override')->count());
        $this->assertSame($hasOpeningHours ? 0 : 1, $pending->events()->where('type', 'calendar_override')->count());
    }

    public function test_history_is_read_only_scoped_and_escapes_reason(): void
    {
        $unsafe = '<script>alert("notice")</script>';
        Livewire::test(ViewBooking::class, ['record' => $this->booking->id])->assertDontSee('Excepciones de antelación');
        $beforeStart = $this->booking->starts_at->format('d/m/Y H:i');
        $updated = $this->scheduler->updateManual($this->booking, [
            'starts_at' => now()->addDays(3)->setTime(11, 0), 'ends_at' => now()->addDays(3)->setTime(11, 45),
        ], $this->admin, noticeOverrideReason: $unsafe);
        $events = DB::table('booking_events')->orderBy('id')->get()->toJson();
        $this->actingAs(User::factory()->create()->assignRole('operator'));
        Livewire::test(ViewBooking::class, ['record' => $updated->id])
            ->assertSee('Excepciones de antelación')->assertSee($this->admin->name)
            ->assertSee('Responsable')->assertSee('Motivo')->assertSee('Reprogramación')
            ->assertSee('Plazo configurado')->assertSee('48 horas')
            ->assertSee('Inicio anterior')->assertSee('Fin anterior')->assertSee('Nuevo inicio')->assertSee('Nuevo fin')
            ->assertSee($beforeStart)->assertSee($updated->ends_at->format('d/m/Y H:i'))
            ->assertSee(e($unsafe), escape: false)->assertDontSee($unsafe, escape: false);
        $other = $updated->replicate();
        $other->save();
        Livewire::test(ViewBooking::class, ['record' => $other->id])->assertDontSee('Excepciones de antelación')->assertDontSee(e($unsafe), escape: false);
        $this->assertSame($events, DB::table('booking_events')->where('booking_id', $updated->id)->orderBy('id')->get()->toJson());
    }
}
