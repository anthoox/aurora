<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingEvent;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Service;
use App\Models\Source;
use App\Models\User;
use App\Services\BookingScheduler;
use App\Services\GoogleCalendarService;
use App\Support\CrmPermissions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\Concerns\ConfiguresManualBookingCalendar;
use Tests\Concerns\CreatesCrmUsers;
use Tests\TestCase;
use Throwable;

class BookingCalendarOverrideTest extends TestCase
{
    use ConfiguresManualBookingCalendar;
    use CreatesCrmUsers;
    use RefreshDatabase;

    private BookingScheduler $scheduler;

    private User $admin;

    private Source $source;

    private Service $service;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // Keep calendar exception scenarios independent of the notice deadline.
        $this->travelTo(now()->startOfDay());
        $this->admin = $this->createCrmUser('admin');
        $this->source = Source::create(['name' => 'Web', 'slug' => 'override-test', 'api_token' => 'override-token', 'is_active' => true]);
        $this->configureManualBookingCalendar($this->source);
        $this->service = Service::create(['name' => 'Consulta']);
        $this->source->services()->attach($this->service, ['is_active' => true, 'duration_minutes' => 45]);
        $this->scheduler = app(BookingScheduler::class);
        // Laravel's testing transaction manager runs afterCommit at the scheduler boundary.
        // Replace Google entirely: successful synchronizations stay inside this mock.
        $calendar = Mockery::mock(GoogleCalendarService::class);
        $calendar->shouldReceive('createEventFromBooking')->byDefault()->andReturn('override-event');
        $calendar->shouldReceive('updateEventFromBooking')->byDefault()->andReturnNull();
        $calendar->shouldReceive('deleteEvent')->byDefault()->andReturnNull();
        $this->app->instance(GoogleCalendarService::class, $calendar);
    }

    private function data(string $time = '21:10', array $overrides = []): array
    {
        $customer = Customer::create(['first_name' => 'Prueba', 'email' => 'override'.++$this->sequence.'@example.test']);
        $start = now()->addDays(2)->setTimeFromTimeString($time);

        return array_replace([
            'customer_id' => $customer->id, 'source_id' => $this->source->id, 'service_id' => $this->service->id,
            'status' => 'pendiente', 'starts_at' => $start, 'ends_at' => $start->copy()->addMinutes(45),
        ], $overrides);
    }

    private function pending(string $time = '21:10', array $overrides = []): Booking
    {
        return $this->scheduler->createManual($this->data($time, $overrides), $this->admin)->fresh();
    }

    private function snapshot(): array
    {
        $snapshot = [];
        foreach (['bookings', 'booking_events', 'interactions', 'interaction_events', 'public_references'] as $table) {
            $snapshot[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }

        return $snapshot;
    }

    private function reject(callable $operation, string $exception = ValidationException::class, ?string $field = null): void
    {
        $before = $this->snapshot();
        try {
            $operation();
            $this->fail('The operation must be rejected.');
        } catch (Throwable $caught) {
            $this->assertInstanceOf($exception, $caught);
            if ($field !== null) {
                $this->assertArrayHasKey($field, $caught->errors());
            }
        }
        $this->assertSame($before, $this->snapshot(), 'Rejected operations must leave records and audit unchanged.');
    }

    public static function exceptionalCalendars(): iterable
    {
        yield 'outside weekly hours' => ['21:10', 'weekly'];
        yield 'closed date' => ['10:00', 'closed'];
        yield 'special opening gap' => ['12:00', 'special'];
        yield 'outside source grid' => ['10:10', 'weekly'];
    }

    #[DataProvider('exceptionalCalendars')]
    public function test_admin_can_explicitly_confirm_and_audit_an_exception(string $time, string $calendar): void
    {
        $booking = $this->pending($time);
        if ($calendar === 'closed') {
            $this->source->availabilityExceptions()->create([
                'date' => $booking->starts_at->toDateString(), 'is_closed' => true, 'is_active' => true,
            ]);
        } elseif ($calendar === 'special') {
            foreach ([['11:00', '12:00'], ['13:00', '14:00']] as [$opens, $closes]) {
                $this->source->availabilityExceptions()->create([
                    'date' => $booking->starts_at->toDateString(), 'opens_at' => $opens, 'closes_at' => $closes, 'is_active' => true,
                ]);
            }
        }
        $this->reject(fn () => $this->scheduler->confirm($booking, $this->admin));
        $confirmed = $this->scheduler->confirm($booking, $this->admin, calendarOverrideReason: '  Acordado con el cliente  ')->fresh();
        $event = $confirmed->events()->where('type', 'calendar_override')->sole();
        $this->assertSame('confirmada', $confirmed->status);
        $this->assertSame($this->admin->id, $event->user_id);
        $this->assertSame($this->admin->name, $event->metadata['actor_name']);
        $this->assertSame('Acordado con el cliente', $event->metadata['reason']);
        $this->assertSame('confirm', $event->metadata['operation']);
        $this->assertSame('pendiente', $event->metadata['before']['status']);
        $this->assertSame($booking->starts_at->toIso8601String(), $event->metadata['before']['starts_at']);
        $this->assertSame($confirmed->ends_at->toIso8601String(), $event->metadata['after']['ends_at']);
        $this->assertArrayNotHasKey('calendar_override', $confirmed->getAttributes());
    }

    public function test_permission_is_initially_granted_only_to_admin(): void
    {
        foreach (['admin' => true, 'manager' => false, 'operator' => false] as $role => $allowed) {
            $actor = User::factory()->create()->assignRole($role);
            $this->assertSame($allowed, $actor->checkPermissionTo(CrmPermissions::OVERRIDE_BOOKING_CALENDAR));
            $this->assertSame($allowed, Gate::forUser($actor)->allows('overrideBookingCalendar', Booking::class));
        }
        $booking = $this->pending();
        $manager = User::factory()->create()->assignRole('manager');
        $this->reject(fn () => $this->scheduler->confirm($booking, $manager, 'No autorizado'), AuthorizationException::class);
        // Even a directly granted permission cannot bypass the management role requirement.
        $operator = User::factory()->create()->assignRole('operator')->givePermissionTo(CrmPermissions::OVERRIDE_BOOKING_CALENDAR);
        $this->assertFalse(Gate::forUser($operator)->allows('overrideBookingCalendar', $booking));
    }

    public function test_missing_actor_and_normal_permissions_cannot_be_bypassed(): void
    {
        $booking = $this->pending();
        $this->reject(fn () => $this->scheduler->confirm($booking, calendarOverrideReason: 'Sin actor'), AuthorizationException::class);
        Role::findByName('admin', 'web')->revokePermissionTo(CrmPermissions::CONFIRM_BOOKING);
        $this->reject(fn () => $this->scheduler->confirm($booking, $this->admin, 'Sin permiso normal'), AuthorizationException::class);
    }

    public function test_override_does_not_replace_the_reschedule_permission(): void
    {
        $booking = $this->scheduler->confirm($this->pending(), $this->admin, 'Primera autorización')->fresh();
        Role::findByName('admin', 'web')->revokePermissionTo(CrmPermissions::RESCHEDULE_BOOKING);
        $start = $booking->starts_at->copy()->addMinutes(15);
        $this->reject(fn () => $this->scheduler->updateManual($booking, [
            'starts_at' => $start, 'ends_at' => $start->copy()->addHour(),
        ], $this->admin, 'No sustituye permisos'), AuthorizationException::class);
    }

    public static function invalidReasons(): iterable
    {
        yield 'empty' => [''];
        yield 'spaces' => [" \t\n "];
        yield 'too long' => [str_repeat('a', 1001)];
    }

    #[DataProvider('invalidReasons')]
    public function test_reason_is_mandatory_and_bounded(string $reason): void
    {
        $booking = $this->pending();
        $this->reject(fn () => $this->scheduler->confirm($booking, $this->admin, $reason), field: 'calendar_override_reason');
    }

    public function test_unnecessary_and_pending_exceptions_are_rejected(): void
    {
        $valid = $this->pending('10:00');
        $this->reject(fn () => $this->scheduler->confirm($valid, $this->admin, 'Innecesaria'), field: 'calendar_override_reason');
        $pending = $this->pending();
        $this->reject(fn () => $this->scheduler->updateManual($pending, ['notes' => 'Nota'], $this->admin, 'No confirma'), field: 'calendar_override_reason');
        $updated = $this->scheduler->updateManual($pending, ['notes' => 'Propuesta'], $this->admin)->fresh();
        $this->assertSame('pendiente', $updated->status);
        $this->assertSame(0, $updated->events()->where('type', 'calendar_override')->count());
    }

    public function test_each_exceptional_reprogramming_requires_a_new_authorization(): void
    {
        $booking = $this->scheduler->confirm($this->pending(), $this->admin, 'Primera autorización')->fresh();
        $start = $booking->starts_at->copy()->addMinutes(15);
        $changes = ['starts_at' => $start, 'ends_at' => $start->copy()->addMinutes(60)];
        $this->reject(fn () => $this->scheduler->updateManual($booking, $changes, $this->admin));
        $updated = $this->scheduler->updateManual($booking, $changes, $this->admin, 'Nuevo acuerdo')->fresh();
        $events = $updated->events()->where('type', 'calendar_override')->orderBy('id')->get();
        $this->assertCount(2, $events);
        $this->assertSame('reschedule', $events[1]->metadata['operation']);
        $this->assertSame('Nuevo acuerdo', $events[1]->metadata['reason']);
        $this->assertSame($booking->ends_at->toIso8601String(), $events[1]->metadata['before']['ends_at']);
        $this->reject(fn () => $this->scheduler->updateManual($updated, ['notes' => 'Sin cambio horario'], $this->admin, 'Innecesaria'), field: 'calendar_override_reason');
        $normalStart = $start->copy()->setTime(11, 0);
        $normal = $this->scheduler->updateManual($updated, [
            'starts_at' => $normalStart, 'ends_at' => $normalStart->copy()->addHour(),
        ], $this->admin)->fresh();
        $this->assertSame(2, $normal->events()->where('type', 'calendar_override')->count());
    }

    public function test_override_permission_revocation_after_locking_is_enforced(): void
    {
        $booking = $this->pending();
        $revoked = false;
        DB::listen(function ($query) use (&$revoked): void {
            if (! $revoked && str_contains($query->sql, '`bookings`') && str_contains($query->sql, 'for update')) {
                $revoked = true;
                Role::findByName('admin', 'web')->revokePermissionTo(CrmPermissions::OVERRIDE_BOOKING_CALENDAR);
            }
        });
        $this->reject(fn () => $this->scheduler->confirm($booking, $this->admin, 'Permiso revocado'), AuthorizationException::class);
        $this->assertTrue($revoked);
    }

    public function test_even_an_override_cannot_overlap_across_sources(): void
    {
        $confirmed = $this->scheduler->confirm($this->pending(), $this->admin, 'Horario ampliado')->fresh();
        $source = Source::create(['name' => 'Otra', 'slug' => 'other', 'api_token' => 'other', 'is_active' => true]);
        $this->configureManualBookingCalendar($source);
        $source->services()->attach($this->service, ['is_active' => true]);
        $overlap = $this->pending('21:25', ['source_id' => $source->id]);
        $this->reject(fn () => $this->scheduler->confirm($overlap, $this->admin, 'No permite solapar'), field: 'booking');
        $later = $this->pending('23:00');
        $later = $this->scheduler->confirm($later, $this->admin, 'Segundo turno')->fresh();
        $this->reject(fn () => $this->scheduler->updateManual($later, [
            'starts_at' => $confirmed->starts_at, 'ends_at' => $confirmed->ends_at,
        ], $this->admin, 'Conflicto'), field: 'booking');
    }

    public function test_invalid_schedules_and_inactive_sources_remain_forbidden(): void
    {
        $booking = $this->pending();
        foreach ([
            ['starts_at' => now()->subDay(), 'ends_at' => now()->subDay()->addHour()],
            ['starts_at' => null, 'ends_at' => null],
            ['starts_at' => $booking->starts_at, 'ends_at' => $booking->starts_at],
            ['ends_at' => $booking->starts_at->copy()->subMinute()],
            ['ends_at' => $booking->starts_at->copy()->addSeconds(30)],
        ] as $changes) {
            $this->reject(fn () => $this->scheduler->updateManual($booking, [...$changes, 'status' => 'confirmada'], $this->admin, 'No omite integridad'));
        }
        $this->source->update(['is_active' => false]);
        $this->reject(fn () => $this->scheduler->confirm($booking, $this->admin, 'Origen inactivo'), field: 'service_id');
    }

    public function test_manual_creation_and_conversion_record_their_own_override(): void
    {
        $data = $this->data(overrides: ['status' => 'confirmada']);
        $this->reject(fn () => $this->scheduler->createManual($data, $this->admin));
        $created = $this->scheduler->createManual($data, $this->admin, 'Alta excepcional')->fresh();
        $event = $created->events()->where('type', 'calendar_override')->sole();
        $this->assertNull($event->metadata['before']);
        $this->assertSame('create', $event->metadata['operation']);
        $leadData = $this->data('23:00');
        $lead = Interaction::create([
            'customer_id' => $leadData['customer_id'], 'source_id' => $this->source->id,
            'service_id' => $this->service->id, 'status' => 'nuevo',
        ]);
        $booking = $this->scheduler->createFromInteraction($lead, [
            'status' => 'confirmada', 'starts_at' => $leadData['starts_at'], 'ends_at' => $leadData['ends_at'],
        ], $this->admin, 'Conversión excepcional')->fresh();
        $this->assertSame('create_from_interaction', $booking->events()->where('type', 'calendar_override')->sole()->metadata['operation']);
        $this->assertSame('reservado', $lead->fresh()->status);
    }

    public function test_scheduling_a_pending_request_requires_its_own_override(): void
    {
        $pending = $this->pending(overrides: ['starts_at' => null, 'ends_at' => null]);
        $start = now()->addDays(3)->setTime(22, 10);
        $confirmed = $this->scheduler->scheduleAndConfirm($pending, $start, 90, $this->admin, 'Horario acordado')->fresh();
        $event = $confirmed->events()->where('type', 'calendar_override')->sole();
        $this->assertSame('schedule_and_confirm', $event->metadata['operation']);
        $this->assertNull($event->metadata['before']['starts_at']);
        $this->assertSame($start->copy()->addMinutes(90)->toIso8601String(), $event->metadata['after']['ends_at']);
    }

    public function test_audit_failure_rolls_back_confirmation_and_conversion(): void
    {
        $booking = $this->pending();
        $data = $this->data('23:00');
        $lead = Interaction::create([
            'customer_id' => $data['customer_id'], 'source_id' => $this->source->id,
            'service_id' => $this->service->id, 'status' => 'nuevo',
        ]);
        app(GoogleCalendarService::class)->shouldNotReceive('createEventFromBooking');
        BookingEvent::creating(function (BookingEvent $event): void {
            if ($event->type === 'calendar_override') {
                throw new \RuntimeException('Audit unavailable');
            }
        });
        try {
            $this->reject(fn () => $this->scheduler->confirm($booking, $this->admin, 'Debe auditarse'), \RuntimeException::class);
            $this->reject(fn () => $this->scheduler->createFromInteraction($lead, [
                'status' => 'confirmada', 'starts_at' => $data['starts_at'], 'ends_at' => $data['ends_at'],
            ], $this->admin, 'Debe auditarse'), \RuntimeException::class);
        } finally {
            BookingEvent::flushEventListeners();
        }
    }

    public function test_a_silently_cancelled_audit_also_rolls_back_the_booking(): void
    {
        $booking = $this->pending();
        app(GoogleCalendarService::class)->shouldNotReceive('createEventFromBooking');
        BookingEvent::creating(fn (BookingEvent $event): bool => $event->type !== 'calendar_override');
        try {
            $this->reject(fn () => $this->scheduler->confirm($booking, $this->admin, 'Debe persistir'), \RuntimeException::class);
        } finally {
            BookingEvent::flushEventListeners();
        }
    }

    public function test_outer_rollback_removes_confirmation_and_override_event(): void
    {
        $booking = $this->pending();
        app(GoogleCalendarService::class)->shouldNotReceive('createEventFromBooking');
        $before = $this->snapshot();
        DB::beginTransaction();
        try {
            $this->scheduler->confirm($booking, $this->admin, 'Solo dentro de la transacción');
            $this->assertSame(1, $booking->events()->where('type', 'calendar_override')->count());
        } finally {
            DB::rollBack();
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_override_cannot_be_injected_as_a_booking_attribute(): void
    {
        $booking = $this->pending();
        $this->reject(fn () => $this->scheduler->updateManual($booking, [
            'status' => 'confirmada', 'calendar_override_reason' => 'Dato manipulado',
        ], $this->admin), AuthorizationException::class);
    }
}
