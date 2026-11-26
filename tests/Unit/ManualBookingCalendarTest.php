<?php

namespace Tests\Unit;

use App\Models\Booking;
use App\Models\Source;
use App\Services\BookingAvailabilityService;
use Carbon\CarbonImmutable;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\ValidationException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ManualBookingCalendarTest extends TestCase
{
    private Container $previousContainer;

    private string $previousTimezone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousTimezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Madrid');
        $this->previousContainer = Container::getInstance();
        $container = new Container;
        Container::setInstance($container);
        Facade::clearResolvedInstances();
        $container->instance('config', new Repository([
            'app' => ['timezone' => 'Europe/Madrid'],
            'bookings' => ['allowed_slot_intervals' => [15, 20, 30, 45, 60, 90]],
        ]));
        $container->instance('validator', new Factory(new Translator(new ArrayLoader, 'es'), $container));
        Facade::setFacadeApplication($container);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-20 08:00', 'Europe/Madrid'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        Mockery::close();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->previousContainer);
        Container::setInstance($this->previousContainer);
        date_default_timezone_set($this->previousTimezone);
        parent::tearDown();
    }

    public static function calendarCases(): iterable
    {
        yield 'weekly opening' => ['10:00', 45, [], true];
        yield 'short manual duration fits at closing' => ['11:45', 15, [], true];
        yield 'long manual duration fits at closing' => ['10:30', 90, [], true];
        yield 'long manual duration exceeds closing' => ['11:00', 90, [], false];
        yield 'before opening' => ['08:45', 30, [], false];
        yield 'at closing' => ['12:00', 30, [], false];
        yield 'off grid' => ['10:10', 30, [], false];
        yield 'source with twenty minute grid' => ['09:20', 30, [], true, 20];
        yield 'fifteen minutes is not always the source grid' => ['09:15', 30, [], false, 20];
        yield 'start with seconds is off grid' => ['10:00:30', 30, [], false];
        yield 'subminute duration is not rounded down' => ['11:45', 15.5, [], false];
        yield 'zero duration' => ['10:00', 0, [], false];
        yield 'negative duration' => ['10:00', -15, [], false];
        yield 'closed date' => ['10:00', 30, [['is_closed' => true]], false];
        yield 'special opening replaces weekly' => ['10:00', 30, [['opens_at' => '13:10', 'closes_at' => '15:10']], false];
        yield 'special grid starts at special opening' => ['13:25', 45, [['opens_at' => '13:10', 'closes_at' => '15:10']], true];
        yield 'cannot cross a break' => ['11:45', 90, [
            ['opens_at' => '11:00', 'closes_at' => '12:00'],
            ['opens_at' => '13:00', 'closes_at' => '14:00'],
        ], false];
    }

    public static function invalidSchedules(): iterable
    {
        yield 'missing schedule' => [null, null];
        yield 'missing end' => ['2026-11-23 10:00:00', null];
        yield 'missing start' => [null, '2026-11-23 11:00:00'];
        yield 'zero duration' => ['2026-11-23 10:00:00', '2026-11-23 10:00:00'];
        yield 'negative duration' => ['2026-11-23 11:00:00', '2026-11-23 10:00:00'];
        yield 'fractional minute' => ['2026-11-23 10:00:00', '2026-11-23 10:00:30'];
        yield 'past' => ['2026-11-19 10:00:00', '2026-11-19 11:00:00'];
        yield 'exactly now' => ['2026-11-20 08:00:00', '2026-11-20 09:00:00'];
    }

    #[DataProvider('invalidSchedules')]
    public function test_calendar_check_cannot_bypass_mandatory_schedule_rules(?string $start, ?string $end): void
    {
        $booking = new class extends Booking
        {
            protected $dateFormat = 'Y-m-d H:i:s';
        };
        $booking->setRawAttributes(['starts_at' => $start, 'ends_at' => $end]);
        // No source is loaded: invalid schedules fail before calendar queries.
        $this->expectException(ValidationException::class);
        (new BookingAvailabilityService)->isWithinCalendar($booking);
    }

    public function test_mandatory_schedule_validation_does_not_require_a_calendar(): void
    {
        $booking = new class extends Booking
        {
            protected $dateFormat = 'Y-m-d H:i:s';
        };
        $booking->setRawAttributes(['starts_at' => '2026-11-23 23:10:00', 'ends_at' => '2026-11-24 00:10:00']);
        (new BookingAvailabilityService)->assertValidSchedule($booking);
        $this->assertFalse($booking->relationLoaded('source'));
    }

    #[DataProvider('calendarCases')]
    public function test_real_duration_respects_the_effective_calendar(string $time, float $minutes, array $exceptions, bool $valid, int $slotInterval = 15): void
    {
        $source = Mockery::mock(Source::class)->makePartial();
        $source->setRawAttributes(['slot_interval_minutes' => $slotInterval]);
        $exceptionRows = collect($exceptions)->map(fn (array $row): object => (object) [
            'is_closed' => false, ...$row,
        ]);
        $exceptionQuery = Mockery::mock(HasMany::class);
        $exceptionQuery->shouldReceive('whereDate')->with('date', '2026-11-23')->andReturnSelf();
        $exceptionQuery->shouldReceive('where')->with('is_active', true)->andReturnSelf();
        $exceptionQuery->shouldReceive('orderBy')->with('opens_at')->andReturnSelf();
        $exceptionQuery->shouldReceive('get')->andReturn($exceptionRows);
        $source->shouldReceive('availabilityExceptions')->andReturn($exceptionQuery);

        $weeklyQuery = Mockery::mock(HasMany::class);
        $weeklyQuery->shouldReceive('where')->with('day_of_week', 1)->andReturnSelf();
        $weeklyQuery->shouldReceive('where')->with('is_active', true)->andReturnSelf();
        $weeklyQuery->shouldReceive('orderBy')->with('opens_at')->andReturnSelf();
        $weeklyQuery->shouldReceive('get')->andReturn(collect([(object) ['opens_at' => '09:00', 'closes_at' => '12:00']]));
        $source->shouldReceive('openingHours')->andReturn($weeklyQuery);

        $start = CarbonImmutable::parse('2026-11-23 '.$time, 'Europe/Madrid');
        $booking = new class extends Booking
        {
            protected $dateFormat = 'Y-m-d H:i:s';
        };
        $booking->setRawAttributes([
            'starts_at' => $start->format('Y-m-d H:i:s'),
            'ends_at' => $start->addSeconds((int) ($minutes * 60))->format('Y-m-d H:i:s'),
        ]);
        $booking->setRelation('source', $source);

        if (! $valid) {
            $this->expectException(ValidationException::class);
        }

        (new BookingAvailabilityService)->assertWithinCalendar($booking);
        $this->assertTrue($valid);
    }
}
