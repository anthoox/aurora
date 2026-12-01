<?php

namespace Tests\Feature;

use App\Filament\Resources\Bookings\Pages\EditBooking;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\Service;
use App\Models\Source;
use App\Models\User;
use App\Services\BookingScheduler;
use App\Services\BookingSettingsService;
use App\Services\GoogleCalendarService;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ConfiguresManualBookingCalendar;
use Tests\Concerns\CreatesCrmUsers;
use Tests\TestCase;

class BookingChangeNoticeTest extends TestCase
{
    use ConfiguresManualBookingCalendar;
    use CreatesCrmUsers;
    use RefreshDatabase;

    private BookingScheduler $scheduler;

    private User $actor;

    private Source $source;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2030-01-10 10:00:00'));
        $this->actor = $this->createCrmUser('manager');
        $this->actingAs($this->actor);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->source = Source::create(['name' => 'Web', 'slug' => 'notice', 'api_token' => 'notice', 'is_active' => true]);
        $this->configureManualBookingCalendar($this->source);
        $this->service = Service::create(['name' => 'Consulta']);
        $this->source->services()->attach($this->service, ['is_active' => true, 'duration_minutes' => 45]);
        $calendar = Mockery::mock(GoogleCalendarService::class);
        $calendar->shouldReceive('createEventFromBooking')->andReturn('notice-event');
        $calendar->shouldReceive('updateEventFromBooking')->andReturnNull();
        $calendar->shouldReceive('deleteEvent')->andReturnNull();
        $this->app->instance(GoogleCalendarService::class, $calendar);
        $this->scheduler = app(BookingScheduler::class);
    }

    private function booking(string $status = 'confirmada', ?string $start = '2030-01-13 10:00:00'): Booking
    {
        $startsAt = $start ? CarbonImmutable::parse($start) : null;
        $customer = Customer::create(['first_name' => 'Ana', 'email' => uniqid().'@example.test']);

        return $this->scheduler->createManual([
            'customer_id' => $customer->id, 'source_id' => $this->source->id, 'service_id' => $this->service->id,
            'status' => $status, 'starts_at' => $startsAt, 'ends_at' => $startsAt?->addMinutes(45),
        ], $this->actor)->fresh();
    }

    private function settings(int $reschedule, int $cancel): void
    {
        app(BookingSettingsService::class)->update($this->createCrmUser('admin'), [
            'reschedule_notice_hours' => $reschedule, 'cancellation_notice_hours' => $cancel,
        ]);
    }

    private function changes(string $operation, string $date = '2030-01-16 11:00:00'): array
    {
        return $operation === 'cancel'
            ? ['status' => 'cancelada']
            : ['starts_at' => $date, 'ends_at' => CarbonImmutable::parse($date)->addMinutes(45)];
    }

    private function reject(Booking $booking, array $data, string $field, ?string $reason = null): void
    {
        $before = $booking->fresh()->getAttributes();
        $events = DB::table('booking_events')->orderBy('id')->get()->toJson();
        try {
            $this->scheduler->updateManual($booking, $data, $this->actor, $reason);
            $this->fail('The deadline must be enforced.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
            $this->assertStringContainsString('antelación', $exception->errors()[$field][0]);
        }
        $this->assertSame($before, $booking->fresh()->getAttributes());
        $this->assertSame($events, DB::table('booking_events')->orderBy('id')->get()->toJson());
    }

    public static function boundaries(): iterable
    {
        foreach (['reschedule', 'cancel'] as $operation) {
            foreach ([48, 6] as $hours) {
                foreach ([-1, 0, 1] as $seconds) {
                    yield "$operation $hours hours, $seconds seconds after deadline" => [$operation, $hours, $seconds];
                }
            }
        }
    }

    #[DataProvider('boundaries')]
    public function test_limits_use_exact_instants_and_allow_equality(string $operation, int $hours, int $seconds): void
    {
        $this->settings($hours, $hours);
        $booking = $this->booking();
        $this->travelTo($booking->starts_at->toImmutable()->subHours($hours)->addSeconds($seconds));
        if ($seconds > 0) {
            $this->reject($booking, $this->changes($operation), $operation === 'cancel' ? 'status' : 'start_time');
        } else {
            $updated = $this->scheduler->updateManual($booking, $this->changes($operation), $this->actor);
            $this->assertSame($operation === 'cancel' ? 'cancelada' : 'confirmada', $updated->status);
            $this->assertSame($operation === 'cancel' ? '2030-01-13 10:00:00' : '2030-01-16 11:00:00', $updated->starts_at->toDateTimeString());
        }
    }

    public function test_default_policy_is_48_hours_and_admin_has_no_deadline_exception(): void
    {
        $this->assertSame(['reschedule_notice_hours' => 48, 'cancellation_notice_hours' => 48], app(BookingSettingsService::class)->current());
        $this->actor = $this->createCrmUser('admin');
        $booking = $this->booking('confirmada', '2030-01-11 10:00:00');
        $this->reject($booking, $this->changes('reschedule'), 'start_time', 'Esta excepción de calendario no permite saltarse plazos');
        $this->reject($booking, $this->changes('cancel'), 'status');
    }

    public static function independentSettings(): iterable
    {
        yield 'only rescheduling disabled' => [0, 48, 'reschedule', 'cancel'];
        yield 'only cancellation disabled' => [48, 0, 'cancel', 'reschedule'];
    }

    #[DataProvider('independentSettings')]
    public function test_zero_disables_only_its_own_restriction(int $reschedule, int $cancel, string $allowed, string $denied): void
    {
        $this->settings($reschedule, $cancel);
        $booking = $this->booking('confirmada', '2030-01-11 10:00:00');
        $this->reject($booking, $this->changes($denied), $denied === 'cancel' ? 'status' : 'start_time');
        $updated = $this->scheduler->updateManual($booking, $this->changes($allowed), $this->actor);
        $this->assertSame($allowed === 'cancel' ? 'cancelada' : 'confirmada', $updated->status);
    }

    public function test_new_date_cannot_bypass_deadline_and_combined_cancellation_is_atomic(): void
    {
        $booking = $this->booking('confirmada', '2030-01-11 10:00:00');
        $this->reject($booking, $this->changes('reschedule', '2030-02-01 10:00:00'), 'start_time');
        $this->settings(0, 48);
        $this->reject($booking, [...$this->changes('reschedule'), 'status' => 'cancelada'], 'status');
        $this->settings(48, 0);
        $this->reject($booking, [...$this->changes('reschedule'), 'status' => 'cancelada'], 'start_time');
    }

    public function test_a_nearer_new_date_is_allowed_and_the_next_operation_uses_that_persisted_date(): void
    {
        $booking = $this->booking();
        $updated = $this->scheduler->updateManual($booking, $this->changes('reschedule', '2030-01-11 10:00:00'), $this->actor)->fresh();
        $this->assertSame('2030-01-11 10:00:00', $updated->starts_at->toDateTimeString());
        $this->reject($updated, $this->changes('reschedule'), 'start_time');
        $this->reject($updated, $this->changes('cancel'), 'status');
    }

    public function test_pending_confirmation_rescheduling_cancellation_and_notes_have_no_added_deadline(): void
    {
        $booking = $this->booking('pendiente', '2030-01-11 10:00:00');
        $booking = $this->scheduler->updateManual($booking, $this->changes('reschedule', '2030-01-10 11:00:00'), $this->actor)->fresh();
        $booking = $this->scheduler->confirm($booking, $this->actor)->fresh();
        $booking = $this->scheduler->updateManual($booking, ['notes' => 'Llamar al cliente'], $this->actor)->fresh();
        $this->assertSame('Llamar al cliente', $booking->notes);
        $this->scheduler->updateManual($booking, ['starts_at' => $booking->starts_at->copy(), 'ends_at' => $booking->ends_at->copy()], $this->actor);
        $this->assertSame('confirmada', $booking->fresh()->status);
        $pending = $this->booking('pendiente', null);
        $this->scheduler->scheduleAndConfirm($pending, CarbonImmutable::parse('2030-01-10 12:00:00'), 45, $this->actor);
        $pending = $this->booking('pendiente', '2030-01-10 13:00:00');
        $this->scheduler->updateManual($pending, ['status' => 'cancelada'], $this->actor);
        $this->assertSame('cancelada', $pending->fresh()->status);
    }

    public function test_disabled_notices_preserve_existing_permissions_and_past_booking_validation(): void
    {
        $this->settings(0, 0);
        $booking = $this->booking('confirmada', '2030-01-11 10:00:00');
        $operator = $this->createCrmUser('operator');
        foreach (['reschedule', 'cancel'] as $operation) {
            try {
                $this->scheduler->updateManual($booking, $this->changes($operation), $operator);
                $this->fail('Operators must remain unauthorized.');
            } catch (AuthorizationException) {
                $this->assertSame('confirmada', $booking->fresh()->status);
            }
        }
        $this->travelTo(CarbonImmutable::parse('2030-01-11 10:00:01'));
        try {
            $this->scheduler->updateManual($booking, ['status' => 'cancelada'], $this->actor);
            $this->fail('Existing past-booking validation must remain.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('booking', $exception->errors());
        }
    }

    public static function changedSchedules(): iterable
    {
        yield 'end only' => [['ends_at' => '2030-01-11 11:00:00']];
        yield 'source' => [['source_id' => 'other']];
        yield 'service' => [['service_id' => 'other']];
        yield 'mode' => [['booking_mode' => 'request_only']];
        yield 'availability policy' => [['availability_policy' => 'non_blocking']];
    }

    #[DataProvider('changedSchedules')]
    public function test_existing_rescheduling_capabilities_share_the_notice_policy(array $data): void
    {
        $booking = $this->booking('confirmada', '2030-01-11 10:00:00');
        if (($data['source_id'] ?? null) === 'other') {
            $data['source_id'] = Source::create(['name' => 'Otra web', 'slug' => 'other', 'api_token' => 'other', 'is_active' => true])->id;
        }
        if (($data['service_id'] ?? null) === 'other') {
            $data['service_id'] = Service::create(['name' => 'Otro servicio'])->id;
        }
        $this->reject($booking, $data, 'start_time');
    }

    public function test_filament_shows_a_clear_message_and_rechecks_time_after_opening(): void
    {
        $booking = $this->booking();
        $page = Livewire::test(EditBooking::class, ['record' => $booking->id])
            ->fillForm(['booking_date' => '2030-01-16', 'start_time' => '11:00']);
        $this->travelTo(CarbonImmutable::parse('2030-01-11 10:00:01'));
        $page->call('save')->assertHasErrors(['start_time'])->assertNotified(
            Notification::make()->title('No se pudo guardar la reserva')
                ->body('Para reprogramar una reserva confirmada se requieren al menos 48 horas de antelación respecto a su inicio original.')
                ->danger(),
        );
        $this->assertSame('2030-01-13 10:00:00', $booking->fresh()->starts_at->toDateTimeString());
        Livewire::test(EditBooking::class, ['record' => $booking->id])->fillForm(['status' => 'cancelada'])
            ->call('save')->assertHasErrors(['status'])->assertNotified('No se pudo guardar la reserva');
        Livewire::test(EditBooking::class, ['record' => $booking->id])->fillForm(['notes' => 'Nota permitida'])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame('Nota permitida', $booking->fresh()->notes);
    }

    public function test_filament_uses_settings_saved_after_the_edit_form_was_opened(): void
    {
        $this->settings(0, 0);
        $booking = $this->booking('confirmada', '2030-01-11 10:00:00');
        $page = Livewire::test(EditBooking::class, ['record' => $booking->id])
            ->fillForm(['booking_date' => '2030-01-16', 'start_time' => '11:00']);
        $this->settings(48, 0);
        $page->call('save')->assertHasErrors(['start_time'])->assertNotified('No se pudo guardar la reserva');
        $this->assertSame('2030-01-11 10:00:00', $booking->fresh()->starts_at->toDateTimeString());
        $this->settings(0, 0);
        $page->call('save')->assertHasNoFormErrors();
        $this->assertSame('2030-01-16 11:00:00', $booking->fresh()->starts_at->toDateTimeString());
    }

    public function test_notice_counts_elapsed_hours_across_a_daylight_saving_change(): void
    {
        $timezone = date_default_timezone_get();
        config(['app.timezone' => 'Europe/Madrid']);
        date_default_timezone_set('Europe/Madrid');
        try {
            $this->travelTo(CarbonImmutable::parse('2030-03-28 10:00:00', 'Europe/Madrid'));
            $booking = $this->booking('confirmada', '2030-03-31 10:00:00');
            // The spring clock change means 48 elapsed hours land at 09:00 on Friday.
            $deadline = $booking->starts_at->toImmutable()->utc()->subHours(48)->setTimezone('Europe/Madrid');
            $this->assertSame('2030-03-29 09:00:00', $deadline->toDateTimeString());
            $this->travelTo($deadline->addSecond());
            $this->reject($booking, ['status' => 'cancelada'], 'status');
            $this->travelTo($deadline);
            $this->scheduler->updateManual($booking, ['status' => 'cancelada'], $this->actor);
            $this->assertSame('cancelada', $booking->fresh()->status);
        } finally {
            date_default_timezone_set($timezone);
        }
    }
}
