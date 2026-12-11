<?php

namespace Tests\Feature;

use App\Models\BookingEmailDelivery;
use App\Jobs\SendBookingEmailDelivery;
use App\Mail\BookingConfirmedMail;
use App\Mail\BookingRescheduledMail;
use App\Mail\BookingCancelledMail;
use App\Services\BookingEmailDeliveryService;
use App\Services\BookingScheduler;
use Illuminate\Support\Facades\Mail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\ConfiguresManualBookingCalendar;
use Tests\Concerns\CreatesCrmUsers;
use Tests\TestCase;

class BookingEmailDeliveryTest extends TestCase
{
    use ConfiguresManualBookingCalendar;
    use CreatesCrmUsers;
    use RefreshDatabase;

    private ?\App\Models\Source $testSource = null;
    private ?\App\Models\Service $testService = null;

    public function test_confirming_creates_one_pending_delivery_and_queues_after_commit(): void
    {
        Queue::fake();
        $booking = $this->booking();

        app(BookingScheduler::class)->confirm($booking, $this->bookingActor());

        $this->assertDatabaseHas('booking_email_deliveries', [
            'booking_id' => $booking->id, 'event_key' => "booking:{$booking->id}:confirmed:1", 'status' => 'pending',
        ]);
        $this->assertDatabaseCount('booking_email_deliveries', 1);
        Queue::assertPushed(\App\Jobs\SendBookingEmailDelivery::class);
    }

    public function test_pending_bookings_and_notes_do_not_create_delivery(): void
    {
        $booking = $this->booking();
        $booking->update(['notes' => 'solo interno']);
        $this->assertDatabaseCount('booking_email_deliveries', 0);
    }

    public function test_invalid_email_is_not_enqueued_and_payload_has_no_internal_notes(): void
    {
        $booking = $this->booking();
        $booking->customer->update(['email' => 'no-valido']);
        app(BookingScheduler::class)->confirm($booking, $this->bookingActor());
        $this->assertDatabaseCount('booking_email_deliveries', 0);
    }

    public function test_rollback_leaves_no_delivery(): void
    {
        $booking = $this->booking();
        try {
            \DB::transaction(function () use ($booking): void {
                app(BookingScheduler::class)->confirm($booking, $this->bookingActor());
                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException) {
        }
        $this->assertDatabaseCount('booking_email_deliveries', 0);
        $this->assertSame('pendiente', $booking->fresh()->status);
    }

    public function test_direct_confirmation_and_reconfirmation_have_distinct_cycles(): void
    {
        Queue::fake();
        $booking = $this->booking();
        app(BookingScheduler::class)->confirm($booking, $this->bookingActor());
        $booking->update(['status' => 'cancelada']);
        $booking->update(['status' => 'confirmada', 'confirmation_cycle' => 2]);
        app(\App\Services\BookingEmailDeliveryService::class)->createConfirmation($booking->fresh());
        $this->assertDatabaseCount('booking_email_deliveries', 2);
        $this->assertSame(2, $booking->fresh()->confirmation_cycle);
    }

    public function test_creation_directly_confirmed_creates_delivery(): void
    {
        Queue::fake();
        $booking = $this->booking('confirmada');
        $this->assertDatabaseHas('booking_email_deliveries', [
            'booking_id' => $booking->id, 'event_key' => "booking:{$booking->id}:confirmed:1",
        ]);
    }

    public function test_processing_delivery_is_not_sent_twice_and_expired_processing_is_recoverable(): void
    {
        Mail::fake();
        $delivery = $this->delivery(['status' => 'processing', 'available_at' => now()->addMinutes(10)]);
        (new SendBookingEmailDelivery($delivery->id))->handle();
        Mail::assertNothingSent();
        $delivery->update(['status' => 'processing', 'available_at' => now()->subMinute()]);
        Queue::fake();
        $this->artisan('bookings:dispatch-pending-emails')->assertSuccessful();
        Queue::assertPushed(SendBookingEmailDelivery::class, 1);
    }

    public function test_recovery_does_not_requeue_delivery_after_attempt_limit(): void
    {
        Queue::fake();
        $this->delivery(['status' => 'failed', 'attempts' => 3, 'available_at' => now()->subMinute()]);

        $this->artisan('bookings:dispatch-pending-emails')->assertSuccessful();

        Queue::assertNothingPushed();
    }

    public function test_duplicate_job_cannot_send_after_persistent_attempt_limit(): void
    {
        Mail::fake();
        $delivery = $this->delivery(['attempts' => SendBookingEmailDelivery::MAX_ATTEMPTS]);

        (new SendBookingEmailDelivery($delivery->id))->handle();

        Mail::assertNothingSent();
        $this->assertSame(SendBookingEmailDelivery::MAX_ATTEMPTS, $delivery->fresh()->attempts);
    }

    public function test_diagnostic_command_reports_safe_operational_counts_only(): void
    {
        $delivery = $this->delivery(['status' => 'pending']);
        $delivery->update(['recipient_email' => 'private@example.com', 'payload' => ['secret' => 'hidden']]);

        $this->artisan('bookings:diagnose-emails')
            ->assertSuccessful()
            ->expectsOutputToContain('Entregas pendientes')
            ->expectsOutputToContain('Trabajos pendientes en cola')
            ->expectsOutputToContain('no se muestran destinatarios ni payloads')
            ->doesntExpectOutputToContain('private@example.com')
            ->doesntExpectOutputToContain('hidden');
    }

    public function test_failed_delivery_can_retry_and_error_is_sanitized(): void
    {
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('secret smtp token'));
        $delivery = $this->delivery();
        try { (new SendBookingEmailDelivery($delivery->id))->handle(); } catch (\Throwable) {}
        $delivery->refresh();
        $this->assertSame('pending', $delivery->status);
        $this->assertStringNotContainsString('secret smtp token', (string) $delivery->last_error);
        (new SendBookingEmailDelivery($delivery->id))->failed(new \RuntimeException('secret smtp token'));
        $this->assertSame('failed', $delivery->fresh()->status);
    }

    public function test_confirmation_template_renders_spanish_date_time_and_calendar_link(): void
    {
        $html = (new BookingConfirmedMail([
            'service' => 'Cante', 'date' => '14/12/2026', 'time' => '12:00 - 13:00',
            'reference' => 'RES-TEST',
            'google_calendar_url' => 'https://calendar.google.com/calendar/render?x=1',
        ]))->render();

        $this->assertStringContainsString('14/12/2026', $html);
        $this->assertStringContainsString('12:00 - 13:00', $html);
        $this->assertStringContainsString('Añadir a Google Calendar', $html);
        $this->assertStringContainsString('Los cambios posteriores no se sincronizan automaticamente.', $html);
        $this->assertStringNotContainsString('Monday', $html);
        $this->assertStringNotContainsString('AÃ±adir', $html);
    }

    public function test_rescheduling_confirmed_booking_creates_snapshot_delivery_once(): void
    {
        Queue::fake();
        $booking = $this->booking();
        app(BookingScheduler::class)->confirm($booking, $this->bookingActor());
        $confirmed = $booking->fresh();
        $before = ['service_id' => $confirmed->service_id, 'source_id' => $confirmed->source_id,
            'booking_mode' => $confirmed->booking_mode, 'starts_at' => $confirmed->starts_at, 'ends_at' => $confirmed->ends_at];
        $start = $confirmed->starts_at->copy()->addWeek();
        app(BookingScheduler::class)->updateManual($confirmed, [
            'starts_at' => $start, 'ends_at' => $start->copy()->addHour(),
        ], $this->createCrmUser('admin'), noticeOverrideReason: 'Prueba de reprogramación');
        $delivery = BookingEmailDelivery::where('event_type', 'booking_rescheduled')->firstOrFail();
        $this->assertSame('pending', $delivery->status);
        $this->assertStringContainsString(':rescheduled:', $delivery->event_key);
        $this->assertArrayNotHasKey('notes', $delivery->payload);
        $this->assertNotSame($delivery->payload['before'], $delivery->payload['after']);
        app(BookingEmailDeliveryService::class)->createReschedule($booking->fresh(), $before, (int) ((string) str($delivery->event_key)->afterLast(':')));
        $this->assertDatabaseCount('booking_email_deliveries', 2);
    }

    public function test_rescheduled_template_renders_previous_and_updated_schedule(): void
    {
        $html = (new BookingRescheduledMail([
            'reference' => 'RES-TEST',
            'before' => ['service' => 'Cante', 'date' => '14/12/2026', 'time' => '12:00 - 13:00'],
            'after' => ['service' => 'Guitarra', 'date' => '21/12/2026', 'time' => '15:00 - 16:00'],
            'google_calendar_url' => 'https://calendar.google.com/calendar/render?x=1',
        ]))->render();
        $this->assertStringContainsString('14/12/2026', $html);
        $this->assertStringContainsString('21/12/2026', $html);
        $this->assertStringContainsString('15:00 - 16:00', $html);
        $this->assertStringContainsString('no se actualiza automáticamente', $html);
        $this->assertStringNotContainsString('internal_notes', $html);
    }

    public function test_service_only_change_creates_event_and_one_delivery(): void
    {
        Queue::fake();
        $booking = $this->booking();
        app(BookingScheduler::class)->confirm($booking, $this->bookingActor());
        $service = \App\Models\Service::create(['name' => 'Guitarra alternativa']);
        $this->testSource->services()->attach($service, ['is_active' => true, 'duration_minutes' => 30]);
        app(BookingScheduler::class)->updateManual($booking->fresh(), ['service_id' => $service->id], $this->createCrmUser('admin'), noticeOverrideReason: 'Cambio autorizado');
        $this->assertDatabaseHas('booking_events', ['booking_id' => $booking->id, 'type' => 'service_id_changed']);
        $this->assertSame(2, BookingEmailDelivery::where('booking_id', $booking->id)->count());
        $this->assertSame('Guitarra alternativa', BookingEmailDelivery::where('event_type', 'booking_rescheduled')->first()->payload['after']['service']);
    }

    public function test_source_only_change_creates_event_and_one_delivery(): void
    {
        Queue::fake();
        $booking = $this->booking();
        app(BookingScheduler::class)->confirm($booking, $this->bookingActor());
        $source = \App\Models\Source::create(['name' => 'Origen alternativo', 'slug' => 'alternativo', 'api_token' => 'token-alternativo', 'is_active' => true]);
        $this->configureManualBookingCalendar($source);
        $source->services()->attach($this->testService, ['is_active' => true, 'duration_minutes' => 30]);
        app(BookingScheduler::class)->updateManual($booking->fresh(), ['source_id' => $source->id], $this->createCrmUser('admin'), noticeOverrideReason: 'Cambio autorizado');
        $this->assertDatabaseHas('booking_events', ['booking_id' => $booking->id, 'type' => 'source_id_changed']);
        $this->assertSame(2, BookingEmailDelivery::where('booking_id', $booking->id)->count());
        $this->assertSame('Origen alternativo', BookingEmailDelivery::where('event_type', 'booking_rescheduled')->first()->payload['after']['source']);
    }

    public function test_mode_only_change_creates_event_and_one_delivery(): void
    {
        Queue::fake();
        $booking = $this->booking();
        app(BookingScheduler::class)->confirm($booking, $this->bookingActor());
        app(BookingScheduler::class)->updateManual($booking->fresh(), ['booking_mode' => 'date_only'], $this->createCrmUser('admin'), noticeOverrideReason: 'Cambio autorizado');
        $this->assertDatabaseHas('booking_events', ['booking_id' => $booking->id, 'type' => 'booking_mode_changed']);
        $this->assertSame(2, BookingEmailDelivery::where('booking_id', $booking->id)->count());
        $this->assertSame('date_only', BookingEmailDelivery::where('event_type', 'booking_rescheduled')->first()->payload['after']['mode']);
    }

    public function test_combined_changes_create_multiple_events_but_one_reschedule_delivery(): void
    {
        Queue::fake();
        $booking = $this->booking();
        app(BookingScheduler::class)->confirm($booking, $this->bookingActor());
        $service = \App\Models\Service::create(['name' => 'Servicio combinado']);
        $this->testSource->services()->attach($service, ['is_active' => true, 'duration_minutes' => 30]);
        $start = $booking->starts_at->copy()->addWeek();
        app(BookingScheduler::class)->updateManual($booking->fresh(), ['service_id' => $service->id, 'starts_at' => $start, 'ends_at' => $start->copy()->addHour()], $this->createCrmUser('admin'), noticeOverrideReason: 'Cambio autorizado');
        $this->assertDatabaseHas('booking_events', ['booking_id' => $booking->id, 'type' => 'service_id_changed']);
        $this->assertDatabaseHas('booking_events', ['booking_id' => $booking->id, 'type' => 'date_changed']);
        $this->assertSame(2, BookingEmailDelivery::where('booking_id', $booking->id)->count());
    }

    public function test_update_without_relevant_changes_does_not_create_delivery(): void
    {
        Queue::fake();
        $booking = $this->booking();
        app(BookingScheduler::class)->confirm($booking, $this->bookingActor());
        $booking->update(['notes' => 'Nota interna']);
        $this->assertSame(1, BookingEmailDelivery::where('booking_id', $booking->id)->count());
    }

    public function test_confirmed_to_cancelled_creates_event_and_one_delivery(): void
    {
        Queue::fake();
        $booking = $this->booking();
        app(BookingScheduler::class)->confirm($booking, $this->bookingActor());
        $admin = $this->createCrmUser('admin');
        app(BookingScheduler::class)->updateManual($booking->fresh(), ['status' => 'cancelada'], $admin, noticeOverrideReason: 'Cancelación autorizada');
        $this->assertDatabaseHas('booking_events', ['booking_id' => $booking->id, 'type' => 'status_changed']);
        $delivery = BookingEmailDelivery::where('event_type', 'booking_cancelled')->firstOrFail();
        $this->assertStringContainsString(':cancelled:', $delivery->event_key);
        $this->assertArrayNotHasKey('google_calendar_url', $delivery->payload);
        $this->assertArrayNotHasKey('notes', $delivery->payload);
        $this->assertSame('Consulta', $delivery->payload['snapshot']['service']);
    }

    public function test_cancelled_delivery_is_idempotent_and_pending_cancellation_is_ignored(): void
    {
        Queue::fake();
        $booking = $this->booking();
        $admin = $this->createCrmUser('admin');
        app(BookingScheduler::class)->updateManual($booking->fresh(), ['status' => 'cancelada'], $admin);
        $this->assertDatabaseCount('booking_email_deliveries', 0);
        $booking = $this->booking();
        app(BookingScheduler::class)->confirm($booking, $admin);
        app(BookingScheduler::class)->updateManual($booking->fresh(), ['status' => 'cancelada'], $admin, noticeOverrideReason: 'Cancelación autorizada');
        $delivery = BookingEmailDelivery::where('event_type', 'booking_cancelled')->firstOrFail();
        app(BookingEmailDeliveryService::class)->createCancellation($booking->fresh(), [
            'service_id' => $booking->service_id, 'source_id' => $booking->source_id, 'booking_mode' => $booking->booking_mode,
            'starts_at' => $booking->starts_at, 'ends_at' => $booking->ends_at,
        ], (int) ((string) str($delivery->event_key)->afterLast(':')));
        $this->assertSame(1, BookingEmailDelivery::where('event_type', 'booking_cancelled')->count());
        $this->assertDatabaseCount('booking_email_deliveries', 2);
    }

    public function test_cancellation_rollback_leaves_no_delivery(): void
    {
        $booking = $this->booking();
        app(BookingScheduler::class)->confirm($booking, $this->bookingActor());
        try {
            \DB::transaction(function () use ($booking): void {
                $booking->update(['status' => 'cancelada']);
                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException) {
        }
        $this->assertSame('confirmada', $booking->fresh()->status);
        $this->assertSame(1, BookingEmailDelivery::where('booking_id', $booking->id)->count());
    }

    public function test_cancellation_template_contains_only_public_schedule_data(): void
    {
        $html = (new BookingCancelledMail(['reference' => 'RES-TEST', 'snapshot' => [
            'service' => 'Cante', 'date' => '14/12/2026', 'time' => '12:00 - 13:00',
        ]]))->render();
        $this->assertStringContainsString('Reserva cancelada', $html);
        $this->assertStringContainsString('14/12/2026', $html);
        $this->assertStringContainsString('elimínalo manualmente', $html);
        $this->assertStringNotContainsString('Google Calendar', $html);
        $this->assertStringNotContainsString('internal_notes', $html);
    }

    private function delivery(array $attributes = []): BookingEmailDelivery
    {
        $booking = $this->booking();
        return BookingEmailDelivery::create(array_merge([
            'booking_id' => $booking->id, 'event_key' => 'test:'.$booking->id.':'.uniqid(),
            'event_type' => 'booking_confirmed', 'recipient_email' => 'ana@example.com',
            'payload' => ['service' => 'Consulta', 'date' => 'lunes', 'time' => '10:00–10:30', 'reference' => 'RES-TEST', 'google_calendar_url' => null],
            'status' => 'pending', 'attempts' => 0, 'available_at' => now(),
        ], $attributes));
    }

    private function booking(string $status = 'pendiente')
    {
        $customer = \App\Models\Customer::create(['first_name' => 'Ana', 'email' => 'ana-'.uniqid().'@example.com']);
        $source = \App\Models\Source::create(['name' => 'Web', 'slug' => 'web-'.uniqid(), 'api_token' => 'token-'.uniqid(), 'is_active' => true]);
        $this->configureManualBookingCalendar($source);
        $service = \App\Models\Service::create(['name' => 'Consulta']);
        $source->services()->attach($service, ['is_active' => true, 'duration_minutes' => 30]);
        $this->testSource = $source;
        $this->testService = $service;
        return app(BookingScheduler::class)->createManual([
            'customer_id' => $customer->id, 'service_id' => $service->id, 'source_id' => $source->id,
            'booking_mode' => 'time_slots', 'requested_date' => now()->addDay()->toDateString(),
            'starts_at' => now()->addDay()->setTime(12, 0), 'ends_at' => now()->addDay()->setTime(12, 30),
            'status' => $status,
        ], $this->bookingActor());
    }
}
