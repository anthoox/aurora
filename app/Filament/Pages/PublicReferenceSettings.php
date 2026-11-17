<?php

namespace App\Filament\Pages;

use App\Services\PublicReferenceSettingsService;
use BackedEnum;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Gate;

class PublicReferenceSettings extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-identification';

    protected static string|\UnitEnum|null $navigationGroup = 'Configuración';

    protected static ?string $title = 'Referencias públicas';

    protected static ?string $slug = 'configuracion/referencias-publicas';

    protected string $view = 'filament.pages.public-reference-settings';

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return Gate::allows('managePublicReferences');
    }

    public function mount(): void
    {
        Gate::authorize('managePublicReferences');
        $this->form->fill(app(PublicReferenceSettingsService::class)->current(auth()->user()));
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Section::make('Prefijos por categoría')
                ->description('Los cambios se aplican a referencias nuevas. Los prefijos anteriores siguen reservados para su categoría y pueden volver a utilizarse en ella.')
                ->schema([
                    TextInput::make('contact')->label('Contactos')->required()
                        ->minLength(2)->maxLength(8)->regex('/\A[A-Z]{2,8}\z/')
                        ->helperText('De 2 a 8 letras mayúsculas, sin números ni espacios.'),
                    TextInput::make('booking_request')->label('Solicitudes')->required()
                        ->minLength(2)->maxLength(8)->regex('/\A[A-Z]{2,8}\z/'),
                    TextInput::make('booking')->label('Reservas')->required()
                        ->minLength(2)->maxLength(8)->regex('/\A[A-Z]{2,8}\z/'),
                ])->columns(3),
        ]);
    }

    public function save(): void
    {
        Gate::authorize('managePublicReferences');
        app(PublicReferenceSettingsService::class)->update(auth()->user(), $this->form->getState());
        Notification::make()->title('Prefijos actualizados')->success()->send();
    }
}
