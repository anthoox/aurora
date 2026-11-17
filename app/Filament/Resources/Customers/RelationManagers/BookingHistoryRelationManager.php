<?php

namespace App\Filament\Resources\Customers\RelationManagers;

use App\Filament\Resources\Bookings\BookingResource;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Services\BookingScheduler;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class BookingHistoryRelationManager extends RelationManager
{
    protected static string $relationship = 'bookings';

    protected static ?string $title = 'Historial de reservas';

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(
                fn (Builder $query) => $query
                    ->with('publicReferenceRecord')
                    ->where(function (Builder $query) {
                        $query
                            ->where('starts_at', '<', now())
                            ->orWhereIn('status', ['realizada', 'cancelada']);
                    })
                    ->orderByDesc('starts_at')
            )
            ->columns([
                TextColumn::make('publicReferenceRecord.public_reference')
                    ->label('Referencia')
                    ->placeholder('Sin referencia')
                    ->searchable()
                    ->copyable(),

                TextColumn::make('id')
                    ->label('ID interno')
                    ->formatStateUsing(fn ($state) => 'RES-'.$state),
                TextColumn::make('booking_origin')
                    ->label('Origen reserva')
                    ->state(
                        fn ($record): string => $record->interaction_id
                        ? 'Lead INT-'.$record->interaction_id
                        : 'Manual'
                    )
                    ->badge()
                    ->color(
                        fn (string $state): string => str_starts_with($state, 'Lead')
                        ? 'info'
                        : 'gray'
                    ),
                TextColumn::make('starts_at')
                    ->label('Fecha')
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),

                TextColumn::make('duration')
                    ->label('DuraciÃƒÂ³n')
                    ->state(function ($record): string {
                        if (! $record->starts_at || ! $record->ends_at) {
                            return 'Sin duraciÃƒÂ³n';
                        }

                        $hours = $record->starts_at->diffInHours($record->ends_at);

                        return $hours === 1
                            ? '1 hora'
                            : "{$hours} horas";
                    })
                    ->badge()
                    ->color('gray'),

                TextColumn::make('service.name')
                    ->label('Servicio')
                    ->placeholder('Sin servicio'),

                TextColumn::make('source.name')
                    ->label('Origen')
                    ->badge()
                    ->placeholder('Sin origen'),

                TextColumn::make('status')
                    ->label('Estado')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'realizada' => 'info',
                        'cancelada' => 'danger',
                        'confirmada' => 'success',
                        'pendiente' => 'warning',
                        default => 'gray',
                    }),
            ])
            ->recordActions([
                ViewAction::make()
                    ->url(fn ($record) => BookingResource::getUrl('view', [
                        'record' => $record,
                    ])),

                EditAction::make()
                    ->using(function (Model $record, array $data): Model {
                        return app(BookingScheduler::class)->updateManual($record, $data, actor: auth()->user());
                    })
                    ->url(fn ($record) => BookingResource::getUrl('edit', ['record' => $record]))
                    ->disabled(fn ($record) => ! $record->canBeEdited())
                    ->tooltip(
                        fn ($record) => $record->canBeEdited()
                        ? 'Editar reserva'
                        : 'Esta reserva no se puede editar por su estado o porque ya ha empezado'
                    )
                    ->color(fn ($record) => $record->canBeEdited() ? 'primary' : 'gray'),
            ]);
    }

    public static function canViewForRecord($ownerRecord, string $pageClass): bool
    {
        return $pageClass === ViewCustomer::class;
    }
}
