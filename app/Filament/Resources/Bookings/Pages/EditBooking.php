<?php

namespace App\Filament\Resources\Bookings\Pages;

use App\Filament\Concerns\HandlesBookingValidation;
use App\Filament\Resources\Bookings\BookingResource;
use App\Filament\Schemas\BookingCalendarOverride;
use App\Filament\Schemas\BookingNoticeOverride;
use App\Services\BookingScheduler;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditBooking extends EditRecord
{
    use HandlesBookingValidation;

    protected static string $resource = BookingResource::class;

    protected function authorizeAccess(): void
    {
        parent::authorizeAccess();

        if (! $this->record->canBeEdited()) {
            abort(403, 'Esta reserva no se puede editar.');
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make()
                ->disabled(fn (): bool => (bool) $this->record->google_event_id)
                ->tooltip('Cancela primero si existe un evento de Google Calendar.')
                ->using(function (Model $record): bool {
                    $this->runBookingOperation(fn () => app(BookingScheduler::class)->delete($record, actor: auth()->user()));

                    return true;
                }),
        ];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $scheduler = app(BookingScheduler::class);
        if (! BookingCalendarOverride::changesSchedule($data, $record)) {
            // A choice left in the form must not authorize a notes-only update.
            unset($data['authorize_calendar_override'], $data['calendar_override_reason']);
        }
        $reason = BookingCalendarOverride::takeReason($data);
        $noticeReason = BookingNoticeOverride::takeReason($data, $record);

        return $this->runBookingOperation(fn () => $scheduler->updateManual(
            $record, $scheduler->formData($data, $record), actor: auth()->user(), calendarOverrideReason: $reason,
            noticeOverrideReason: $noticeReason,
        ));
    }

    protected function afterSave(): void
    {
        $this->record->refresh();
        $this->data['authorize_calendar_override'] = false;
        $this->data['calendar_override_reason'] = null;
        $this->data['authorize_notice_override'] = false;
        $this->data['notice_override_reason'] = null;
    }
}
