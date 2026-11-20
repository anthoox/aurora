<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Bookings\Pages\ListBookings;
use App\Filament\Resources\Bookings\Pages\ViewBooking;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\Customers\RelationManagers\BookingsRelationManager;
use App\Filament\Resources\Interactions\Pages\ViewInteraction;
use App\Filament\Widgets\BookingsCalendar;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Service;
use App\Models\Source;
use App\Services\BookingScheduler;
use App\Services\GoogleCalendarService;
use Filament\Facades\Filament;
use Guava\Calendar\ValueObjects\FetchInfo;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ConfiguresManualBookingCalendar;
use Tests\Concerns\CreatesCrmUsers;
use Tests\Concerns\RebuildsMySqlDatabase;
use Tests\TestCase;

class PendingBookingManagementTest extends TestCase
{
    use ConfiguresManualBookingCalendar;
    use CreatesCrmUsers;
    use RebuildsMySqlDatabase;

    private Source $source;

    private Service $service;

    private BookingScheduler $scheduler;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->createCrmUser('manager'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->source = Source::create(['name' => 'Web', 'slug' => 'web', 'api_token' => 'token', 'is_active' => true]);
        $this->configureManualBookingCalendar($this->source);
        $this->service = Service::create(['name' => 'Consulta']);
        $this->source->services()->attach($this->service, ['is_active' => true, 'duration_minutes' => 45]);
        $calendar = Mockery::mock(GoogleCalendarService::class);
        $calendar->shouldReceive('createEventFromBooking')->andReturn('test-event');
        $calendar->shouldReceive('updateEventFromBooking')->andReturnNull();
        $calendar->shouldReceive('deleteEvent')->andReturnNull();
        $this->app->instance(GoogleCalendarService::class, $calendar);
        $this->scheduler = app(BookingScheduler::class);
    }

    protected function tearDown(): void
    {
        DB::table('bookings')->delete();
        parent::tearDown();
    }

    private function customer(): Customer
    {
        return Customer::create(['first_name' => 'Ana', 'email' => 'ana'.++$this->sequence.'@example.test']);
    }

    private function lead(): Interaction
    {
        return Interaction::create([
            'customer_id' => $this->customer()->id, 'source_id' => $this->source->id,
            'service_id' => $this->service->id, 'status' => 'nuevo',
            'message' => 'Preferencia original del cliente', 'notes' => 'Notas originales',
        ]);
    }

    private function booking(array $overrides = []): Booking
    {
        return $this->scheduler->createManual([
            'customer_id' => $this->customer()->id, 'source_id' => $this->source->id,
            'service_id' => $this->service->id, 'booking_mode' => 'time_slots',
            'status' => 'pendiente', 'starts_at' => null, 'ends_at' => null,
            ...$overrides,
        ], actor: $this->bookingActor())->fresh();
    }

    public static function conversions(): iterable
    {
        yield 'pending without schedule' => ['pendiente', false];
        yield 'pending proposal' => ['pendiente', true];
        yield 'confirmed' => ['confirmada', true];
    }

    #[DataProvider('conversions')]
    public function test_conversion_preserves_relationship_and_original_interaction(string $status, bool $scheduled): void
    {
        $lead = $this->lead();
        $data = ['status' => $status, 'notes' => 'Notas de reserva'];
        if ($scheduled) {
            $data += ['booking_date' => now()->addDays(2)->toDateString(), 'start_time' => '10:15', 'duration_minutes' => 45];
        }
        Livewire::test(ViewInteraction::class, ['record' => $lead->id])
            ->callAction('createBooking', data: $data)->assertHasNoActionErrors();
        $booking = $lead->bookings()->sole();
        $this->assertSame($status, $booking->status);
        $this->assertSame($lead->customer_id, $booking->customer_id);
        $this->assertSame($lead->source_id, $booking->source_id);
        $this->assertSame($lead->service_id, $booking->service_id);
        $this->assertSame($scheduled, $booking->starts_at !== null);
        $this->assertSame($scheduled, $booking->ends_at !== null);
        if ($scheduled) {
            $this->assertSame('10:15', $booking->starts_at->format('H:i'));
            $this->assertSame(45, (int) $booking->starts_at->diffInMinutes($booking->ends_at));
        } else {
            $this->assertNull($booking->requested_date);
        }
        $this->assertSame('Preferencia original del cliente', $lead->fresh()->message);
        $this->assertSame('Notas originales', $lead->fresh()->notes);
        Livewire::test(ViewInteraction::class, ['record' => $lead->id])->assertActionDisabled('createBooking');
        try {
            $this->scheduler->createFromInteraction($lead->fresh(), ['status' => 'pendiente'], actor: $this->bookingActor());
            $this->fail('Second conversion must be rejected');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('booking', $exception->errors());
        }
        $this->assertSame(1, $lead->bookings()->count());
    }

    public function test_conversion_rejects_missing_schedule_and_disallowed_initial_states(): void
    {
        $lead = $this->lead();
        Livewire::test(ViewInteraction::class, ['record' => $lead->id])
            ->callAction('createBooking', data: ['status' => 'confirmada'])
            ->assertHasActionErrors(['booking_date' => 'required', 'start_time' => 'required']);
        Livewire::test(ViewInteraction::class, ['record' => $lead->id])
            ->callAction('createBooking', data: ['status' => 'pendiente', 'booking_date' => now()->addDays(2)->toDateString()])
            ->assertHasActionErrors(['start_time' => 'required']);
        foreach (['cancelada', 'realizada'] as $status) {
            Livewire::test(ViewInteraction::class, ['record' => $lead->id])
                ->callAction('createBooking', data: ['status' => $status])->assertHasActionErrors(['status']);
            try {
                $this->scheduler->createFromInteraction($lead, ['status' => $status], actor: $this->bookingActor());
                $this->fail('Invalid initial state must be rejected');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('status', $exception->errors());
            }
        }
        $this->assertSame(0, Booking::count());
    }

    public static function modesAndSchedules(): iterable
    {
        foreach (['request_only', 'date_only', 'time_slots'] as $mode) {
            yield $mode.' without schedule' => [$mode, false];
            yield $mode.' with proposal' => [$mode, true];
        }
    }

    #[DataProvider('modesAndSchedules')]
    public function test_assign_or_modify_and_confirm_works_in_every_mode(string $mode, bool $scheduled): void
    {
        $date = now()->addDays(2)->toDateString();
        $booking = $this->booking([
            'booking_mode' => $mode, 'requested_date' => $mode === 'request_only' ? null : $date,
            'starts_at' => $scheduled ? $date.' 10:00' : null,
            'ends_at' => $scheduled ? $date.' 10:45' : null,
        ]);
        $page = Livewire::test(ViewBooking::class, ['record' => $booking->id])->assertActionVisible('scheduleAndConfirm');
        if ($scheduled) {
            $page->assertActionVisible('confirmRequest');
        } else {
            $page->assertActionHidden('confirmRequest');
        }
        $page->callAction('scheduleAndConfirm', data: [
            'booking_date' => now()->addDays(3)->toDateString(), 'start_time' => '11:15', 'duration_minutes' => 75,
        ])->assertHasNoActionErrors();
        $this->assertSame('confirmada', $booking->fresh()->status);
        $this->assertSame('11:15', $booking->fresh()->starts_at->format('H:i'));
        $this->assertSame(75, (int) $booking->fresh()->starts_at->diffInMinutes($booking->fresh()->ends_at));
        $this->assertEquals($booking->requested_date, $booking->fresh()->requested_date);
        Livewire::test(ViewBooking::class, ['record' => $booking->id])
            ->assertActionHidden('confirmRequest')->assertActionHidden('scheduleAndConfirm');
    }

    public function test_existing_proposals_can_be_confirmed_without_changing_their_schedule_in_every_mode(): void
    {
        foreach (['request_only', 'date_only', 'time_slots'] as $index => $mode) {
            $start = now()->addDays($index + 2)->setTime(10, 15);
            $booking = $this->booking(['booking_mode' => $mode, 'starts_at' => $start, 'ends_at' => $start->copy()->addMinutes(75)]);
            Livewire::test(ViewBooking::class, ['record' => $booking->id])
                ->mountAction('scheduleAndConfirm')->assertActionDataSet([
                    'booking_date' => $start->toDateString(), 'start_time' => '10:15', 'duration_minutes' => 75,
                ]);
            Livewire::test(ViewBooking::class, ['record' => $booking->id])
                ->callAction('confirmRequest')->assertHasNoActionErrors();
            $this->assertSame('confirmada', $booking->fresh()->status);
            $this->assertEquals($booking->starts_at, $booking->fresh()->starts_at);
            $this->assertEquals($booking->ends_at, $booking->fresh()->ends_at);
        }
    }

    public function test_confirming_or_rescheduling_to_an_occupied_slot_is_rejected(): void
    {
        $date = now()->addDays(2)->toDateString();
        $confirmed = $this->booking(['starts_at' => $date.' 10:00', 'ends_at' => $date.' 10:45']);
        $this->scheduler->confirm($confirmed, actor: $this->bookingActor());
        foreach (['request_only', 'date_only', 'time_slots'] as $mode) {
            $proposal = $this->booking(['booking_mode' => $mode, 'starts_at' => $date.' 10:00', 'ends_at' => $date.' 10:45']);
            Livewire::test(ViewBooking::class, ['record' => $proposal->id])
                ->callAction('confirmRequest')->assertNotified('No se pudo guardar la reserva');
            Livewire::test(ViewBooking::class, ['record' => $proposal->id])
                ->callAction('scheduleAndConfirm', data: ['booking_date' => $date, 'start_time' => '10:15', 'duration_minutes' => 30])
                ->assertNotified('No se pudo guardar la reserva');
            $this->assertSame('pendiente', $proposal->fresh()->status);
            $this->assertSame('10:00', $proposal->fresh()->starts_at->format('H:i'));
        }
    }

    public function test_unscheduled_pending_bookings_are_visible_and_filterable_in_both_lists(): void
    {
        $pending = $this->booking();
        $scheduled = $this->booking(['customer_id' => $pending->customer_id, 'starts_at' => now()->addDays(2), 'ends_at' => now()->addDays(2)->addHour()]);
        $otherCustomerPending = $this->booking();
        $cancelled = $this->booking();
        $this->scheduler->updateManual($cancelled, ['status' => 'cancelada'], actor: $this->bookingActor());
        Livewire::test(ListBookings::class)->assertCanSeeTableRecords([$pending, $scheduled, $cancelled])
            ->filterTable('pending_without_schedule')->assertCanSeeTableRecords([$pending])->assertCanNotSeeTableRecords([$scheduled, $cancelled]);
        // Same customer: verify the grouped OR cannot leak another customer's bookings.
        Livewire::test(BookingsRelationManager::class, ['ownerRecord' => $pending->customer, 'pageClass' => ViewCustomer::class])
            ->assertCanSeeTableRecords([$pending, $scheduled])->assertCanNotSeeTableRecords([$cancelled, $otherCustomerPending])
            ->filterTable('pending_without_schedule')->assertCanSeeTableRecords([$pending])->assertCanNotSeeTableRecords([$scheduled, $cancelled, $otherCustomerPending]);
    }

    public function test_calendar_distinguishes_proposals_and_confirmations_and_omits_unscheduled(): void
    {
        $date = now()->addDays(2)->toDateString();
        $this->booking();
        $proposal = $this->booking(['starts_at' => $date.' 10:00', 'ends_at' => $date.' 10:45']);
        $confirmed = $this->scheduler->confirm($this->booking(['starts_at' => $date.' 11:00', 'ends_at' => $date.' 11:45']), actor: $this->bookingActor());
        $cancelled = $this->booking(['starts_at' => $date.' 12:00', 'ends_at' => $date.' 12:45']);
        $this->scheduler->updateManual($cancelled, ['status' => 'cancelada'], actor: $this->bookingActor());
        $events = app(BookingsCalendar::class)->getEvents(new FetchInfo(['startStr' => $date.'T00:00:00+02:00', 'endStr' => now()->addDays(3)->toDateString().'T00:00:00+02:00']));
        $this->assertCount(2, $events);
        $this->assertStringStartsWith('Propuesta pendiente (no bloquea)', $events[0]->getTitle());
        $this->assertStringStartsWith('Confirmada', $events[1]->getTitle());
        $this->assertNotSame($events[0]->getBackgroundColor(), $events[1]->getBackgroundColor());
        $this->assertEquals($proposal->starts_at, $events[0]->getStart());
        $this->assertEquals($confirmed->starts_at, $events[1]->getStart());
    }
}
