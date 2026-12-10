<?php

namespace App\Filament\Resources\Bookings\Pages;

use App\Filament\Resources\Bookings\BookingResource;
use App\Filament\Widgets\BookingsCalendar;
use App\Models\Booking;
use Filament\Resources\Pages\Page;
use Filament\Support\Icons\Heroicon;
use BackedEnum;

class Calendar extends Page
{
    protected static string $resource = BookingResource::class;

    protected static ?string $title = 'Calendario';

    protected static ?string $navigationLabel = 'Calendario';

    protected static ?string $navigationParentItem = 'Reservas';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected string $view = 'filament.resources.bookings.pages.calendar';

    public static function canAccess(array $parameters = []): bool
    {
        return auth()->user()?->can('viewAny', Booking::class) ?? false;
    }

    protected function getHeaderWidgets(): array
    {
        return [BookingsCalendar::make(['pageMode' => true])];
    }

    public function getHeaderWidgetsColumns(): int|array
    {
        return 1;
    }
}
