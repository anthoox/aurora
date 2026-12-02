<?php

namespace App\Filament\Resources\Bookings\Schemas;

use App\Models\Booking;
use App\Models\BookingEvent;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class BookingInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Resumen de reserva')
                    ->schema([
                        TextEntry::make('publicReferenceRecord.public_reference')
                            ->label('Referencia')
                            ->placeholder('Sin referencia')
                            ->copyable(),

                        TextEntry::make('id')
                            ->label('ID interno')
                            ->formatStateUsing(fn ($state) => 'RES-'.$state),

                        TextEntry::make('status')
                            ->label('Estado')
                            ->badge()
                            ->color(fn (string $state): string => match ($state) {
                                'pendiente' => 'warning',
                                'confirmada' => 'success',
                                'cancelada' => 'danger',
                                'realizada' => 'info',
                                default => 'gray',
                            }),

                        TextEntry::make('starts_at')
                            ->label('Fecha y hora')
                            ->dateTime('d/m/Y H:i')
                            ->placeholder('Hora pendiente de asignar'),

                        TextEntry::make('requested_date')
                            ->label('Fecha solicitada')
                            ->date('d/m/Y')
                            ->placeholder('Sin fecha solicitada'),

                        TextEntry::make('booking_mode')
                            ->label('Modalidad')
                            ->badge()
                            ->formatStateUsing(fn (string $state): string => match ($state) {
                                'request_only' => 'Solicitud sin fecha',
                                'date_only' => 'Solicitud por fecha',
                                'time_slots' => 'Reserva con horario',
                                default => $state,
                            }),

                        TextEntry::make('duration')
                            ->label('Duración')
                            ->state(function ($record): string {
                                if (! $record->starts_at || ! $record->ends_at) {
                                    return 'Sin duración';
                                }

                                $minutes = (int) $record->starts_at->diffInMinutes($record->ends_at);

                                if ($minutes < 60) {
                                    return "{$minutes} minutos";
                                }

                                $hours = intdiv($minutes, 60);
                                $remainingMinutes = $minutes % 60;

                                return $remainingMinutes === 0
                                    ? ($hours === 1 ? '1 hora' : "{$hours} horas")
                                    : "{$hours} h {$remainingMinutes} min";
                            }),
                        TextEntry::make('participants_count')
                            ->label('Participantes')
                            ->badge()
                            ->color('info'),

                        TextEntry::make('language')
                            ->label('Idioma')
                            ->formatStateUsing(fn (?string $state): string => match ($state) {
                                'es' => 'Español',
                                'en' => 'Inglés',
                                'fr' => 'Francés',
                                'de' => 'Alemán',
                                'it' => 'Italiano',
                                default => '-',
                            }),

                        TextEntry::make('level')
                            ->label('Nivel')
                            ->formatStateUsing(fn (?string $state): string => match ($state) {
                                'beginner' => 'Principiante',
                                'intermediate' => 'Intermedio',
                                'advanced' => 'Avanzado',
                                'professional' => 'Profesional',
                                default => '-',
                            }),
                    ])
                    ->columns(4),

                Section::make('Cliente')
                    ->schema([
                        TextEntry::make('customer.first_name')
                            ->label('Nombre'),

                        TextEntry::make('customer.last_name')
                            ->label('Apellidos')
                            ->placeholder('Sin apellidos'),

                        TextEntry::make('customer.email')
                            ->label('Email'),

                        TextEntry::make('customer.phone')
                            ->label('Teléfono')
                            ->placeholder('Sin teléfono'),
                    ])
                    ->columns(2),

                Section::make('Servicio y origen')
                    ->schema([
                        TextEntry::make('service.name')
                            ->label('Servicio')
                            ->placeholder('Sin servicio'),

                        TextEntry::make('source.name')
                            ->label('Origen')
                            ->badge()
                            ->placeholder('Sin origen'),

                        TextEntry::make('interaction.id')
                            ->label('Lead relacionado')
                            ->formatStateUsing(fn ($state) => $state ? 'INT-'.$state : null)
                            ->placeholder('Reserva directa'),
                    ])
                    ->columns(3),

                Section::make('Google Calendar')
                    ->schema([
                        TextEntry::make('google_event_id')
                            ->label('Evento Google')
                            ->placeholder('No sincronizado'),

                        TextEntry::make('google_synced_at')
                            ->label('Última sincronización')
                            ->dateTime('d/m/Y H:i')
                            ->placeholder('Sin sincronizar'),
                    ])
                    ->columns(2),

                Section::make('Notas internas')
                    ->schema([
                        TextEntry::make('notes')
                            ->label('')
                            ->placeholder('Sin notas internas')
                            ->columnSpanFull(),
                    ]),

                Section::make('Mensaje del cliente')
                    ->schema([
                        TextEntry::make('customer_message')
                            ->label('')
                            ->placeholder('Sin mensaje del cliente')
                            ->columnSpanFull(),
                    ]),

                Section::make('Campos del formulario')
                    ->visible(fn (Booking $record): bool => filled($record->custom_fields))
                    ->schema([
                        RepeatableEntry::make('custom_fields')
                            ->hiddenLabel()
                            ->schema([
                                TextEntry::make('label')
                                    ->label('Campo'),
                                TextEntry::make('value')
                                    ->label('Respuesta')
                                    ->formatStateUsing(fn (mixed $state): string => is_bool($state)
                                        ? ($state ? 'Sí' : 'No')
                                        : (string) $state),
                            ])
                            ->columns(2),
                    ]),

                Section::make('Excepciones de antelación')
                    ->visible(fn (Booking $record): bool => $record->events()->where('type', 'notice_override')->exists())
                    ->schema([
                        RepeatableEntry::make('notice_overrides')
                            ->hiddenLabel()
                            ->state(fn (Booking $record): array => $record->events()
                                ->where('type', 'notice_override')->with('user')->orderByDesc('id')->get()
                                ->map(fn (BookingEvent $event): array => [
                                    'created_at' => $event->created_at,
                                    'responsible' => $event->metadata['actor_name'] ?? $event->user?->name ?? 'Usuario eliminado',
                                    'reason' => $event->metadata['reason'] ?? null,
                                    'operation' => match ($event->metadata['operation'] ?? null) {
                                        'reschedule' => 'Reprogramación',
                                        'cancel' => 'Cancelación',
                                        'reschedule_and_cancel' => 'Reprogramación y cancelación',
                                        default => 'Operación no registrada',
                                    },
                                    'violations' => $event->metadata['violations'] ?? [],
                                    'before' => $event->metadata['before'] ?? [],
                                    'after' => $event->metadata['after'] ?? [],
                                ])->all())
                            ->schema([
                                TextEntry::make('created_at')->label('Fecha de autorización')->dateTime('d/m/Y H:i T'),
                                TextEntry::make('responsible')->label('Responsable'),
                                TextEntry::make('operation')->label('Operación'),
                                TextEntry::make('reason')->label('Motivo')->placeholder('No registrado')->columnSpanFull(),
                                RepeatableEntry::make('violations')->label('Plazos incumplidos')->columnSpanFull()
                                    ->schema([
                                        TextEntry::make('operation')->label('Operación')
                                            ->formatStateUsing(fn (string $state): string => $state === 'cancel' ? 'Cancelación' : 'Reprogramación'),
                                        TextEntry::make('notice_hours')->label('Plazo configurado')->suffix(' horas'),
                                        TextEntry::make('deadline')->label('Límite para operar')->dateTime('d/m/Y H:i:s T'),
                                        TextEntry::make('checked_at')->label('Instante de validación')->dateTime('d/m/Y H:i:s T'),
                                    ])->columns(2),
                                TextEntry::make('before.starts_at')->label('Inicio anterior')->dateTime('d/m/Y H:i T')->placeholder('Sin horario previo'),
                                TextEntry::make('before.ends_at')->label('Fin anterior')->dateTime('d/m/Y H:i T')->placeholder('Sin horario previo'),
                                TextEntry::make('after.starts_at')->label('Nuevo inicio')->dateTime('d/m/Y H:i T')->placeholder('No registrado'),
                                TextEntry::make('after.ends_at')->label('Nuevo fin')->dateTime('d/m/Y H:i T')->placeholder('No registrado'),
                            ])->columns(2),
                    ]),

                Section::make('Excepciones de calendario')
                    ->visible(fn (Booking $record): bool => $record->events()->where('type', 'calendar_override')->exists())
                    ->schema([
                        RepeatableEntry::make('calendar_overrides')
                            ->hiddenLabel()
                            ->state(fn (Booking $record): array => $record->events()
                                ->where('type', 'calendar_override')->with('user')->orderByDesc('id')->get()
                                ->map(fn (BookingEvent $event): array => [
                                    'created_at' => $event->created_at,
                                    'responsible' => $event->metadata['actor_name'] ?? $event->user?->name ?? 'Usuario eliminado',
                                    'reason' => $event->metadata['reason'] ?? null,
                                    'operation' => match ($event->metadata['operation'] ?? null) {
                                        'confirm' => 'Confirmación',
                                        'schedule_and_confirm' => 'Asignación de horario y confirmación',
                                        'reschedule' => 'Reprogramación',
                                        'create' => 'Creación de reserva confirmada',
                                        'create_from_interaction' => 'Conversión desde solicitud',
                                        default => 'Operación no registrada',
                                    },
                                    'before' => $event->metadata['before'] ?? [],
                                    'after' => $event->metadata['after'] ?? [],
                                ])->all())
                            ->schema([
                                TextEntry::make('created_at')->label('Fecha de autorización')->dateTime('d/m/Y H:i T'),
                                TextEntry::make('responsible')->label('Responsable'),
                                TextEntry::make('operation')->label('Operación'),
                                TextEntry::make('reason')->label('Motivo')->placeholder('No registrado')->columnSpanFull(),
                                TextEntry::make('before.starts_at')->label('Inicio anterior')->dateTime('d/m/Y H:i T')->placeholder('Sin horario previo'),
                                TextEntry::make('before.ends_at')->label('Fin anterior')->dateTime('d/m/Y H:i T')->placeholder('Sin horario previo'),
                                TextEntry::make('after.starts_at')->label('Nuevo inicio')->dateTime('d/m/Y H:i T')->placeholder('No registrado'),
                                TextEntry::make('after.ends_at')->label('Nuevo fin')->dateTime('d/m/Y H:i T')->placeholder('No registrado'),
                            ])
                            ->columns(2),
                    ]),
            ]);
    }
}
