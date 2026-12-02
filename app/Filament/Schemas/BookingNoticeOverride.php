<?php

namespace App\Filament\Schemas;

use App\Models\Booking;
use App\Services\BookingSettingsService;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

class BookingNoticeOverride
{
    public static function changesNoticeOperation(array $data, ?Booking $record): bool
    {
        return $record?->status === 'confirmada'
            && BookingCalendarOverride::changesSchedule($data, $record);
    }

    private static function formData(Get $get): array
    {
        return collect(['status', 'source_id', 'service_id', 'booking_date', 'start_time', 'duration_minutes'])
            ->mapWithKeys(fn (string $field): array => [$field => $get($field)])->all();
    }

    public static function components(): array
    {
        $changing = fn (Get $get, ?Booking $record): bool => self::changesNoticeOperation(self::formData($get), $record);
        $available = fn (Get $get, ?Booking $record): bool => Gate::allows('overrideBookingNotice', Booking::class)
            && $changing($get, $record);

        return [
            Text::make(fn (Get $get, ?Booking $record): string => self::warning(self::formData($get), $record))
                ->color('warning')->columnSpanFull()
                ->visible(fn (Get $get, ?Booking $record): bool => $changing($get, $record)
                    && self::warning(self::formData($get), $record) !== ''),
            Toggle::make('authorize_notice_override')
                ->label('Autorizar excepción de antelación')
                ->helperText('Autoriza solo esta operación. Los permisos ordinarios y los solapamientos siguen vigentes.')
                ->default(false)->live()->visible($available)->dehydratedWhenHidden()
                ->dehydrated(fn (?Booking $record): bool => $record !== null)
                ->afterStateUpdated(fn (Set $set) => $set('notice_override_reason', null)),
            Textarea::make('notice_override_reason')
                ->label('Motivo de la excepción de antelación')->rows(3)->maxLength(1000)
                ->visible(fn (Get $get, ?Booking $record): bool => $available($get, $record) && (bool) $get('authorize_notice_override'))
                ->required(fn (Get $get, ?Booking $record): bool => $available($get, $record) && (bool) $get('authorize_notice_override'))
                ->dehydratedWhenHidden()->dehydrated(fn (?Booking $record): bool => $record !== null),
        ];
    }

    public static function warning(array $data, ?Booking $record): string
    {
        if (! self::changesNoticeOperation($data, $record) || ! $record->starts_at) {
            return '';
        }

        $settings = app(BookingSettingsService::class)->current();
        $messages = [];
        // This is advisory only. The scheduler rechecks the locked record and settings.
        $schedule = $data;
        $schedule['status'] = $record->status;
        foreach ([
            [BookingCalendarOverride::changesSchedule($schedule, $record), 'reschedule_notice_hours', 'reprogramar'],
            [($data['status'] ?? null) === 'cancelada', 'cancellation_notice_hours', 'cancelar'],
        ] as [$changing, $key, $operation]) {
            $hours = $settings[$key];
            if ($changing && $hours > 0 && CarbonImmutable::now('UTC')->greaterThan($record->starts_at->toImmutable()->utc()->subHours($hours))) {
                $messages[] = "Se incumple el plazo configurado de {$hours} horas para {$operation}, respecto al inicio original de la reserva.";
            }
        }

        return implode(' ', $messages);
    }

    public static function reset(Set $set): void
    {
        $set('authorize_notice_override', false);
        $set('notice_override_reason', null);
    }

    public static function takeReason(array &$data, Booking $record): ?string
    {
        $selected = $data['authorize_notice_override'] ?? false;
        $reason = $data['notice_override_reason'] ?? null;
        unset($data['authorize_notice_override'], $data['notice_override_reason']);

        // Hidden stale choices must never authorize a notes-only edit.
        if (! self::changesNoticeOperation($data, $record)) {
            return null;
        }
        Validator::make(['authorize_notice_override' => $selected], [
            'authorize_notice_override' => ['boolean'],
        ])->validate();
        if (! $selected) {
            return null;
        }
        Gate::authorize('overrideBookingNotice', $record);
        Validator::make(['notice_override_reason' => $reason], [
            'notice_override_reason' => ['nullable', 'string'],
        ])->validate();

        return $reason ?? '';
    }
}
