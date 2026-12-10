<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Bookings\Pages\Calendar;
use App\Filament\Widgets\BookingsCalendar;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\Service;
use App\Models\Source;
use App\Models\User;
use App\Support\CrmPermissions;
use App\Services\GoogleCalendarUrl;
use App\Services\IcalendarEvent;
use Filament\Facades\Filament;
use Guava\Calendar\ValueObjects\FetchInfo;
use Tests\Concerns\CreatesCrmUsers;
use Tests\Concerns\RebuildsMySqlDatabase;
use Tests\TestCase;
use Illuminate\Support\Facades\Gate;

class BookingsCalendarTest extends TestCase
{
    use CreatesCrmUsers;
    use RebuildsMySqlDatabase;

    private Source $source;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->source = Source::create(['name' => 'Web', 'slug' => 'calendar', 'api_token' => 'calendar', 'is_active' => true]);
        $this->service = Service::create(['name' => 'Consulta']);
        $this->source->services()->attach($this->service, ['is_active' => true, 'duration_minutes' => 45]);
    }

    public function test_events_are_limited_to_the_visible_interval(): void
    {
        $customer = Customer::create(['first_name' => 'Ana', 'email' => 'calendar@example.test']);
        $inside = $this->booking($customer, '2030-01-10 10:00:00', '2030-01-10 10:45:00');
        $overlap = $this->booking($customer, '2030-01-09 23:30:00', '2030-01-10 00:30:00');
        $outside = $this->booking($customer, '2030-01-11 10:00:00', '2030-01-11 10:45:00');

        $events = app(BookingsCalendar::class)->getEvents(new FetchInfo([
            'startStr' => '2030-01-10T00:00:00+01:00',
            'endStr' => '2030-01-11T00:00:00+01:00',
        ]));

        $ids = $events->map(fn ($event) => $event->toCalendarObject(0, true)['extendedProps']['key'])->all();
        $this->assertSame([(string) $overlap->id, (string) $inside->id], $ids);
        $this->assertNotContains((string) $outside->id, $ids);
    }

    public function test_calendar_page_and_widget_use_booking_view_permission(): void
    {
        $this->assertFalse(Calendar::canAccess());
        $this->assertFalse(BookingsCalendar::canView());

        $operator = $this->createCrmUser('operator');
        $this->actingAs($operator);

        $this->assertTrue($operator->can(CrmPermissions::VIEW_BOOKINGS));
        $this->assertTrue(Calendar::canAccess());
        $this->assertTrue(BookingsCalendar::canView());
    }

    public function test_calendar_events_use_the_business_timezone(): void
    {
        $customer = Customer::create(['first_name' => 'Ana', 'email' => 'timezone@example.test']);
        $this->booking($customer, '2030-01-10 10:00:00', '2030-01-10 10:45:00');
        $event = app(BookingsCalendar::class)->getEvents(new FetchInfo([
            'startStr' => '2030-01-10T00:00:00+01:00',
            'endStr' => '2030-01-11T00:00:00+01:00',
        ]))->sole();

        $this->assertSame('Europe/Madrid', config('app.timezone'));
        $this->assertStringContainsString('+01:00', $event->toCalendarObject(0, true)['start']);
    }

    public function test_calendar_is_spanish_uses_24_hour_format_and_exposes_navigation_actions(): void
    {
        $dashboard = app(BookingsCalendar::class);
        $this->assertSame('es', $dashboard->getLocale());
        $this->assertFalse($dashboard->getOptions()['eventTimeFormat']['hour12']);
        $this->assertFalse($dashboard->getOptions()['slotLabelFormat']['hour12']);
        $this->assertSame(['viewFullCalendar'], collect($dashboard->getHeaderActions())->map->getName()->all());

        $page = app(BookingsCalendar::class);
        $page->pageMode = true;
        $this->assertSame(['filters', 'refreshCalendar', 'newBooking'], collect($page->getHeaderActions())->map->getName()->all());
    }

    public function test_calendar_preserves_europe_madrid_offsets_across_dst_transitions(): void
    {
        $customer = Customer::create(['first_name' => 'Ana', 'email' => 'dst@example.test']);
        $spring = $this->booking($customer, '2025-03-30 01:30:00', '2025-03-30 03:30:00');
        $winter = $this->booking($customer, '2025-10-26 00:30:00', '2025-10-26 03:30:00');
        $info = new FetchInfo(['startStr' => '2025-03-29T00:00:00+01:00', 'endStr' => '2025-10-27T00:00:00+01:00']);

        $events = app(BookingsCalendar::class)->getEvents($info)->keyBy(fn ($event) => $event->toCalendarObject(0, true)['extendedProps']['key']);
        $springObject = $events[(string) $spring->id]->toCalendarObject(0, true);
        $winterObject = $events[(string) $winter->id]->toCalendarObject(0, true);

        $this->assertStringContainsString('+01:00', $springObject['start']);
        $this->assertStringContainsString('+02:00', $springObject['end']);
        $this->assertStringContainsString('+02:00', $winterObject['start']);
        $this->assertStringContainsString('+01:00', $winterObject['end']);
    }

    public function test_calendar_includes_overnight_reservations_but_skips_unscheduled_pending_reservations(): void
    {
        $customer = Customer::create(['first_name' => 'Ana', 'email' => 'overnight@example.test']);
        $overnight = $this->booking($customer, '2030-01-10 23:30:00', '2030-01-11 01:00:00');
        $unscheduled = $this->booking($customer, '2030-01-10 10:00:00', '2030-01-10 10:45:00');
        $unscheduled->update(['starts_at' => null, 'ends_at' => null, 'status' => 'pendiente']);
        $events = app(BookingsCalendar::class)->getEvents(new FetchInfo([
            'startStr' => '2030-01-11T00:00:00+01:00',
            'endStr' => '2030-01-11T02:00:00+01:00',
        ]));

        $keys = $events->map(fn ($event) => $event->toCalendarObject(0, true)['extendedProps']['key'])->all();
        $this->assertSame([(string) $overnight->id], $keys);
    }

    public function test_google_calendar_url_is_limited_to_confirmed_scheduled_bookings_and_is_encoded(): void
    {
        $customer = Customer::create(['first_name' => 'Ana', 'email' => 'google-url@example.test']);
        $booking = $this->booking($customer, '2030-01-10 10:00:00', '2030-01-10 10:45:00');
        $booking->update(['custom_fields' => ['location' => 'Sala 1 & 2']]);
        $booking->load('publicReferenceRecord', 'service');

        $url = app(GoogleCalendarUrl::class)->for($booking);
        $this->assertNotNull($url);
        $this->assertStringContainsString('action=TEMPLATE', $url);
        $this->assertStringContainsString('ctz=Europe%2FMadrid', $url);
        $this->assertStringContainsString('Sala%201%20%26%202', $url);
        $this->assertStringContainsString('Los%20cambios%20posteriores%20no%20se%20sincronizan%20autom%C3%A1ticamente.', $url);
        $this->assertStringNotContainsString('Ana', $url);
        $this->assertStringNotContainsString('google-url%40example.test', $url);

        $booking->update(['status' => 'pendiente']);
        $this->assertNull(app(GoogleCalendarUrl::class)->for($booking->fresh()));
        $booking->update(['status' => 'pendiente', 'starts_at' => null, 'ends_at' => null]);
        $this->assertNull(app(GoogleCalendarUrl::class)->for($booking->fresh()));
    }

    public function test_google_calendar_url_uses_europe_madrid_wall_time(): void
    {
        $customer = Customer::create(['first_name' => 'Ana', 'email' => 'google-timezone@example.test']);
        $booking = $this->booking($customer, '2025-03-30 01:30:00', '2025-03-30 03:30:00');
        $booking->load('publicReferenceRecord', 'service');

        $url = app(GoogleCalendarUrl::class)->for($booking);
        $this->assertStringContainsString('dates=20250330T013000%2F20250330T033000', $url);
        $this->assertStringContainsString('ctz=Europe%2FMadrid', $url);
    }

    public function test_google_calendar_action_respects_the_existing_booking_view_permission(): void
    {
        $customer = Customer::create(['first_name' => 'Ana', 'email' => 'google-permission@example.test']);
        $booking = $this->booking($customer, '2030-01-10 10:00:00', '2030-01-10 10:45:00');

        $operator = User::factory()->create();
        $admin = $this->createCrmUser('admin');
        $this->assertFalse(Gate::forUser($operator)->allows('view', $booking));
        $this->assertTrue(Gate::forUser($admin)->allows('view', $booking));
    }

    public function test_icalendar_export_has_rfc5545_content_and_downloads_for_authorized_users(): void
    {
        $customer = Customer::create(['first_name' => 'Ana', 'email' => 'ical@example.test']);
        $booking = $this->booking($customer, '2025-03-30 01:30:00', '2025-03-30 03:30:00');
        $booking->update(['custom_fields' => ['location' => "Sala, 1; Centro\nPlanta 2"]]);
        $booking->load('service', 'publicReferenceRecord');
        $ics = app(IcalendarEvent::class)->for($booking);

        $this->assertStringStartsWith("BEGIN:VCALENDAR\r\n", $ics);
        $this->assertStringContainsString('UID:booking-'.$booking->id.'@aurora', $ics);
        $this->assertStringContainsString('DTSTAMP:', $ics);
        $this->assertStringContainsString('DTSTART;TZID=Europe/Madrid:20250330T013000', $ics);
        $this->assertStringContainsString('DTEND;TZID=Europe/Madrid:20250330T033000', $ics);
        $this->assertStringContainsString('LOCATION:Sala\\, 1\\; Centro\\nPlanta 2', $ics);
        $this->assertStringNotContainsString('Ana', $ics);
        $this->assertStringNotContainsString('ical@example.test', $ics);
        $this->assertStringNotContainsString('notes', strtolower($ics));

        $this->actingAs($this->createCrmUser('admin'));
        $response = $this->get(route('admin.bookings.calendar-ics', ['booking' => $booking]));
        $response->assertOk()
            ->assertHeader('content-type', 'text/calendar; charset=UTF-8')
            ->assertHeader('content-disposition', 'attachment; filename="aurora-booking-'.$booking->id.'.ics"');
    }

    public function test_service_and_status_filters_include_cancelled_only_when_selected(): void
    {
        $customer = Customer::create(['first_name' => 'Ana', 'email' => 'filters@example.test']);
        $otherService = Service::create(['name' => 'Otro servicio']);
        $this->source->services()->attach($otherService, ['is_active' => true, 'duration_minutes' => 45]);
        $confirmed = $this->booking($customer, '2030-01-10 10:00:00', '2030-01-10 10:45:00');
        $cancelled = $this->booking($customer, '2030-01-10 11:00:00', '2030-01-10 11:45:00');
        $cancelled->update(['status' => 'cancelada']);
        $other = $this->booking($customer, '2030-01-10 12:00:00', '2030-01-10 12:45:00', $otherService);
        $widget = app(BookingsCalendar::class);
        $info = new FetchInfo(['startStr' => '2030-01-10T00:00:00+01:00', 'endStr' => '2030-01-11T00:00:00+01:00']);

        $widget->serviceFilter = $this->service->id;
        $this->assertSame([(string) $confirmed->id], $widget->getEvents($info)->map(fn ($event) => $event->toCalendarObject(0, true)['extendedProps']['key'])->all());
        $widget->statusFilter = 'cancelada';
        $cancelledEvent = $widget->getEvents($info)->sole();
        $this->assertSame((string) $cancelled->id, $cancelledEvent->toCalendarObject(0, true)['extendedProps']['key']);
        $this->assertSame('#dc2626', $cancelledEvent->getBackgroundColor());
        $this->assertStringStartsWith('Cancelada', $cancelledEvent->getTitle());
        $widget->serviceFilter = $otherService->id;
        $widget->statusFilter = null;
        $this->assertSame([(string) $other->id], $widget->getEvents($info)->map(fn ($event) => $event->toCalendarObject(0, true)['extendedProps']['key'])->all());
    }

    public function test_new_booking_action_uses_existing_create_permission(): void
    {
        $operator = \App\Models\User::factory()->create();
        $this->assertFalse(Gate::forUser($operator)->allows('create', Booking::class));

        $admin = $this->createCrmUser('admin');
        $this->assertTrue(Gate::forUser($admin)->allows('create', Booking::class));
    }

    private function booking(Customer $customer, string $start, string $end, ?Service $service = null): Booking
    {
        return Booking::create([
            'customer_id' => $customer->id,
            'source_id' => $this->source->id,
            'service_id' => ($service ?? $this->service)->id,
            'booking_mode' => 'time_slots',
            'status' => 'confirmada',
            'starts_at' => $start,
            'ends_at' => $end,
        ]);
    }
}
