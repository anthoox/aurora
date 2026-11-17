<?php

namespace App\Filament\Resources\Interactions;

use App\Filament\Resources\Interactions\Pages\CreateInteraction;
use App\Filament\Resources\Interactions\Pages\EditInteraction;
use App\Filament\Resources\Interactions\Pages\ListInteractions;
use App\Filament\Resources\Interactions\Pages\ViewInteraction;
use App\Filament\Resources\Interactions\RelationManagers\EventsRelationManager;
use App\Filament\Resources\Interactions\Schemas\InteractionForm;
use App\Filament\Resources\Interactions\Tables\InteractionsTable;
use App\Models\Interaction;
use BackedEnum;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class InteractionResource extends Resource
{
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('publicReferenceRecord');
    }

    protected static ?string $model = Interaction::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInbox;

    public static function form(Schema $schema): Schema
    {
        return InteractionForm::configure($schema);
    }

    protected static ?string $navigationLabel = 'Interacciones';

    protected static string|\UnitEnum|null $navigationGroup = 'CRM';

    public static function table(Table $table): Table
    {
        return InteractionsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            EventsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListInteractions::route('/'),
            'create' => CreateInteraction::route('/create'),
            'view' => ViewInteraction::route('/{record}'),
            'edit' => EditInteraction::route('/{record}/edit'),
        ];
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Resumen del lead')
                    ->schema([
                        TextEntry::make('publicReferenceRecord.public_reference')
                            ->label('Referencia')
                            ->state(fn (Interaction $record): ?string => $record->origin_type === 'booking'
                                ? $record->publicReferenceRecord?->public_reference : null)
                            ->placeholder(fn (Interaction $record): string => $record->origin_type === 'booking'
                                ? 'Sin referencia' : 'No aplica')
                            ->copyable(),

                        TextEntry::make('status')
                            ->label('Estado')
                            ->badge()
                            ->color(fn (string $state): string => match ($state) {
                                'nuevo' => 'gray',
                                'contactado' => 'info',
                                'vendido' => 'success',
                                'reservado' => 'warning',
                                'descartado' => 'danger',
                                default => 'gray',
                            }),

                        TextEntry::make('service.name')
                            ->label('Servicio'),

                        TextEntry::make('source.name')
                            ->label('Origen'),

                        TextEntry::make('created_at')
                            ->label('Fecha de entrada')
                            ->dateTime('d/m/Y H:i'),
                    ])
                    ->columns(2),

                Section::make('Identidad original de la solicitud')
                    ->visible(fn (Interaction $record): bool => $record->hasSubmittedIdentity())
                    ->description('Datos enviados en el formulario, independientes de la ficha actual.')
                    ->schema([
                        TextEntry::make('submitted_first_name')->label('Nombre')->placeholder('No enviado'),
                        TextEntry::make('submitted_last_name')->label('Apellidos')->placeholder('No enviado'),
                        TextEntry::make('submitted_email')->label('Email')->placeholder('No enviado'),
                        TextEntry::make('submitted_phone')->label('Teléfono')->placeholder('No enviado'),
                        TextEntry::make('identity_differences')
                            ->label('Diferencias respecto a la ficha actual')
                            ->state(fn (Interaction $record): string => implode(', ', $record->submittedIdentityDifferences()))
                            ->visible(fn (Interaction $record): bool => $record->submittedIdentityDifferences() !== [])
                            ->helperText('La ficha del cliente no se modifica automáticamente.')
                            ->badge()->color('warning')->columnSpanFull(),
                    ])->columns(2),

                Section::make('Ficha actual del cliente')
                    ->schema([
                        TextEntry::make('customer.first_name')
                            ->label('Nombre'),

                        TextEntry::make('customer.last_name')
                            ->label('Apellidos'),

                        TextEntry::make('customer.email')
                            ->label('Email'),

                        TextEntry::make('customer.phone')
                            ->label('Teléfono')
                            ->placeholder('Sin teléfono'),
                    ])
                    ->columns(2),

                Section::make('Resumen del lead')
                    ->schema([
                        TextEntry::make('catalog_price')
                            ->label('Precio')
                            ->money('EUR')
                            ->placeholder('Sin precio configurado'),
                        TextEntry::make('catalog_description')
                            ->label('Descripción del servicio')
                            ->placeholder('Sin descripción personalizada')
                            ->columnSpanFull(),
                    ])->columns(2),

                Section::make('Gestión interna')
                    ->schema([
                        TextEntry::make('notes')
                            ->label('Notas internas')
                            ->placeholder('Sin notas internas')
                            ->columnSpanFull(),

                        TextEntry::make('updated_at')
                            ->label('Última actualización')
                            ->dateTime('d/m/Y H:i'),
                    ])->columns(2),

                Section::make('Solicitud')
                    ->schema([
                        TextEntry::make('booking_mode')
                            ->label('Modalidad solicitada')
                            ->placeholder('No registrada')
                            ->formatStateUsing(fn (string $state): string => match ($state) {
                                'request_only' => 'Solicitud sin fecha',
                                'date_only' => 'Solicitud por fecha',
                                'time_slots' => 'Solicitud con horario',
                                default => $state,
                            }),
                        TextEntry::make('requested_date')
                            ->label('Fecha originalmente solicitada')
                            ->date('d/m/Y')->placeholder('No registrada'),
                        TextEntry::make('requested_time')
                            ->label('Hora originalmente solicitada')
                            ->formatStateUsing(fn (string $state): string => substr($state, 0, 5))
                            ->placeholder('No registrada'),
                        TextEntry::make('message')
                            ->label('Mensaje del cliente')
                            ->placeholder('Sin mensaje')
                            ->columnSpanFull(),
                    ])->columns(2),

                Section::make('Campos originales del formulario')
                    ->visible(fn (Interaction $record): bool => $record->originalCustomFieldsForDisplay() !== [])
                    ->schema([
                        RepeatableEntry::make('original_custom_fields')
                            ->hiddenLabel()
                            ->state(fn (Interaction $record): array => $record->originalCustomFieldsForDisplay())
                            ->schema([
                                TextEntry::make('label')->label('Campo'),
                                TextEntry::make('value')->label('Respuesta')
                                    ->formatStateUsing(fn (mixed $state): string => is_bool($state)
                                        ? ($state ? 'Sí' : 'No') : (string) $state),
                            ])->columns(2),
                    ]),

                Section::make('Cliente recurrente')
                    ->visible(function ($record): bool {
                        $previousInteractions = $record->customer
                            ->interactions()
                            ->where('id', '!=', $record->id)
                            ->exists();

                        $previousBookings = $record->customer
                            ->bookings()
                            ->exists();

                        return $previousInteractions || $previousBookings;
                    })
                    ->schema([
                        TextEntry::make('customer_recurrence_summary')
                            ->label('Resumen de recurrencia')
                            ->state(function ($record): string {
                                $previousInteractions = $record->customer
                                    ->interactions()
                                    ->where('id', '!=', $record->id);

                                $totalLeads = (clone $previousInteractions)->count();

                                $leadsWithBooking = (clone $previousInteractions)
                                    ->whereHas('bookings')
                                    ->count();

                                $soldLeads = (clone $previousInteractions)
                                    ->where('status', 'vendido')
                                    ->count();

                                $totalBookings = $record->customer
                                    ->bookings()
                                    ->count();

                                $completedBookings = $record->customer
                                    ->bookings()
                                    ->where('status', 'realizada')
                                    ->count();

                                return "Cliente recurrente · {$totalLeads} leads anteriores · {$leadsWithBooking} con reserva · {$soldLeads} vendidos · {$totalBookings} reservas · {$completedBookings} realizadas";
                            })
                            ->badge()
                            ->color('info'),
                    ])
                    ->compact(),
            ])->columns(2);
    }
}
