<?php

namespace App\Filament\Resources\Interactions\Pages;

use App\Filament\Concerns\HandlesBookingValidation;
use App\Filament\Resources\Bookings\BookingResource;
use App\Filament\Resources\Interactions\InteractionResource;
use App\Models\Booking;
use App\Services\BookingScheduler;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TimePicker;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Facades\Gate;

class ViewInteraction extends ViewRecord
{
    use HandlesBookingValidation;

    protected static string $resource = InteractionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('viewBooking')
                ->label('Ver reserva')
                ->icon('heroicon-o-eye')
                ->color('info')
                ->visible(fn () => $this->record->bookings()->exists())
                ->url(fn () => BookingResource::getUrl('view', [
                    'record' => $this->record->bookings()->latest()->first(),
                ])),
            Action::make('whatsapp')
                ->label('WhatsApp')
                ->icon('heroicon-o-chat-bubble-left-right')
                ->color('success')
                ->disabled(fn () => blank($this->record->customer->phone))
                ->tooltip(
                    fn () => blank($this->record->customer->phone)
                    ? 'Este cliente no tiene telÃƒÂ©fono registrado'
                    : 'Contactar por WhatsApp'
                )
                ->url(function () {
                    $phone = preg_replace('/\D+/', '', $this->record->customer->phone);

                    $serviceName = $this->record->service?->name ?? 'tu consulta';
                    $sourceName = $this->record->source?->name ?? 'nuestra web';

                    $message = "Hola {$this->record->customer->first_name}, te contacto desde {$sourceName} por tu consulta sobre {$serviceName}.";

                    return 'https://wa.me/'.$phone.'?text='.urlencode($message);
                })
                ->openUrlInNewTab(),
            Action::make('email')
                ->label('Email')
                ->icon('heroicon-o-envelope')
                ->color('info')
                ->disabled(fn () => blank($this->record->customer->email))
                ->tooltip(
                    fn () => blank($this->record->customer->email)
                    ? 'Este cliente no tiene email registrado'
                    : 'Contactar por email'
                )
                ->url(function () {
                    $serviceName = $this->record->service?->name ?? 'tu consulta';
                    $sourceName = $this->record->source?->name ?? 'nuestra web';

                    $subject = "Consulta sobre {$serviceName}";
                    $body = "Hola {$this->record->customer->first_name},\n\n"
                      ."Te contacto desde {$sourceName} por tu consulta sobre {$serviceName}.";

                    return 'mailto:'.$this->record->customer->email
                      .'?subject='.rawurlencode($subject)
                      .'&body='.rawurlencode($body);
                }),

            Action::make('createBooking')
                ->authorize(fn (): bool => Gate::allows('createPendingBooking', $this->record))
                ->label('Crear reserva')
                ->icon('heroicon-o-calendar-days')
                ->color('primary')
                ->form([
                    DatePicker::make('booking_date')
                        ->label('Fecha propuesta o definitiva')
                        ->native(false)
                        ->live()
                        ->required(fn (Get $get): bool => $get('status') === 'confirmada' || filled($get('start_time')))
                        ->minDate(today()),

                    TimePicker::make('start_time')
                        ->label('Hora de inicio')
                        ->seconds(false)
                        ->live()
                        ->required(fn (Get $get): bool => $get('status') === 'confirmada' || filled($get('booking_date'))),

                    Select::make('duration_minutes')
                        ->label('DuraciÃƒÂ³n')
                        ->options([
                            30 => '30 minutos',
                            45 => '45 minutos',
                            60 => '1 hora',
                            90 => '90 minutos',
                            120 => '2 horas',
                            180 => '3 horas',
                            240 => '4 horas',
                            300 => '5 horas',
                        ])
                        ->default(60)
                        ->required(fn (Get $get): bool => $get('status') === 'confirmada' || filled($get('start_time'))),

                    Select::make('status')
                        ->label('Estado')
                        ->options(fn (): array => Gate::allows('confirmBooking', Booking::class)
                            ? ['pendiente' => 'Pendiente', 'confirmada' => 'Confirmada']
                            : ['pendiente' => 'Pendiente'])
                        ->default('pendiente')
                        ->live()
                        ->required(),

                    Textarea::make('notes')
                        ->label('Notas internas')
                        ->rows(4),
                ])
                ->disabled(fn () => $this->record->bookings()->exists())
                ->tooltip(
                    fn () => $this->record->bookings()->exists()
                    ? 'Este lead ya tiene una reserva asociada'
                    : 'Crear reserva para este lead'
                )
                ->action(function (array $data): void {
                    $scheduler = app(BookingScheduler::class);
                    $this->runBookingOperation(fn () => $scheduler->createFromInteraction($this->record, $scheduler->formData($data), actor: auth()->user()));

                }),

            EditAction::make()
                ->disabled(fn () => ! $this->record->canBeEdited())
                ->tooltip(
                    fn () => $this->record->canBeEdited()
                    ? 'Editar interacciÃƒÂ³n'
                    : 'Esta interacciÃƒÂ³n ya estÃƒÂ¡ cerrada'
                )
                ->color(fn () => $this->record->canBeEdited() ? 'primary' : 'gray'),
        ];
    }
}
