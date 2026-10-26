<?php

namespace App\Filament\Resources\ContactMessages\Pages;

use App\Filament\Resources\ContactMessages\ContactMessageResource;
use App\Filament\Resources\Interactions\InteractionResource;
use App\Models\Source;
use App\Services\ContactMessageConverter;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Exceptions\Halt;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class ViewContactMessage extends ViewRecord
{
    protected static string $resource = ContactMessageResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('email')
                ->label('Email')
                ->icon('heroicon-o-envelope')
                ->color('info')
                ->disabled(fn () => blank($this->record->email))
                ->tooltip(
                    fn () => blank($this->record->email)
                    ? 'Este contacto no tiene email'
                    : 'Responder por email'
                )
                ->url(function () {
                    $subject = 'Respuesta a tu consulta';
                    $body = "Hola {$this->record->first_name},\n\n"
                        .'Te contacto en relación con tu consulta.';

                    return 'mailto:'.$this->record->email
                        .'?subject='.rawurlencode($subject)
                        .'&body='.rawurlencode($body);
                }),
            Action::make('markAsResponded')
                ->authorize(fn (): bool => Gate::allows('update', $this->record))
                ->label('Marcar como respondido')
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->visible(fn () => $this->record->status === 'nuevo')
                ->requiresConfirmation()
                ->modalHeading('Marcar contacto como respondido')
                ->modalDescription('El contacto pasará a estado respondido y se guardará la fecha de respuesta.')
                ->action(function (): void {
                    $this->record = app(ContactMessageConverter::class)->updateStatus($this->record, ['status' => 'respondido'], actor: auth()->user());
                }),
            Action::make('whatsapp')
                ->label('WhatsApp')
                ->icon('heroicon-o-chat-bubble-left-right')
                ->color('success')
                ->disabled(fn () => blank($this->record->phone))
                ->tooltip(
                    fn () => blank($this->record->phone)
                    ? 'Este contacto no tiene teléfono'
                    : 'Responder por WhatsApp'
                )
                ->url(function () {
                    $phone = preg_replace('/\D+/', '', $this->record->phone);

                    $message = "Hola {$this->record->first_name}, te contacto en relación con tu consulta.";

                    return 'https://wa.me/'.$phone.'?text='.urlencode($message);
                })
                ->openUrlInNewTab(),
            Action::make('convertToLead')
                ->authorize(fn (): bool => Gate::allows('convertToInteraction', $this->record))
                ->label('Convertir a lead')
                ->icon('heroicon-o-arrow-path')
                ->color('primary')
                ->visible(fn (): bool => ! $this->record->isConverted())
                ->form([
                    Select::make('resolved_source_id')
                        ->label('Resolver origen historico')
                        ->helperText('Selecciona expresamente el origen cuando el contacto historico no lo conserva.')
                        ->options(fn () => Source::query()->where('is_active', true)->pluck('name', 'id'))
                        ->visible(fn (): bool => $this->record->source_id === null)
                        ->required(fn (): bool => $this->record->source_id === null)
                        ->live()
                        ->afterStateUpdated(fn (Set $set) => $set('service_id', null)),
                    Select::make('service_id')
                        ->label('Servicio')
                        ->options(function (Get $get) {
                            $source = Source::query()->whereKey($this->record->source_id ?? $get('resolved_source_id'))
                                ->where('is_active', true)->first();

                            return $source?->services()->wherePivot('is_active', true)->pluck('services.name', 'services.id') ?? [];
                        })
                        ->searchable()
                        ->preload()
                        ->required(),
                ])
                ->requiresConfirmation()
                ->modalHeading('Convertir contacto a lead')
                ->modalDescription('Se conservaran los originales y se creara una interaccion en estado nuevo, sin reserva.')
                ->action(function (array $data): void {
                    try {
                        $interaction = app(ContactMessageConverter::class)->convert($this->record, $data, actor: auth()->user());
                    } catch (ValidationException $exception) {
                        Notification::make()->title('No se pudo convertir el contacto')
                            ->body(e(implode(' ', $exception->validator->errors()->all())))
                            ->danger()->persistent()->send();
                        throw $exception;
                    } catch (AuthorizationException $exception) {
                        throw $exception;
                    } catch (\Throwable $exception) {
                        Log::error('Contact conversion failed.', ['exception_type' => $exception::class]);
                        Notification::make()->title('No se pudo convertir el contacto. Intentalo de nuevo.')
                            ->danger()->send();
                        throw new Halt;
                    }
                    Notification::make()->title('Contacto convertido')->success()->send();
                    $this->redirect(InteractionResource::getUrl('view', ['record' => $interaction]));
                }),
            EditAction::make(),
        ];
    }
}
