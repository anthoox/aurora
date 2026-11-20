<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Customer;
use App\Models\Service;
use App\Models\Source;
use App\Services\BookingScheduler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\ConfiguresManualBookingCalendar;
use Tests\Concerns\CreatesCrmUsers;
use Tests\TestCase;

class BookingSchedulingTest extends TestCase
{
    use ConfiguresManualBookingCalendar;
    use CreatesCrmUsers;
    use RefreshDatabase;

    public function test_a_request_only_booking_can_be_scheduled_and_confirmed(): void
    {
        $booking = $this->dateOnlyBooking();
        $booking->update(['booking_mode' => 'request_only', 'requested_date' => null]);
        $startsAt = now()->addDays(2)->setTime(17, 30);

        app(BookingScheduler::class)->scheduleAndConfirm($booking, $startsAt, 45, actor: $this->bookingActor());

        $booking->refresh();
        $this->assertSame('request_only', $booking->booking_mode);
        $this->assertSame('confirmada', $booking->status);
        $this->assertNull($booking->requested_date);
        $this->assertTrue($booking->starts_at->equalTo($startsAt));
        $this->assertTrue($booking->ends_at->equalTo($startsAt->copy()->addMinutes(45)));
    }

    public function test_a_request_only_booking_cannot_be_confirmed_without_a_schedule(): void
    {
        $booking = $this->dateOnlyBooking();
        $booking->update(['booking_mode' => 'request_only', 'requested_date' => null]);

        $this->expectException(ValidationException::class);

        $booking->update(['status' => 'confirmada']);
    }

    public function test_a_date_only_request_can_be_scheduled_and_confirmed(): void
    {
        $booking = $this->dateOnlyBooking();
        $startsAt = now()->addDay()->setTime(17, 30);

        app(BookingScheduler::class)->scheduleAndConfirm($booking, $startsAt, 30, actor: $this->bookingActor());

        $booking->refresh();

        $this->assertSame('date_only', $booking->booking_mode);
        $this->assertSame('confirmada', $booking->status);
        $this->assertTrue($booking->starts_at->equalTo($startsAt));
        $this->assertTrue($booking->ends_at->equalTo($startsAt->copy()->addMinutes(30)));
        $this->assertSame(now()->addDay()->toDateString(), $booking->requested_date->toDateString());
    }

    public function test_a_booking_cannot_be_confirmed_without_a_complete_schedule(): void
    {
        $booking = $this->dateOnlyBooking();

        $this->expectException(ValidationException::class);

        $booking->update(['status' => 'confirmada']);
    }

    public function test_the_end_must_be_after_the_start(): void
    {
        $booking = $this->dateOnlyBooking();
        $startsAt = now()->addDay();

        $this->expectException(ValidationException::class);

        $booking->update([
            'starts_at' => $startsAt,
            'ends_at' => $startsAt,
        ]);
    }

    private function dateOnlyBooking(): Booking
    {
        $customer = Customer::create([
            'first_name' => 'Ana',
            'email' => 'ana@example.com',
        ]);

        $source = Source::create(['name' => 'Web', 'slug' => 'web', 'api_token' => 'token', 'is_active' => true]);
        $this->configureManualBookingCalendar($source);
        $service = Service::create(['name' => 'Servicio']);
        $source->services()->attach($service, ['is_active' => true, 'duration_minutes' => 30]);

        return Booking::create([
            'source_id' => $source->id, 'service_id' => $service->id,
            'customer_id' => $customer->id,
            'booking_mode' => 'date_only',
            'requested_date' => now()->addDay()->toDateString(),
            'status' => 'pendiente',
        ]);
    }
}
