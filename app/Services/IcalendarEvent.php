<?php

namespace App\Services;

use App\Models\Booking;
use Carbon\CarbonInterface;

class IcalendarEvent
{
    public function __construct(private BookingCalendarEventData $data)
    {
    }

    public function for(Booking $booking): ?string
    {
        $event = $this->data->make($booking);
        if ($event === null) {
            return null;
        }

        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Aurora CRM//Bookings//ES',
            'CALSCALE:GREGORIAN',
            'BEGIN:VEVENT',
            'UID:'.$event['uid'],
            'DTSTAMP:'.gmdate('Ymd\THis\Z'),
            'DTSTART;TZID='.$event['timezone'].':'.$this->format($event['start']),
            'DTEND;TZID='.$event['timezone'].':'.$this->format($event['end']),
            'SUMMARY:'.$this->escape($event['title']),
            'DESCRIPTION:'.$this->escape("Referencia pública: {$event['reference']}\nLos cambios posteriores no se sincronizan automáticamente."),
        ];

        if ($event['location'] !== null) {
            $lines[] = 'LOCATION:'.$this->escape($event['location']);
        }

        $lines[] = 'END:VEVENT';
        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", array_map(fn (string $line): string => $this->fold($line), $lines))."\r\n";
    }

    private function format(CarbonInterface $date): string
    {
        return $date->format('Ymd\THis');
    }

    private function escape(string $value): string
    {
        return str_replace(["\\", "\r\n", "\r", "\n", ';', ','], ['\\\\', '\\n', '\\n', '\\n', '\\;', '\\,'], $value);
    }

    private function fold(string $line): string
    {
        $result = '';
        while (strlen($line) > 75) {
            $cut = 75;
            while ($cut > 0 && (ord($line[$cut]) & 0xC0) === 0x80) {
                $cut--;
            }
            $result .= substr($line, 0, $cut)."\r\n ";
            $line = substr($line, $cut);
        }

        return $result.$line;
    }
}
