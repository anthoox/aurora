<?php

namespace App\Filament\Resources\Interactions\Pages;

use App\Filament\Concerns\HandlesBookingValidation;
use App\Filament\Resources\Bookings\BookingResource;
use App\Filament\Resources\Interactions\InteractionResource;
use App\Filament\Schemas\BookingCalendarOverride;
use App\Filament\Schemas\InteractionBookingPrefill;
use App\Models\Booking;
use App\Models\Interaction;
use App\Services\BookingScheduler;
use App\Support\InteractionRecipientResolver;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\Text;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class ViewInteraction extends ViewRecord
{
    use HandlesBookingValidation;

    protected static string $resource = InteractionResource::class;

    #[Locked]
    public ?array $validatedWhatsAppRecipient = null;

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
            $this->communicationAction('whatsapp'),
            $this->communicationAction('email'),

            Action::make('createBooking')
                ->authorize(fn (): bool => Gate::allows('createPendingBooking', $this->record))
                ->label('Crear reserva')
                ->icon('heroicon-o-calendar-days')
                ->color('primary')
                ->fillForm(fn (): array => InteractionBookingPrefill::data($this->record))
                ->form([
                    Text::make(fn (): string => InteractionBookingPrefill::warning($this->record) ?? '')
                        ->key('original_preference_warning')
                        ->color('warning'),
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
                        ->required(fn (Get $get): bool => $get('status') === 'confirmada'
                            || (filled($get('booking_date')) && $this->record->booking_mode !== 'date_only')),

                    TextInput::make('duration_minutes')
                        ->label('Duración en minutos')
                        ->numeric()->integer()->minValue(1)
                        ->default(60)
                        ->required(fn (Get $get): bool => $get('status') === 'confirmada' || filled($get('start_time'))),

                    Select::make('status')
                        ->label('Estado')
                        ->options(fn (): array => Gate::allows('confirmBooking', Booking::class)
                            ? ['pendiente' => 'Pendiente', 'confirmada' => 'Confirmada']
                            : ['pendiente' => 'Pendiente'])
                        ->default('pendiente')
                        ->live()
                        ->afterStateUpdated(fn (Set $set) => BookingCalendarOverride::reset($set))
                        ->required(),

                    ...BookingCalendarOverride::components(),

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
                    $reason = BookingCalendarOverride::takeReason($data, rawState: $this->getMountedActionSchema()->getRawState());
                    $this->runBookingOperation(fn () => $scheduler->createFromInteraction(
                        $this->record, $scheduler->formData($data), actor: auth()->user(), calendarOverrideReason: $reason,
                    ));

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

    private function communicationAction(string $channel): Action
    {
        $isWhatsApp = $channel === 'whatsapp';

        return Action::make($channel)
            ->label($isWhatsApp ? 'WhatsApp' : 'Email')
            ->icon($isWhatsApp ? 'heroicon-o-chat-bubble-left-right' : 'heroicon-o-envelope')
            ->color($isWhatsApp ? 'success' : 'info')
            ->disabled(fn (): bool => ! $this->recipients($channel)['available'])
            ->tooltip(function () use ($channel): string {
                $result = $this->recipients($channel);
                if (! $result['available']) {
                    return 'No hay un destinatario válido para este canal';
                }
                if ($result['requires_choice']) {
                    return 'Elegir destinatario: solicitud original o ficha vinculada';
                }

                return $this->recipientLabel($result['options'][$result['preferred_source']]);
            })
            ->url(function () use ($channel): ?string {
                $result = $this->recipients($channel);
                if (! $result['available'] || $result['requires_choice']) {
                    return null;
                }

                return $this->communicationUrl($channel, $result['options'][$result['preferred_source']]);
            })
            ->openUrlInNewTab($isWhatsApp)
            ->modal(fn (): bool => $this->recipients($channel)['requires_choice'])
            ->modalHeading($isWhatsApp ? 'Elegir destinatario de WhatsApp' : 'Elegir destinatario de correo')
            ->modalDescription('Revisa el destinatario antes de abrir la aplicación externa. Aurora no envía el mensaje.')
            ->modalSubmitActionLabel($isWhatsApp ? 'Validar destinatario' : 'Abrir correo')
            ->beforeFormFilled(function () use ($isWhatsApp): void {
                if ($isWhatsApp) {
                    $this->validatedWhatsAppRecipient = null;
                }
            })
            ->schema([
                Select::make('recipient_source')
                    ->label('Destinatario')
                    ->options(fn (): array => array_map(
                        fn (array $option): string => $this->recipientLabel($option),
                        $this->recipients($channel)['options'],
                    ))
                    ->default(fn (): ?string => $this->recipients($channel)['preferred_source'])
                    ->required()
                    ->live(),
                Text::make(function (Get $get) use ($channel): string {
                    $source = $get('recipient_source');
                    $option = is_string($source) ? ($this->recipients($channel)['options'][$source] ?? null) : null;

                    return $option ? 'Destino seleccionado: '.$this->recipientLabel($option) : 'Selecciona un destinatario disponible';
                }),
            ])
            ->action(function (array $data) use ($channel): void {
                // Resolve again from persisted records, never from browser-supplied personal data.
                $record = $this->record->fresh(['customer']);
                abort_unless($record, 404);
                $result = app(InteractionRecipientResolver::class)->resolve($record, $channel);
                $source = $data['recipient_source'] ?? null;
                $option = is_string($source) ? ($result['options'][$source] ?? null) : null;
                if ($option === null) {
                    throw ValidationException::withMessages([
                        $this->getMountedActionSchema()->getStatePath().'.recipient_source' => 'Selecciona un destinatario disponible.',
                    ]);
                }

                if ($channel === 'whatsapp') {
                    $this->validatedWhatsAppRecipient = [
                        'source' => $source,
                        'fingerprint' => $this->whatsAppFingerprint($record),
                    ];
                    $this->replaceMountedAction('validatedWhatsApp');

                    return;
                }

                $this->redirect($this->communicationUrl($channel, $option));
            });
    }

    public function validatedWhatsAppAction(): Action
    {
        return Action::make('validatedWhatsApp')
            ->modalHeading('Abrir WhatsApp')
            ->modalWidth('md')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Cerrar')
            ->schema([
                Text::make(function (): string {
                    $option = $this->validatedWhatsAppOption();

                    return $option !== null
                        ? 'Destinatario validado: '.$this->recipientLabel($option)
                        : 'Los datos han cambiado o la selección ya no es válida. Cierra y selecciona de nuevo el destinatario.';
                }),
            ])
            ->extraModalFooterActions([
                Action::make('openWhatsApp')
                    ->label('Abrir WhatsApp')
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->color('success')
                    ->disabled(fn (): bool => $this->validatedWhatsAppOption() === null)
                    ->url(function (): ?string {
                        $option = $this->validatedWhatsAppOption();

                        return $option !== null ? $this->communicationUrl('whatsapp', $option) : null;
                    })
                    ->openUrlInNewTab(),
            ]);
    }

    private function validatedWhatsAppOption(): ?array
    {
        if ($this->validatedWhatsAppRecipient === null) {
            return null;
        }
        $record = $this->record->fresh(['customer']);
        if ($record === null || ! hash_equals($this->validatedWhatsAppRecipient['fingerprint'], $this->whatsAppFingerprint($record))) {
            return null;
        }

        return app(InteractionRecipientResolver::class)->resolve($record, 'whatsapp')['options'][$this->validatedWhatsAppRecipient['source']] ?? null;
    }

    private function whatsAppFingerprint(Interaction $record): string
    {
        return hash('sha256', serialize([$record->getAttributes(), $record->customer?->getAttributes()]));
    }

    private function recipients(string $channel): array
    {
        return app(InteractionRecipientResolver::class)->resolve($this->record, $channel);
    }

    private function recipientLabel(array $option): string
    {
        return $option['label'].' — '.($option['name'] ?? 'Sin nombre').' — '.$option['destination'];
    }

    private function communicationUrl(string $channel, array $option): string
    {
        $greeting = $option['greeting_name'] !== null ? 'Hola '.$option['greeting_name'] : 'Hola';
        $serviceName = $this->record->service?->name ?? 'tu consulta';
        $sourceName = $this->record->source?->name ?? 'nuestra web';
        $message = "Te contacto desde {$sourceName} por tu consulta sobre {$serviceName}.";

        if ($channel === 'whatsapp') {
            // Format only the link; do not infer a country code or change stored data.
            $phone = preg_replace('/\D+/', '', $option['destination']);

            return 'https://wa.me/'.$phone.'?text='.rawurlencode($greeting.', '.lcfirst($message));
        }

        return 'mailto:'.rawurlencode($option['destination'])
            .'?subject='.rawurlencode('Consulta sobre '.$serviceName)
            .'&body='.rawurlencode($greeting.",\n\n".$message);
    }
}
