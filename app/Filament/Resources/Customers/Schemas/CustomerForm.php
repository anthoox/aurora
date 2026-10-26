<?php

namespace App\Filament\Resources\Customers\Schemas;

use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

class CustomerForm
{
    // app/Filament/Resources/Customers/Schemas/CustomerForm.php

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('first_name')
                    ->label('Nombre')
                    ->maxLength(255)
                    ->required(),
                TextInput::make('last_name')
                    ->label('Apellidos')->maxLength(255),
                TextInput::make('email')
                    ->label('Correo Electrónico')
                    ->maxLength(255)
                    ->email()
                    ->required()
                    ->unique(ignoreRecord: true), // Evita duplicar el mismo email
                TextInput::make('phone')
                    ->label('Teléfono')
                    ->maxLength(255)
                    ->tel(),
                Textarea::make('internal_notes')
                    ->label('Notas internas')
                    ->rows(5)
                    ->columnSpanFull()
                    ->placeholder('Añade observaciones internas del cliente'),
            ]);
    }
}
