<?php

namespace App\Filament\Pages;

use App\Services\BookingSettingsService;
use BackedEnum;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Gate;

class BookingSettings extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-clock';

    protected static string|\UnitEnum|null $navigationGroup = 'Configuración';

    protected static ?string $title = 'Antelación de reservas';

    protected static ?string $slug = 'configuracion/antelacion-reservas';

    protected string $view = 'filament.pages.booking-settings';

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return Gate::allows('manageBookingSettings');
    }

    public function mount(): void
    {
        Gate::authorize('manageBookingSettings');
        $this->form->fill(app(BookingSettingsService::class)->current());
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Section::make('Plazos para reservas confirmadas')
                ->description('La antelación se calcula respecto al inicio guardado antes del cambio. Se permite operar exactamente en el límite. Estos plazos no se aplican a pendientes ni a cambios de notas.')
                ->schema([
                    TextInput::make('reschedule_notice_hours')
                        ->label('Antelación mínima para reprogramar')
                        ->numeric()->integer()->minValue(0)->maxValue(4294967295)->required()
                        ->suffix('horas')->helperText('0 desactiva esta restricción adicional.'),
                    TextInput::make('cancellation_notice_hours')
                        ->label('Antelación mínima para cancelar')
                        ->numeric()->integer()->minValue(0)->maxValue(4294967295)->required()
                        ->suffix('horas')->helperText('0 desactiva esta restricción adicional.'),
                ])->columns(2),
        ]);
    }

    public function save(): void
    {
        Gate::authorize('manageBookingSettings');
        app(BookingSettingsService::class)->update(auth()->user(), $this->form->getState());
        Notification::make()->title('Antelación de reservas actualizada')->success()->send();
    }
}
