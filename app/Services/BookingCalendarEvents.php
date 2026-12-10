<?php

namespace App\Services;

use App\Filament\Resources\Bookings\BookingResource;
use App\Models\Booking;
use Guava\Calendar\ValueObjects\CalendarEvent;
use Guava\Calendar\ValueObjects\FetchInfo;
use Illuminate\Support\Collection;

class BookingCalendarEvents
{
    public const TIMEZONE = 'Europe/Madrid';

    public function forInterval(FetchInfo $info, ?int $serviceId = null, ?string $status = null): Collection
    {
        return Booking::query()
            ->with(['customer', 'service'])
            ->whereNotNull('starts_at')
            ->whereNotNull('ends_at')
            ->whereColumn('ends_at', '>', 'starts_at')
            ->where('starts_at', '<', $info->end)
            ->where('ends_at', '>', $info->start)
            ->when($serviceId, fn ($query) => $query->where('service_id', $serviceId))
            ->when($status, fn ($query) => $query->where('status', $status))
            ->when(! $status, fn ($query) => $query->whereIn('status', ['pendiente', 'confirmada', 'realizada']))
            ->orderBy('starts_at')
            ->get()
            ->map(fn (Booking $booking): CalendarEvent => CalendarEvent::make($booking)
                ->title($this->title($booking))
                ->start($booking->starts_at)
                ->end($booking->ends_at)
                ->timezone(self::TIMEZONE)
                ->backgroundColor(match ($booking->status) {
                    'pendiente' => '#f59e0b',
                    'confirmada' => '#16a34a',
                    'cancelada' => '#dc2626',
                    default => '#2563eb',
                })
                ->textColor('#111827')
                ->url(BookingResource::getUrl('view', ['record' => $booking])));
    }

    private function title(Booking $booking): string
    {
        $service = $booking->service?->name ?? 'Reserva';
        $customer = $booking->customer?->first_name ?? 'Cliente';

        $status = match ($booking->status) {
            'pendiente' => 'Propuesta pendiente (no bloquea)',
            'confirmada' => 'Confirmada',
            'cancelada' => 'Cancelada',
            default => 'Realizada',
        };

        return "{$status} - {$service} - {$customer}";
    }
}
