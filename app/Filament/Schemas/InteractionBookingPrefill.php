<?php

namespace App\Filament\Schemas;

use App\Models\Interaction;
use App\Services\BookingAvailabilityService;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

class InteractionBookingPrefill
{
    public static function data(Interaction $interaction): array
    {
        $service = $interaction->source?->services()->whereKey($interaction->service_id)
            ->wherePivot('is_active', true)->first();

        return [
            'booking_date' => in_array($interaction->booking_mode, ['date_only', 'time_slots'], true)
                ? $interaction->requested_date?->toDateString() : null,
            'start_time' => $interaction->booking_mode === 'time_slots'
                ? $interaction->requested_time : null,
            'duration_minutes' => $service?->hasValidBookingDuration() ? (int) $service->pivot->duration_minutes : 60,
            'status' => 'pendiente',
            'notes' => null,
            'authorize_calendar_override' => false,
            'calendar_override_reason' => null,
        ];
    }

    public static function warning(Interaction $interaction): ?string
    {
        $data = self::data($interaction);
        if (! $data['booking_date']) {
            return null;
        }

        $date = CarbonImmutable::parse($data['booking_date'], config('app.timezone'));
        $start = $data['start_time'] ? $date->setTimeFromTimeString($data['start_time']) : null;
        if ($start ? $start->lessThanOrEqualTo(now()) : $date->lessThan(today())) {
            return 'La preferencia original está en el pasado. Revisa la fecha y la hora antes de guardar.';
        }

        if (! $interaction->source?->is_active || ! $interaction->service) {
            return 'La preferencia original ya no está disponible. Revisa el origen y el servicio.';
        }

        try {
            $slots = app(BookingAvailabilityService::class)->availableSlots($interaction->source, $interaction->service, $date);
            $available = $start ? $slots->contains(fn (CarbonImmutable $slot): bool => $slot->equalTo($start)) : $slots->isNotEmpty();
        } catch (ValidationException|\LogicException) {
            $available = false;
        }

        return $available ? null : 'La preferencia original ya no está disponible. Revisa el horario; la confirmación validará la disponibilidad de nuevo.';
    }
}
