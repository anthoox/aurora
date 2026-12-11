<?php

namespace App\Services;

use App\Jobs\SendBookingEmailDelivery;
use App\Models\Booking;
use App\Models\BookingEmailDelivery;
use App\Models\Service;
use App\Models\Source;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class BookingEmailDeliveryService
{
    public function createCancellation(Booking $booking, array $snapshot, int $eventId): ?BookingEmailDelivery
    {
        $booking->loadMissing(['customer', 'publicReferenceRecord']);
        $email = mb_strtolower(trim((string) $booking->customer?->email), 'UTF-8');
        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || $booking->status !== 'cancelada') return null;
        $eventKey = 'booking:'.$booking->getKey().':cancelled:'.$eventId;
        $payload = [
            'reference' => $booking->publicReference ?? 'sin referencia',
            'snapshot' => $this->scheduleSnapshot($snapshot),
        ];
        $delivery = BookingEmailDelivery::firstOrCreate(
            ['event_key' => $eventKey],
            ['booking_id' => $booking->getKey(), 'event_type' => 'booking_cancelled', 'recipient_email' => $email, 'payload' => $payload, 'status' => 'pending', 'available_at' => now()]
        );
        $this->dispatchAfterCommit($delivery);
        return $delivery;
    }
    public function createReschedule(Booking $booking, array $before, int $eventId): ?BookingEmailDelivery
    {
        $booking->loadMissing(['customer', 'service', 'publicReferenceRecord']);
        $email = mb_strtolower(trim((string) $booking->customer?->email), 'UTF-8');
        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || $booking->status !== 'confirmada'
            || ! $booking->starts_at || ! $booking->ends_at || $booking->ends_at->lessThanOrEqualTo($booking->starts_at)) {
            return null;
        }
        $eventKey = 'booking:'.$booking->getKey().':rescheduled:'.$eventId;
        $payload = [
            'reference' => $booking->publicReference ?? 'sin referencia',
            'google_calendar_url' => app(GoogleCalendarUrl::class)->for($booking),
            'before' => $this->scheduleSnapshot($before),
            'after' => $this->scheduleSnapshot([
                'service_id' => $booking->service_id, 'source_id' => $booking->source_id,
                'booking_mode' => $booking->booking_mode, 'starts_at' => $booking->starts_at,
                'ends_at' => $booking->ends_at,
            ]),
        ];
        $delivery = BookingEmailDelivery::firstOrCreate(
            ['event_key' => $eventKey],
            ['booking_id' => $booking->getKey(), 'event_type' => 'booking_rescheduled', 'recipient_email' => $email, 'payload' => $payload, 'status' => 'pending', 'available_at' => now()]
        );
        $this->dispatchAfterCommit($delivery);
        return $delivery;
    }

    private function scheduleSnapshot(array $data): array
    {
        $start = $data['starts_at'] ? \Carbon\CarbonImmutable::parse($data['starts_at'])->setTimezone(BookingCalendarEventData::TIMEZONE) : null;
        $end = $data['ends_at'] ? \Carbon\CarbonImmutable::parse($data['ends_at'])->setTimezone(BookingCalendarEventData::TIMEZONE) : null;
        return [
            'service' => Service::find($data['service_id'])?->name ?? 'Reserva',
            'source' => Source::find($data['source_id'])?->name ?? 'Origen',
            'mode' => $data['booking_mode'],
            'date' => $start?->format('d/m/Y'),
            'time' => $start && $end ? $start->format('H:i').' - '.$end->format('H:i') : null,
        ];
    }
    public function createConfirmation(Booking $booking): ?BookingEmailDelivery
    {
        $booking->loadMissing(['customer', 'service', 'publicReferenceRecord']);
        $email = mb_strtolower(trim((string) $booking->customer?->email), 'UTF-8');
        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || $booking->status !== 'confirmada'
            || ! $booking->starts_at || ! $booking->ends_at || $booking->ends_at->lessThanOrEqualTo($booking->starts_at)) {
            return null;
        }
        $eventKey = 'booking:'.$booking->getKey().':confirmed:'.max(1, (int) $booking->confirmation_cycle);
        $calendarUrl = app(GoogleCalendarUrl::class)->for($booking);
        $start = $booking->starts_at->copy()->setTimezone(BookingCalendarEventData::TIMEZONE);
        $end = $booking->ends_at->copy()->setTimezone(BookingCalendarEventData::TIMEZONE);
        $payload = [
            'service' => $booking->service?->name ?? 'Reserva',
            'date' => $start->format('d/m/Y'),
            'time' => $start->format('H:i').' - '.$end->format('H:i'),
            'reference' => $booking->publicReference ?? 'sin referencia',
            'google_calendar_url' => $calendarUrl,
        ];
        try {
            $delivery = BookingEmailDelivery::firstOrCreate(
                ['event_key' => $eventKey],
                ['booking_id' => $booking->getKey(), 'event_type' => 'booking_confirmed', 'recipient_email' => $email, 'payload' => $payload, 'status' => 'pending', 'available_at' => now()]
            );
        } catch (UniqueConstraintViolationException) {
            $delivery = BookingEmailDelivery::where('event_key', $eventKey)->first();
        }
        $this->dispatchAfterCommit($delivery);
        return $delivery;
    }

    public function dispatchAfterCommit(?BookingEmailDelivery $delivery): void
    {
        if (! $delivery || $delivery->status === 'sent') return;
        DB::afterCommit(function () use ($delivery): void {
            try { SendBookingEmailDelivery::dispatch($delivery->id)->afterCommit(); }
            catch (\Throwable $e) { Log::warning('Booking email enqueue failed', ['delivery_id' => $delivery->id]); }
        });
    }
}
