<?php

namespace App\Services;

use App\Models\Booking;
use Carbon\CarbonInterface;

class BookingCalendarEventData
{
    public const TIMEZONE = 'Europe/Madrid';

    public function supports(Booking $booking): bool
    {
        return $booking->status === 'confirmada'
            && $booking->starts_at instanceof CarbonInterface
            && $booking->ends_at instanceof CarbonInterface
            && $booking->ends_at->greaterThan($booking->starts_at);
    }

    public function make(Booking $booking): ?array
    {
        if (! $this->supports($booking)) {
            return null;
        }

        $location = data_get($booking->custom_fields, 'location');

        return [
            'uid' => "booking-{$booking->getKey()}@aurora",
            'title' => 'Reserva - '.($booking->service?->name ?? 'Reserva'),
            'reference' => $booking->publicReference ?? 'sin referencia',
            'start' => $booking->starts_at->copy()->setTimezone(self::TIMEZONE),
            'end' => $booking->ends_at->copy()->setTimezone(self::TIMEZONE),
            'location' => is_string($location) && trim($location) !== '' ? trim($location) : null,
            'timezone' => self::TIMEZONE,
        ];
    }
}
