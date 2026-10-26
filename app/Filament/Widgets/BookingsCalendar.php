<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\Bookings\BookingResource;
use App\Models\Booking;
use Guava\Calendar\Filament\CalendarWidget;
use Guava\Calendar\ValueObjects\CalendarEvent;
use Guava\Calendar\ValueObjects\FetchInfo;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

class BookingsCalendar extends CalendarWidget
{
    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 1;

    protected string|HtmlString|bool|null $heading = 'Calendario de reservas';

    public function getEvents(FetchInfo $info): Collection|array
    {
        return Booking::query()
            ->whereNotNull('starts_at')->whereNotNull('ends_at')
            ->whereColumn('ends_at', '>', 'starts_at')
            ->whereIn('status', ['pendiente', 'confirmada', 'realizada'])
            ->get()
            ->map(function (Booking $booking) {
                return CalendarEvent::make($booking)
                    ->title($this->getEventTitle($booking))
                    ->start($booking->starts_at)
                    ->end($booking->ends_at)
                    ->backgroundColor(match ($booking->status) {
                        'pendiente' => '#f59e0b',
                        'confirmada' => '#16a34a',
                        default => '#2563eb',
                    })
                    ->textColor('#111827')
                    ->url(BookingResource::getUrl('view', ['record' => $booking]));
            });
    }

    private function getEventTitle(Booking $booking): string
    {
        $service = $booking->service?->name ?? 'Reserva';
        $customer = $booking->customer?->first_name ?? 'Cliente';

        $status = match ($booking->status) {
            'pendiente' => 'Propuesta pendiente (no bloquea)',
            'confirmada' => 'Confirmada',
            default => 'Realizada',
        };

        return "{$status} - {$service} - {$customer}";
    }
}
