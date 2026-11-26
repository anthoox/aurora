<?php

namespace App\Filament\Schemas;

use App\Models\Booking;
use App\Services\BookingScheduler;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class BookingCalendarOverride
{
    public static function components(bool $alwaysConfirming = false): array
    {
        $available = function (Get $get, ?Model $record = null) use ($alwaysConfirming): bool {
            if (! Gate::allows('overrideBookingCalendar', Booking::class)) {
                return false;
            }

            if ($alwaysConfirming) {
                return true;
            }

            return $get('status') === 'confirmada'
                && (! $record instanceof Booking || self::changesSchedule([
                    'status' => $get('status'),
                    'source_id' => $get('source_id'),
                    'service_id' => $get('service_id'),
                    'booking_date' => $get('booking_date'),
                    'start_time' => $get('start_time'),
                    'duration_minutes' => $get('duration_minutes'),
                ], $record));
        };

        return [
            Toggle::make('authorize_calendar_override')
                ->label('Autorizar excepción de calendario')
                ->helperText('Autoriza solo esta operación. Los solapamientos siguen prohibidos.')
                ->default(false)
                ->live()
                ->visible($available)
                // Keep forged hidden values available for server-side authorization.
                ->dehydratedWhenHidden()
                ->afterStateUpdated(fn (Set $set) => $set('calendar_override_reason', null)),
            Textarea::make('calendar_override_reason')
                ->label('Motivo de la excepción')
                ->rows(3)
                ->maxLength(1000)
                ->visible(fn (Get $get, ?Model $record = null): bool => $available($get, $record) && (bool) $get('authorize_calendar_override'))
                ->required(fn (Get $get, ?Model $record = null): bool => $available($get, $record) && (bool) $get('authorize_calendar_override'))
                ->dehydratedWhenHidden(),
        ];
    }

    public static function reset(Set $set): void
    {
        $set('authorize_calendar_override', false);
        $set('calendar_override_reason', null);
    }

    public static function changesSchedule(array $data, Booking $record): bool
    {
        try {
            $attributes = app(BookingScheduler::class)->formData($data, $record);
        } catch (ValidationException) {
            // Incomplete schedules still need the regular form validation.
            return true;
        }

        $fields = ['status', 'source_id', 'service_id', 'starts_at', 'ends_at'];
        $candidate = clone $record;
        $candidate->fill(array_intersect_key($attributes, array_flip($fields)));

        return $candidate->isDirty($fields);
    }

    public static function takeReason(array &$data, bool $alwaysConfirming = false, array $rawState = []): ?string
    {
        // Actions with an entirely hidden schema omit validated form data.
        // Inspect only these two raw controls as well, so forged choices still reach the permission check.
        $data = [
            ...array_intersect_key($rawState, array_flip(['authorize_calendar_override', 'calendar_override_reason'])),
            ...$data,
        ];
        $selected = $data['authorize_calendar_override'] ?? false;
        $reason = $data['calendar_override_reason'] ?? null;
        unset($data['authorize_calendar_override'], $data['calendar_override_reason']);

        Validator::make(['authorize_calendar_override' => $selected], [
            'authorize_calendar_override' => ['boolean'],
        ])->validate();

        if (! $selected) {
            return null;
        }

        Gate::authorize('overrideBookingCalendar', Booking::class);
        if (! $alwaysConfirming && ($data['status'] ?? null) !== 'confirmada') {
            return null;
        }

        Validator::make(['calendar_override_reason' => $reason], [
            'calendar_override_reason' => ['nullable', 'string'],
        ])->validate();

        // The scheduler validates the reason and the actual exceptional operation.
        return $reason ?? '';
    }
}
