<?php

namespace App\Filament\Resources\ContactMessages\Pages;

use App\Filament\Resources\ContactMessages\ContactMessageResource;
use App\Services\ContactMessageConverter;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditContactMessage extends EditRecord
{
    protected static string $resource = ContactMessageResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return app(ContactMessageConverter::class)->updateStatus($record, $data, actor: auth()->user());
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()->using(fn (Model $record): bool => app(ContactMessageConverter::class)->deleteUnconverted($record, actor: auth()->user())),
        ];
    }
}
