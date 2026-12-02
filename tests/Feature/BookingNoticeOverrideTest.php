<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingEvent;
use App\Models\Customer;
use App\Models\Service;
use App\Models\Source;
use App\Models\User;
use App\Services\BookingScheduler;
use App\Services\BookingSettingsService;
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

class BookingNoticeOverrideTest extends TestCase
{
    use ConfiguresManualBookingCalendar;
    use CreatesCrmUsers;
    use RefreshDatabase;

    private BookingScheduler $scheduler;

    private User $admin;

    private Booking $booking;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2030, 1, 10)->setTime(10, 0));
        $this->admin = $this->createCrmUser('admin');
        $source = Source::create(['name' => 'Web', 'slug' => 'notice-override', 'api_token' => 'notice-override', 'is_active' => true]);
        $this->configureManualBookingCalendar($source);
        $service = Service::create(['name' => 'Consulta']);
        $source->services()->attach($service, ['is_active' => true, 'duration_minutes' => 45]);
        $calendar = Mockery::mock(GoogleCalendarService::class);
        $calendar->shouldReceive('createEventFromBooking')->andReturn('test-event');
        $calendar->shouldReceive('updateEventFromBooking')->andReturnNull();
        $calendar->shouldReceive('deleteEvent')->andReturnNull();
        $this->app->instance(GoogleCalendarService::class, $calendar);
        $this->scheduler = app(BookingScheduler::class);
        $customer = Customer::create(['first_name' => 'Ana', 'email' => 'notice@example.test']);
        $this->booking = $this->scheduler->createManual([
            'customer_id' => $customer->id, 'source_id' => $source->id, 'service_id' => $service->id,
            'status' => 'confirmada', 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addMinutes(45),
        ], $this->admin)->fresh();
    }

    private function changes(string $operation = 'reschedule', int $hour = 11): array
    {
        return $operation === 'cancel' ? ['status' => 'cancelada'] : [
            'starts_at' => now()->addDays(3)->setTime($hour, 0),
            'ends_at' => now()->addDays(3)->setTime($hour, 45),
        ];
    }

    private function reject(callable $action, string $exception = ValidationException::class, ?string $field = null): void
    {
        $before = DB::table('bookings')->orderBy('id')->get()->toJson();
        $events = DB::table('booking_events')->orderBy('id')->get()->toJson();
        try {
            $action();
            $this->fail('Expected rejection');
        } catch (Throwable $caught) {
            $this->assertInstanceOf($exception, $caught);
            if ($field !== null) {
                $this->assertArrayHasKey($field, $caught->errors());
            }
        }
        $this->assertSame($before, DB::table('bookings')->orderBy('id')->get()->toJson());
        $this->assertSame($events, DB::table('booking_events')->orderBy('id')->get()->toJson());
    }

    public static function operations(): iterable
    {
        yield ['reschedule'];
        yield ['cancel'];
    }

    #[DataProvider('operations')]
    public function test_explicit_exception_is_required_and_audited(string $operation): void
    {
        $this->reject(fn () => $this->scheduler->updateManual($this->booking, $this->changes($operation), $this->admin));
        $updated = $this->scheduler->updateManual($this->booking, $this->changes($operation), $this->admin, noticeOverrideReason: '  Acordado con cliente  ');
        $event = $updated->events()->where('type', 'notice_override')->sole();
        $this->assertSame($this->admin->id, $event->user_id);
        $this->assertSame($this->admin->name, $event->metadata['actor_name']);
        $this->assertSame('Acordado con cliente', $event->metadata['reason']);
        $this->assertSame($operation, $event->metadata['operation']);
        $violation = $event->metadata['violations'][0];
        $this->assertSame($operation, $violation['operation']);
        $this->assertSame(48, $violation['notice_hours']);
        $this->assertEquals(86400, $violation['remaining_seconds']);
        $this->assertSame(now('UTC')->toIso8601String(), $violation['checked_at']);
        $this->assertSame($this->booking->starts_at->toImmutable()->utc()->subHours(48)->toIso8601String(), $violation['deadline']);
        $this->assertSame($this->booking->starts_at->toIso8601String(), $event->metadata['before']['starts_at']);
        $this->assertSame($updated->ends_at->toIso8601String(), $event->metadata['after']['ends_at']);
    }

    #[DataProvider('operations')]
    public function test_permission_catalog_and_management_role_are_enforced(string $operation): void
    {
        foreach (['admin' => true, 'manager' => false, 'operator' => false] as $role => $allowed) {
            $actor = User::factory()->create()->assignRole($role);
            $this->assertSame($allowed, $actor->checkPermissionTo(CrmPermissions::OVERRIDE_BOOKING_NOTICE));
            $this->assertSame($allowed, Gate::forUser($actor)->allows('overrideBookingNotice', $this->booking));
            if ($role === 'manager') {
                $this->assertTrue(Gate::forUser($actor)->allows($operation === 'cancel' ? 'cancelBooking' : 'rescheduleBooking', $this->booking));
                $this->reject(fn () => $this->scheduler->updateManual($this->booking, $this->changes($operation), $actor),
                    field: $operation === 'cancel' ? 'status' : 'start_time');
            }
            if (! $allowed) {
                $this->reject(fn () => $this->scheduler->updateManual($this->booking, $this->changes($operation), $actor, noticeOverrideReason: 'No autorizado'), AuthorizationException::class);
            }
        }
        $operator = User::factory()->create()->assignRole('operator')->givePermissionTo(CrmPermissions::OVERRIDE_BOOKING_NOTICE);
        $this->assertFalse(Gate::forUser($operator)->allows('overrideBookingNotice', $this->booking));
        $this->reject(fn () => $this->scheduler->updateManual($this->booking, $this->changes(), noticeOverrideReason: 'Sin actor'), AuthorizationException::class);
    }

    public function test_invalid_reasons_and_injected_attributes_are_rejected(): void
    {
        foreach (['', " \t\n", str_repeat('a', 1001)] as $reason) {
            $this->reject(fn () => $this->scheduler->updateManual($this->booking, $this->changes(), $this->admin, noticeOverrideReason: $reason), field: 'notice_override_reason');
        }
        $this->reject(fn () => $this->scheduler->updateManual($this->booking, [...$this->changes(), 'notice_override_reason' => 'Inyectado'], $this->admin), AuthorizationException::class);
    }

    public function test_unnecessary_exceptions_are_rejected_for_notes_pending_zero_and_exact_deadline(): void
    {
        $this->reject(fn () => $this->scheduler->updateManual($this->booking, ['notes' => 'Nota'], $this->admin, noticeOverrideReason: 'Innecesario'), field: 'notice_override_reason');
        $this->booking->update(['status' => 'pendiente']);
        $this->reject(fn () => $this->scheduler->updateManual($this->booking->fresh(), ['status' => 'confirmada'], $this->admin, noticeOverrideReason: 'Innecesario'), field: 'notice_override_reason');
        $this->booking->update(['status' => 'confirmada']);
        app(BookingSettingsService::class)->update($this->admin, ['reschedule_notice_hours' => 0, 'cancellation_notice_hours' => 0]);
        $this->reject(fn () => $this->scheduler->updateManual($this->booking->fresh(), $this->changes(), $this->admin, noticeOverrideReason: 'Innecesario'), field: 'notice_override_reason');
        app(BookingSettingsService::class)->update($this->admin, ['reschedule_notice_hours' => 24, 'cancellation_notice_hours' => 24]);
        $this->reject(fn () => $this->scheduler->updateManual($this->booking->fresh(), $this->changes(), $this->admin, noticeOverrideReason: 'Límite exacto'), field: 'notice_override_reason');
    }

    #[DataProvider('operations')]
    public function test_ordinary_permissions_are_still_required(string $operation): void
    {
        Role::findByName('admin')->revokePermissionTo($operation === 'cancel' ? CrmPermissions::CANCEL_BOOKING : CrmPermissions::RESCHEDULE_BOOKING);
        $this->reject(fn () => $this->scheduler->updateManual($this->booking, $this->changes($operation), $this->admin, noticeOverrideReason: 'No sustituye permisos'), AuthorizationException::class);
    }

    public function test_permission_is_rechecked_after_locking_inside_transaction(): void
    {
        $revoked = false;
        DB::listen(function ($query) use (&$revoked): void {
            if (! $revoked && str_contains($query->sql, '`bookings`') && str_contains($query->sql, 'for update')) {
                $this->assertGreaterThan(0, DB::transactionLevel());
                $revoked = true;
                Role::findByName('admin')->revokePermissionTo(CrmPermissions::OVERRIDE_BOOKING_NOTICE);
            }
        });
        $this->reject(fn () => $this->scheduler->updateManual($this->booking, $this->changes(), $this->admin, noticeOverrideReason: 'Revocado'), AuthorizationException::class);
        $this->assertTrue($revoked);
    }

    public function test_calendar_and_notice_exceptions_are_independent_and_can_coexist(): void
    {
        $changes = $this->changes(hour: 22);
        $this->reject(fn () => $this->scheduler->updateManual($this->booking, $changes, $this->admin, calendarOverrideReason: 'Solo calendario'));
        $this->reject(fn () => $this->scheduler->updateManual($this->booking, $changes, $this->admin, noticeOverrideReason: 'Solo plazo'));
        $updated = $this->scheduler->updateManual($this->booking, $changes, $this->admin, calendarOverrideReason: 'Horario acordado', noticeOverrideReason: 'Urgencia acordada');
        $this->assertSame(1, $updated->events()->where('type', 'calendar_override')->count());
        $this->assertSame(1, $updated->events()->where('type', 'notice_override')->count());
        $this->reject(fn () => $this->scheduler->updateManual($updated->fresh(), ['notes' => 'Nota'], $this->admin, noticeOverrideReason: 'No reutilizable'), field: 'notice_override_reason');
    }

    public function test_combined_changes_audit_both_violations(): void
    {
        $updated = $this->scheduler->updateManual($this->booking, [...$this->changes(), 'status' => 'cancelada'], $this->admin, noticeOverrideReason: 'Cambio y cancelación');
        $metadata = $updated->events()->where('type', 'notice_override')->sole()->metadata;
        $this->assertSame('reschedule_and_cancel', $metadata['operation']);
        $this->assertSame(['reschedule', 'cancel'], array_column($metadata['violations'], 'operation'));
    }

    public function test_latest_locked_settings_are_used_and_past_bookings_remain_forbidden(): void
    {
        app(BookingSettingsService::class)->update($this->admin, ['reschedule_notice_hours' => 12, 'cancellation_notice_hours' => 72]);
        $this->reject(fn () => $this->scheduler->updateManual($this->booking, $this->changes(), $this->admin, noticeOverrideReason: 'Innecesario'), field: 'notice_override_reason');
        $updated = $this->scheduler->updateManual($this->booking, $this->changes('cancel'), $this->admin, noticeOverrideReason: 'Plazo vigente');
        $this->assertSame(72, $updated->events()->where('type', 'notice_override')->sole()->metadata['violations'][0]['notice_hours']);
        $updated->update(['status' => 'confirmada']);
        $this->travelTo(now()->addDays(2));
        $this->reject(fn () => $this->scheduler->updateManual($updated->fresh(), $this->changes(), $this->admin, noticeOverrideReason: 'Reserva pasada'), field: 'booking');
    }

    public function test_both_exceptions_need_their_own_permission(): void
    {
        Role::findByName('admin')->revokePermissionTo(CrmPermissions::OVERRIDE_BOOKING_CALENDAR);
        $this->reject(fn () => $this->scheduler->updateManual($this->booking, $this->changes(hour: 22), $this->admin,
            calendarOverrideReason: 'Calendario', noticeOverrideReason: 'Plazo'), AuthorizationException::class);
        Role::findByName('admin')->givePermissionTo(CrmPermissions::OVERRIDE_BOOKING_CALENDAR);
        Role::findByName('admin')->revokePermissionTo(CrmPermissions::OVERRIDE_BOOKING_NOTICE);
        $this->reject(fn () => $this->scheduler->updateManual($this->booking, $this->changes(hour: 22), $this->admin,
            calendarOverrideReason: 'Calendario', noticeOverrideReason: 'Plazo'), AuthorizationException::class);
    }

    public function test_outer_rollback_removes_both_exception_events(): void
    {
        $before = $this->booking->getAttributes();
        DB::beginTransaction();
        try {
            $updated = $this->scheduler->updateManual($this->booking, $this->changes(hour: 22), $this->admin,
                calendarOverrideReason: 'Calendario', noticeOverrideReason: 'Plazo');
            $this->assertSame(2, $updated->events()->whereIn('type', ['notice_override', 'calendar_override'])->count());
        } finally {
            DB::rollBack();
        }
        $this->assertSame($before, $this->booking->fresh()->getAttributes());
        $this->assertSame(0, $this->booking->events()->whereIn('type', ['notice_override', 'calendar_override'])->count());
    }

    public function test_overlap_and_other_mandatory_validations_are_preserved(): void
    {
        $other = $this->booking->replicate();
        $other->customer_id = Customer::create(['first_name' => 'Otro', 'email' => 'other@example.test'])->id;
        $other->fill($this->changes());
        $other->save();
        $this->reject(fn () => $this->scheduler->updateManual($this->booking, $this->changes(), $this->admin, noticeOverrideReason: 'No permite solapar'), field: 'booking');
        foreach ([['starts_at' => now()->subHour(), 'ends_at' => now()], ['starts_at' => null, 'ends_at' => null], ['ends_at' => $this->booking->starts_at]] as $changes) {
            $this->reject(fn () => $this->scheduler->updateManual($this->booking, $changes, $this->admin, noticeOverrideReason: 'No omite integridad'));
        }
        $this->booking->source->update(['is_active' => false]);
        $this->reject(fn () => $this->scheduler->updateManual($this->booking, $this->changes(), $this->admin, noticeOverrideReason: 'Origen inactivo'), field: 'service_id');
    }

    public function test_audit_failure_or_veto_rolls_back_the_booking(): void
    {
        foreach ([false, true] as $throw) {
            BookingEvent::creating(function (BookingEvent $event) use ($throw): bool {
                if ($event->type !== 'notice_override') {
                    return true;
                }
                $this->assertGreaterThan(0, DB::transactionLevel());
                if ($throw) {
                    throw new \RuntimeException('Audit unavailable');
                }

                return false;
            });
            try {
                $this->reject(fn () => $this->scheduler->updateManual($this->booking, $this->changes(), $this->admin, noticeOverrideReason: 'Debe auditarse'), \RuntimeException::class);
            } finally {
                BookingEvent::flushEventListeners();
            }
        }
    }
}
