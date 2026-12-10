<?php

namespace App\Services;

use App\Models\Booking;
use Carbon\CarbonInterface;

class GoogleCalendarUrl
{
    public const TIMEZONE = BookingCalendarEventData::TIMEZONE;

    public function __construct(private BookingCalendarEventData $data)
    {
    }

    public function supports(Booking $booking): bool
    {
        return $this->data->supports($booking);
    }

    public function for(Booking $booking): ?string
    {
        $event = $this->data->make($booking);
        if ($event === null) {
            return null;
        }

        $query = [
            'action' => 'TEMPLATE',
            'text' => $event['title'],
            'dates' => $this->format($event['start']).'/' . $this->format($event['end']),
            'ctz' => self::TIMEZONE,
            'details' => "Referencia pública: {$event['reference']}\nLos cambios posteriores no se sincronizan automáticamente.",
        ];

        if ($event['location'] !== null) {
            $query['location'] = $event['location'];
        }

        return 'https://calendar.google.com/calendar/render?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    private function format(CarbonInterface $date): string
    {
        return $date->copy()->setTimezone(self::TIMEZONE)->format('Ymd\THis');
    }
}
