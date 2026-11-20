<?php

namespace Tests\Feature;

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
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\Concerns\ConfiguresManualBookingCalendar;
use Tests\Concerns\CreatesCrmUsers;
use Tests\Concerns\RebuildsMySqlDatabase;
use Tests\TestCase;

class BookingAuthorizationTest extends TestCase
{
    use ConfiguresManualBookingCalendar;
    use CreatesCrmUsers;
    use RebuildsMySqlDatabase;

    private BookingScheduler $scheduler;

    private User $manager;

    private Customer $customer;

    private Source $source;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->manager = $this->createCrmUser('manager');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->scheduler = app(BookingScheduler::class);
        $this->customer = Customer::create(['first_name' => 'Cliente', 'email' => 'cliente@example.test']);
        $this->source = Source::create(['name' => 'Web', 'slug' => 'web', 'api_token' => 'token', 'is_active' => true]);
        $this->configureManualBookingCalendar($this->source);
        $this->service = Service::create(['name' => 'Consulta']);
        $this->source->services()->attach($this->service, ['is_active' => true, 'duration_minutes' => 45]);
        $calendar = Mockery::mock(GoogleCalendarService::class);
        $calendar->shouldReceive('createEventFromBooking')->andReturn('test-event');
        $calendar->shouldReceive('updateEventFromBooking')->andReturnNull();
        $calendar->shouldReceive('deleteEvent')->andReturnNull();
        $this->app->instance(GoogleCalendarService::class, $calendar);
    }

    protected function tearDown(): void
    {
        DB::table('bookings')->delete();
        parent::tearDown();
    }

    private function actor(?string $role): User
    {
        return $role ? $this->createCrmUser($role) : User::factory()->create();
    }

    private function data(bool $scheduled = false): array
    {
        return [
            'customer_id' => $this->customer->id, 'source_id' => $this->source->id, 'service_id' => $this->service->id,
            'status' => 'pendiente', 'starts_at' => $scheduled ? now()->addDays(3)->setTime(10, 0) : null,
            'ends_at' => $scheduled ? now()->addDays(3)->setTime(10, 45) : null,
        ];
    }

    private function lead(): Interaction
    {
        return Interaction::create([
            'customer_id' => $this->customer->id, 'source_id' => $this->source->id, 'service_id' => $this->service->id,
            'status' => 'nuevo', 'message' => 'Solicitud original', 'booking_mode' => 'time_slots',
            'requested_date' => now()->addDays(2)->toDateString(), 'requested_time' => '11:15',
            'submitted_first_name' => 'Nombre original',
        ])->fresh();
    }

    private function snapshot(): array
    {
        $snapshot = [];
        foreach (['customers', 'interactions', 'bookings', 'booking_events', 'interaction_events', 'notifications'] as $table) {
            $snapshot[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        }

        return $snapshot;
    }

    private function denied(callable $operation): void
    {
        $before = $this->snapshot();
        try {
            $operation();
            $this->fail('Expected authorization denial');
        } catch (AuthorizationException $exception) {
            $this->assertSame($before, $this->snapshot(), 'Authorization denial must not write or emit events');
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
    public function test_manual_creation_matrix(?string $role, bool $privileged): void
    {
        $actor = $this->actor($role);
        foreach ([false, true] as $scheduled) {
            if ($role === null) {
                $this->denied(fn () => $this->scheduler->createManual($this->data($scheduled), $actor));
            } else {
                $booking = $this->scheduler->createManual($this->data($scheduled), $actor);
                $this->assertSame('pendiente', $booking->status);
                $this->assertSame($scheduled, $booking->starts_at !== null);
            }
        }
        $confirmedData = [...$this->data(true), 'status' => 'confirmada', 'starts_at' => now()->addDays(5)->setTime(10, 0), 'ends_at' => now()->addDays(5)->setTime(11, 0)];
        if ($privileged) {
            $this->assertSame('confirmada', $this->scheduler->createManual($confirmedData, $actor)->status);
        } else {
            $this->denied(fn () => $this->scheduler->createManual($confirmedData, $actor));
        }
    }

    #[DataProvider('roles')]
    public function test_effective_changes_and_undefined_operations_are_authorized(?string $role, bool $privileged): void
    {
        $actor = $this->actor($role);
        $booking = $this->scheduler->createManual($this->data(true), $this->manager)->fresh();
        $other = Customer::create(['first_name' => 'Otro', 'email' => 'otro@example.test']);
        if ($privileged) {
            $confirmed = $this->scheduler->confirm($booking, $actor)->fresh();
            $rescheduled = $this->scheduler->updateManual($confirmed, [
                'starts_at' => now()->addDays(4)->setTime(12, 0), 'ends_at' => now()->addDays(4)->setTime(13, 0),
            ], $actor)->fresh();
            $this->assertSame('12:00', $rescheduled->starts_at->format('H:i'));
            $cancelled = $this->scheduler->updateManual($rescheduled, ['status' => 'cancelada'], $actor);
            $this->assertSame('cancelada', $cancelled->status);
            $this->assertSame(1, $cancelled->events()->where('new_value', 'cancelada')->count());
            $booking = $this->scheduler->createManual([...$this->data(true), 'starts_at' => now()->addDays(7), 'ends_at' => now()->addDays(7)->addHour()], $this->manager)->fresh();
        } else {
            $this->denied(fn () => $this->scheduler->confirm($booking, $actor));
            foreach ([
                ['status' => 'confirmada'], ['status' => 'cancelada'],
                ['starts_at' => now()->addDays(4)], ['ends_at' => now()->addDays(4)->addHour()], ['duration_minutes' => 90],
                ['status' => 'confirmada', 'customer_id' => $other->id, 'starts_at' => now()->addDays(8), 'ends_at' => now()->addDays(8)->addHour()],
            ] as $changes) {
                $this->denied(fn () => $this->scheduler->updateManual($booking, $changes, $actor));
            }
            $this->denied(fn () => $this->scheduler->scheduleAndConfirm($booking, now()->addDays(6), 45, $actor));
        }
        $this->denied(fn () => $this->scheduler->updateManual($booking, ['customer_id' => $other->id], $actor));
        $this->denied(fn () => $this->scheduler->updateManual($booking, ['status' => 'realizada'], $actor));
        $this->denied(fn () => $this->scheduler->delete($booking, $actor));
    }

    public function test_missing_actor_never_falls_back_to_authenticated_user_or_system_context(): void
    {
        $this->actingAs($this->manager);
        $booking = $this->scheduler->createManual($this->data(true), $this->manager);
        $lead = $this->lead();
        $this->denied(fn () => $this->scheduler->createManual($this->data()));
        $this->denied(fn () => $this->scheduler->createFromInteraction($lead, ['status' => 'pendiente']));
        $this->denied(fn () => $this->scheduler->confirm($booking));
        $this->denied(fn () => $this->scheduler->updateManual($booking, ['notes' => 'Cambio']));
        $this->denied(fn () => $this->scheduler->scheduleAndConfirm($booking, now()->addDays(6), 45));
        $this->denied(fn () => $this->scheduler->delete($booking));
        foreach (['system', 'actor', 'context', 'google_event_id'] as $field) {
            $this->denied(fn () => $this->scheduler->createManual([...$this->data(), $field => true], $this->manager));
        }
        $this->denied(fn () => $this->scheduler->createManual([...$this->data(), 'interaction_id' => $lead->id], $this->manager));
    }

    #[DataProvider('roles')]
    public function test_conversion_matrix_and_originals_are_preserved(?string $role, bool $privileged): void
    {
        $actor = $this->actor($role);
        $lead = $this->lead();
        if ($role === null) {
            $this->denied(fn () => $this->scheduler->createFromInteraction($lead, ['status' => 'pendiente'], $actor));
        } else {
            $booking = $this->scheduler->createFromInteraction($lead, ['status' => 'pendiente'], $actor);
            $this->assertSame($lead->id, $booking->interaction_id);
            try {
                $this->scheduler->createFromInteraction($lead->fresh(), ['status' => 'pendiente'], $actor);
                $this->fail('Second conversion must fail');
            } catch (ValidationException $exception) {
                $this->assertSame(1, $lead->bookings()->count());
            }
        }
        $another = $this->lead();
        $before = $another->getRawOriginal();
        $data = ['status' => 'confirmada', 'starts_at' => now()->addDays(9)->setTime(10, 0), 'ends_at' => now()->addDays(9)->setTime(11, 0)];
        if ($privileged) {
            $this->assertSame('confirmada', $this->scheduler->createFromInteraction($another, $data, $actor)->status);
        } else {
            $this->denied(fn () => $this->scheduler->createFromInteraction($another, $data, $actor));
        }
        foreach (['message', 'requested_date', 'requested_time', 'submitted_first_name'] as $field) {
            $this->assertSame($before[$field], $another->fresh()->getRawOriginal($field));
        }
    }

    public function test_operator_livewire_creation_and_forged_actions_cannot_confirm_or_edit(): void
    {
        $operator = $this->actor('operator');
        $this->actingAs($operator);
        Livewire::test(CreateBooking::class)->fillForm([
            'customer_id' => $this->customer->id, 'source_id' => $this->source->id, 'service_id' => $this->service->id,
            'status' => 'pendiente', 'booking_date' => null, 'start_time' => null,
        ])->call('create')->assertHasNoFormErrors();
        $booking = Booking::sole();
        $before = $this->snapshot();
        Livewire::test(CreateBooking::class)->fillForm([
            'customer_id' => $this->customer->id, 'source_id' => $this->source->id, 'service_id' => $this->service->id,
            'status' => 'confirmada', 'booking_date' => now()->addDays(3)->toDateString(), 'start_time' => '10:00',
        ])->call('create')->assertHasFormErrors(['status']);
        Livewire::test(EditBooking::class, ['record' => $booking->id])->assertForbidden();
        Livewire::test(ViewBooking::class, ['record' => $booking->id])
            ->assertActionHidden('confirmRequest')->assertActionHidden('scheduleAndConfirm')
            ->call('mountAction', 'scheduleAndConfirm')->call('callMountedAction');
        $this->assertSame($before, $this->snapshot());
        $lead = $this->lead();
        Livewire::test(ViewInteraction::class, ['record' => $lead->id])
            ->callAction('createBooking', data: ['status' => 'confirmada', 'booking_date' => now()->addDays(5)->toDateString(), 'start_time' => '12:00'])
            ->assertHasActionErrors(['status']);
        $this->assertSame(0, $lead->bookings()->count());
        Livewire::test(ViewInteraction::class, ['record' => $lead->id])
            ->callAction('createBooking', data: ['status' => 'pendiente'])->assertHasNoActionErrors();
        $this->assertSame('pendiente', $lead->bookings()->sole()->status);
        $proposalLead = $this->lead();
        Livewire::test(ViewInteraction::class, ['record' => $proposalLead->id])
            ->callAction('createBooking', data: ['status' => 'pendiente',
                'booking_date' => now()->addDays(8)->toDateString(), 'start_time' => '13:00', 'duration_minutes' => 45])
            ->assertHasNoActionErrors();
        $this->assertSame('13:00', $proposalLead->bookings()->sole()->starts_at->format('H:i'));
    }

    public function test_token_integration_and_automatic_completion_do_not_require_a_human_actor(): void
    {
        $date = now()->addDays(5);
        $this->source->openingHours()->where('day_of_week', $date->dayOfWeekIso)->firstOrFail()->update(['closes_at' => '12:00']);
        $response = $this->withHeader('X-Aurora-Token', 'token')->postJson('/api/bookings', [
            'first_name' => 'Visitante', 'email' => 'visitante@example.test',
            'service_id' => $this->service->id, 'booking_mode' => 'time_slots',
            'requested_date' => $date->toDateString(), 'booking_time' => '10:00',
        ])->assertCreated()->assertJsonPath('data.status', 'pendiente');
        $booking = Booking::findOrFail($response->json('data.id'));
        $confirmed = $this->scheduler->confirm($booking, $this->manager)->fresh();
        $this->travelTo($confirmed->ends_at->copy()->addMinute());
        $this->artisan('aurora:complete-bookings')->assertExitCode(0);
        $this->assertSame('realizada', $booking->fresh()->status);
        $this->travelBack();
    }

    public function test_permission_revocation_after_mount_is_checked_again_on_execution(): void
    {
        $booking = $this->scheduler->createManual($this->data(true), $this->manager);
        $this->actingAs($this->manager);
        $page = Livewire::test(ViewBooking::class, ['record' => $booking->id])->mountAction('confirmRequest');
        $before = $this->snapshot();
        $this->manager->removeRole('manager');
        $page->call('callMountedAction'); // Filament may discard an action that is no longer authorized.
        $this->assertSame($before, $this->snapshot());
        $this->denied(fn () => $this->scheduler->confirm($booking, $this->manager));
    }

    public function test_combined_changes_require_each_capability_after_locking(): void
    {
        $booking = $this->scheduler->createManual($this->data(true), $this->manager);
        $actor = $this->actor('manager');
        Role::findByName('manager', 'web')->revokePermissionTo(CrmPermissions::RESCHEDULE_BOOKING);
        $this->denied(fn () => $this->scheduler->updateManual($booking, [
            'status' => 'confirmada', 'starts_at' => now()->addDays(8), 'ends_at' => now()->addDays(8)->addHour(),
        ], $actor));
        // Confirmation alone does not require changing the proposal.
        $this->assertSame('confirmada', $this->scheduler->confirm($booking, $actor)->status);
    }
}
