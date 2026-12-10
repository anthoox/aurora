<?php

namespace App\Filament\Resources\Bookings\Pages;

use App\Filament\Concerns\HandlesBookingValidation;
use App\Filament\Resources\Bookings\BookingResource;
use App\Filament\Schemas\BookingCalendarOverride;
use App\Services\BookingScheduler;
use App\Services\GoogleCalendarUrl;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Gate;

class ViewBooking extends ViewRecord
{
    use HandlesBookingValidation;

    protected static string $resource = BookingResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('confirmRequest')
                ->authorize(fn (): bool => Gate::allows('confirmBooking', $this->record))
                ->label('Confirmar reserva')
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->requiresConfirmation()
                ->form(BookingCalendarOverride::components(alwaysConfirming: true))
                ->visible(fn (): bool => $this->record->status === 'pendiente'
                    && $this->record->starts_at && $this->record->ends_at)
                ->action(function (array $data): void {
                    $reason = BookingCalendarOverride::takeReason($data, alwaysConfirming: true,
                        rawState: $this->getMountedActionSchema()->getRawState());
                    $this->runBookingOperation(fn () => app(BookingScheduler::class)->confirm(
                        $this->record, actor: auth()->user(), calendarOverrideReason: $reason,
                    ));
                    Notification::make()->title('Reserva confirmada')->success()->send();
                    $this->redirect(BookingResource::getUrl('view', ['record' => $this->record]));
                }),
            Action::make('scheduleAndConfirm')
                ->authorize(fn (): bool => Gate::allows('confirmBooking', $this->record)
                    && Gate::allows('rescheduleBooking', $this->record))
                ->label(fn (): string => $this->record->starts_at ? 'Modificar horario y confirmar' : 'Confirmar reserva')
                ->icon('heroicon-o-calendar-days')
                ->color('success')
                ->visible(fn (): bool => $this->record->status === 'pendiente')
                ->form([
                    DatePicker::make('booking_date')
                        ->label('Fecha acordada')
                        ->default(fn () => ($this->record->starts_at ?? $this->record->requested_date)?->toDateString())
                        ->native(false)
                        ->minDate(today())
                        ->required(),

                    TimePicker::make('start_time')
                        ->label('Hora de inicio')
                        ->seconds(false)
                        ->default(fn () => $this->record->starts_at?->format('H:i'))
                        ->minutesStep(15)
                        ->required(),

                    TextInput::make('duration_minutes')
                        ->label('Duración en minutos')
                        ->numeric()
                        ->integer()
                        ->minValue(1)
                        ->default(fn (): int => $this->record->starts_at && $this->record->ends_at
                            ? (int) $this->record->starts_at->diffInMinutes($this->record->ends_at)
                            : 60)
                        ->required(),
                    ...BookingCalendarOverride::components(alwaysConfirming: true),
                ])
                ->action(function (array $data): void {
                    $reason = BookingCalendarOverride::takeReason($data, alwaysConfirming: true,
                        rawState: $this->getMountedActionSchema()->getRawState());
                    $startsAt = Carbon::parse($data['booking_date'].' '.$data['start_time']);

                    $this->runBookingOperation(fn () => app(BookingScheduler::class)->scheduleAndConfirm(
                        $this->record,
                        $startsAt,
                        (int) $data['duration_minutes'],
                        actor: auth()->user(),
                        calendarOverrideReason: $reason,
                    ));

                    Notification::make()
                        ->title('Horario asignado y reserva confirmada')
                        ->success()
                        ->send();

                    $this->redirect(BookingResource::getUrl('view', ['record' => $this->record]));
                }),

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

                    $serviceName = $this->record->service?->name ?? 'la reserva';
                    $date = $this->record->starts_at?->format('d/m/Y H:i')
                        ?? ($this->record->requested_date
                            ? $this->record->requested_date->format('d/m/Y').' (hora pendiente)'
                            : 'fecha y hora pendientes de acordar');

                    $message = "Hola {$this->record->customer->first_name}, te contacto sobre tu reserva de {$serviceName} del {$date}.";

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
                    $serviceName = $this->record->service?->name ?? 'tu reserva';
                    $date = $this->record->starts_at?->format('d/m/Y H:i')
                        ?? ($this->record->requested_date
                            ? $this->record->requested_date->format('d/m/Y').' (hora pendiente)'
                            : 'fecha y hora pendientes de acordar');

                    $subject = "Reserva de {$serviceName}";
                    $body = "Hola {$this->record->customer->first_name},\n\n"
                        ."Te contacto sobre tu reserva de {$serviceName} del {$date}.";

                    return 'mailto:'.$this->record->customer->email
                        .'?subject='.rawurlencode($subject)
                        .'&body='.rawurlencode($body);
                }),

            Action::make('addToGoogleCalendar')
                ->label('Añadir a Google Calendar')
                ->icon('heroicon-o-calendar-days')
                ->authorize(fn (): bool => Gate::allows('view', $this->record))
                ->visible(fn (): bool => app(GoogleCalendarUrl::class)->supports($this->record))
                ->url(fn (): ?string => app(GoogleCalendarUrl::class)->for($this->record))
                ->openUrlInNewTab(),

            Action::make('downloadIcalendar')
                ->label('Descargar evento (.ics)')
                ->icon('heroicon-o-arrow-down-tray')
                ->authorize(fn (): bool => Gate::allows('view', $this->record))
                ->visible(fn (): bool => app(\App\Services\BookingCalendarEventData::class)->supports($this->record))
                ->url(fn (): string => route('admin.bookings.calendar-ics', ['booking' => $this->record]))
                ->openUrlInNewTab(),

            EditAction::make()
                ->disabled(fn () => ! $this->record->canBeEdited())
                ->tooltip(
                    fn () => $this->record->canBeEdited()
                    ? 'Editar reserva'
                    : 'Esta reserva no se puede editar por su estado o porque ya ha finalizado'
                )
                ->color(fn () => $this->record->canBeEdited() ? 'primary' : 'gray'),
        ];
    }
}
