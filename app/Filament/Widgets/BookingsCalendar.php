<?php

namespace App\Filament\Widgets;

use App\Services\BookingCalendarEvents;
use App\Filament\Resources\Bookings\BookingResource;
use App\Models\Booking;
use Guava\Calendar\Filament\CalendarWidget;
use Guava\Calendar\ValueObjects\FetchInfo;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use App\Models\Service;

class BookingsCalendar extends CalendarWidget
{
    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 1;

    protected string|HtmlString|bool|null $heading = 'Calendario de reservas';
    protected ?string $locale = 'es';
    protected bool $eventClickEnabled = true;
    protected array $options = [
        'headerToolbar' => ['start' => 'prev,next today', 'center' => 'title', 'end' => 'dayGridMonth,timeGridWeek,timeGridDay'],
        'buttonText' => ['today' => 'Hoy', 'dayGridMonth' => 'Mes', 'timeGridWeek' => 'Semana', 'timeGridDay' => 'Día'],
        'eventTimeFormat' => ['hour' => '2-digit', 'minute' => '2-digit', 'hour12' => false],
        'slotLabelFormat' => ['hour' => '2-digit', 'minute' => '2-digit', 'hour12' => false],
    ];

    public bool $pageMode = false;

    public ?int $serviceFilter = null;

    public ?string $statusFilter = null;

    public static function canView(): bool
    {
        return auth()->user()?->can('viewAny', \App\Models\Booking::class) ?? false;
    }

    public function shouldUseFilamentTimezone(): bool
    {
        return true;
    }

    public function getHeading(): null|string|HtmlString
    {
        if (! $this->pageMode) {
            return new HtmlString('<span>Calendario de reservas</span><a class="ml-4 text-sm underline" href="'.e(BookingResource::getUrl('calendar')).'">Ver calendario completo</a>');
        }

        return new HtmlString('<strong>Calendario de reservas</strong><span class="ml-4 text-sm text-gray-500">'
            .'<span class="mr-3"><span style="color:#f59e0b">●</span> Pendiente</span>'
            .'<span class="mr-3"><span style="color:#16a34a">●</span> Confirmada</span>'
            .'<span class="mr-3"><span style="color:#2563eb">●</span> Realizada</span>'
            .'<span><span style="color:#dc2626">●</span> Cancelada</span></span>');
    }

    public function getHeaderActions(): array
    {
        if (! $this->pageMode) {
            return [
                Action::make('viewFullCalendar')
                    ->label('Ver calendario completo')
                    ->icon('heroicon-o-calendar-days')
                    ->url(BookingResource::getUrl('calendar')),
            ];
        }

        return [
            Action::make('filters')
                ->label('Filtros')
                ->icon('heroicon-o-funnel')
                ->fillForm(fn (): array => ['service_id' => $this->serviceFilter, 'status' => $this->statusFilter])
                ->form([
                    Select::make('service_id')->label('Servicio')->options(fn (): array => Service::query()->orderBy('name')->pluck('name', 'id')->all())->searchable()->placeholder('Todos los servicios'),
                    Select::make('status')->label('Estado')->options([
                        'pendiente' => 'Pendiente', 'confirmada' => 'Confirmada', 'realizada' => 'Realizada', 'cancelada' => 'Cancelada',
                    ])->placeholder('Activas (canceladas ocultas)'),
                ])
                ->action(function (array $data): void {
                    $this->serviceFilter = filled($data['service_id'] ?? null) ? (int) $data['service_id'] : null;
                    $this->statusFilter = filled($data['status'] ?? null) ? (string) $data['status'] : null;
                    $this->refreshRecords();
                }),
            Action::make('refreshCalendar')
                ->label('Actualizar')
                ->icon('heroicon-o-arrow-path')
                ->action(function (): void {
                    $this->refreshRecords();
                }),
            Action::make('newBooking')
                ->label('Nueva reserva')
                ->icon('heroicon-o-plus')
                ->authorize(fn (): bool => Gate::allows('create', Booking::class))
                ->url(BookingResource::getUrl('create')),
        ];
    }

    public function getEvents(FetchInfo $info): Collection|array
    {
        return app(BookingCalendarEvents::class)->forInterval($info, $this->serviceFilter, $this->statusFilter);
    }
}
