<?php

namespace Tests\Feature;

use App\Filament\Resources\Bookings\Pages\ViewBooking;
use App\Filament\Resources\Interactions\Pages\ViewInteraction;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Service;
use App\Models\Source;
use App\Rules\InteractionOriginalData;
use App\Services\BookingScheduler;
use App\Services\GoogleCalendarService;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ConfiguresManualBookingCalendar;
use Tests\Concerns\CreatesCrmUsers;
use Tests\Concerns\RebuildsMySqlDatabase;
use Tests\TestCase;

class InteractionOriginalDataTest extends TestCase
{
    use ConfiguresManualBookingCalendar;
    use CreatesCrmUsers;
    use RebuildsMySqlDatabase;

    private Customer $customer;

    private Source $source;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->createCrmUser('manager'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->customer = Customer::create(['first_name' => 'Maria', 'last_name' => 'Garcia', 'email' => 'maria@example.test', 'phone' => '600111222']);
        $this->source = Source::create(['name' => 'Web', 'slug' => 'web', 'api_token' => 'token', 'is_active' => true]);
        $this->configureManualBookingCalendar($this->source);
        $this->service = Service::create(['name' => 'Servicio solicitado']);
        $this->source->services()->attach($this->service, ['is_active' => true, 'duration_minutes' => 45]);
        $calendar = Mockery::mock(GoogleCalendarService::class);
        $calendar->shouldReceive('createEventFromBooking')->andReturn('test-event');
        $calendar->shouldReceive('updateEventFromBooking')->andReturnNull();
        $this->app->instance(GoogleCalendarService::class, $calendar);
    }

    protected function tearDown(): void
    {
        DB::table('bookings')->delete();
        parent::tearDown();
    }

    private function interaction(array $originals = []): Interaction
    {
        return Interaction::create([
            'customer_id' => $this->customer->id, 'source_id' => $this->source->id,
            'service_id' => $this->service->id, 'status' => 'nuevo', 'message' => 'Mensaje original',
            ...$originals,
        ])->fresh();
    }

    private static function fields(): array
    {
        return [
            ['id' => 'text', 'label' => 'Texto', 'type' => 'text', 'value' => 'Original'],
            ['id' => 'zero', 'label' => 'Cantidad cero', 'type' => 'number', 'value' => 0],
            ['id' => 'decimal', 'label' => 'Decimal', 'type' => 'number', 'value' => 2.5],
            ['id' => 'yes', 'label' => 'Aceptado', 'type' => 'checkbox', 'value' => true],
            ['id' => 'no', 'label' => 'Rechazado', 'type' => 'checkbox', 'value' => false],
        ];
    }

    public static function modes(): iterable
    {
        yield 'request_only' => ['request_only', null, null];
        yield 'date_only' => ['date_only', '2026-11-16', null];
        yield 'time_slots' => ['time_slots', '2026-11-16', '10:15'];
        yield 'optional preferences' => [null, null, null];
    }

    #[DataProvider('modes')]
    public function test_originals_are_optional_and_independent_of_customer(?string $mode, ?string $date, ?string $time): void
    {
        $customerBefore = $this->customer->fresh()->getRawOriginal();
        $record = $this->interaction([
            'booking_mode' => $mode, 'requested_date' => $date, 'requested_time' => $time,
            'submitted_first_name' => 'Maria nueva', 'submitted_last_name' => 'Lopez',
            'submitted_email' => 'otra@example.test', 'submitted_phone' => '+34 600 333 444',
            'custom_fields' => self::fields(),
        ]);
        $this->assertSame($mode, $record->booking_mode);
        $this->assertSame($date, $record->requested_date?->toDateString());
        $this->assertSame($time, $record->requested_time === null ? null : substr($record->requested_time, 0, 5));
        $this->assertSame('Lopez', $record->submitted_last_name);
        $this->assertJsonDataSame(self::fields(), $record->custom_fields);
        $this->assertSame($customerBefore, $this->customer->fresh()->getRawOriginal());
        $before = $record->getRawOriginal();
        Livewire::test(ViewInteraction::class, ['record' => $record->id])
            ->assertSee('Identidad original de la solicitud')->assertSee('Ficha actual del cliente')
            ->assertSee('Diferencias respecto a la ficha actual')->assertSee('Maria nueva')->assertSee('Garcia')
            ->assertSee('Servicio solicitado')->assertSee('Mensaje original')
            ->assertSee('Cantidad cero')->assertSee('Decimal')->assertSee('Sí')->assertSee('No');
        $this->assertSame(['Nombre', 'Apellidos', 'Email', 'Teléfono'], $record->submittedIdentityDifferences());
        $this->assertSame($before, $record->fresh()->getRawOriginal());
    }

    public function test_additive_migration_preserves_existing_interactions_and_rolls_back_cleanly(): void
    {
        $migration = require database_path('migrations/2026_10_25_000000_add_original_request_data_to_interactions_table.php');
        $migration->down();
        $id = DB::table('interactions')->insertGetId([
            'customer_id' => $this->customer->id, 'source_id' => $this->source->id,
            'service_id' => $this->service->id, 'status' => 'nuevo', 'message' => 'Registro anterior',
        ]);
        $migration->up();
        $record = Interaction::findOrFail($id);
        $this->assertSame('Registro anterior', $record->message);
        $this->assertSame($this->customer->id, $record->customer_id);
        foreach (array_keys(InteractionOriginalData::rules()) as $field) {
            $this->assertNull($record->{$field});
        }
        $migration->down();
        $this->assertDatabaseHas('interactions', ['id' => $id, 'message' => 'Registro anterior']);
        $migration->up();
    }

    public function test_identity_limits_and_nullable_original_data_are_accepted(): void
    {
        $record = $this->interaction([
            'submitted_first_name' => str_repeat('a', 255), 'submitted_last_name' => str_repeat('b', 255),
            'submitted_email' => null, 'submitted_phone' => str_repeat('1', 255), 'custom_fields' => null,
        ]);
        $this->assertSame(255, strlen($record->submitted_first_name));
        $this->assertSame(255, strlen($record->submitted_last_name));
        $this->assertSame(255, strlen($record->submitted_phone));
        $this->assertNull($record->submitted_email);
        $this->assertNull($record->custom_fields);
    }

    public function test_legacy_interactions_render_without_inventing_original_identity(): void
    {
        $record = $this->interaction();
        $this->assertNull($record->booking_mode);
        $this->assertNull($record->requested_date);
        $this->assertNull($record->requested_time);
        $this->assertNull($record->custom_fields);
        Livewire::test(ViewInteraction::class, ['record' => $record->id])
            ->assertSee('Ficha actual del cliente')->assertSee('Garcia')->assertSee('No registrada')
            ->assertDontSee('Identidad original de la solicitud')->assertDontSee('Campos originales del formulario');
        $this->assertSame([], $record->submittedIdentityDifferences());
    }

    public function test_matching_identity_has_no_difference_warning_and_tracks_customer_changes(): void
    {
        $record = $this->interaction([
            'submitted_first_name' => 'Maria', 'submitted_last_name' => 'Garcia',
            'submitted_email' => 'maria@example.test', 'submitted_phone' => '600111222',
        ]);
        Livewire::test(ViewInteraction::class, ['record' => $record->id])->assertDontSee('Diferencias respecto a la ficha actual');
        $this->customer->update(['phone' => '600999999']);
        $this->assertSame(['Teléfono'], $record->fresh()->submittedIdentityDifferences());
        $this->assertSame('600111222', $record->fresh()->submitted_phone);
    }

    public function test_originals_survive_conversion_confirmation_and_rescheduling(): void
    {
        $record = $this->interaction([
            'booking_mode' => 'time_slots', 'requested_date' => '2026-11-16', 'requested_time' => '10:15',
            'submitted_first_name' => 'Nombre enviado', 'custom_fields' => self::fields(),
        ]);
        $originals = array_intersect_key($record->getRawOriginal(), InteractionOriginalData::rules() + ['message' => []]);
        Livewire::test(ViewInteraction::class, ['record' => $record->id])
            ->callAction('createBooking', data: ['status' => 'pendiente'])->assertHasNoActionErrors();
        $booking = $record->bookings()->sole();
        Livewire::test(ViewBooking::class, ['record' => $booking->id])
            ->callAction('scheduleAndConfirm', data: ['booking_date' => now()->addDays(5)->toDateString(), 'start_time' => '14:00', 'duration_minutes' => 45])
            ->assertHasNoActionErrors();
        app(BookingScheduler::class)->updateManual($booking->fresh(), [
            'starts_at' => now()->addDays(6)->setTime(15, 0), 'ends_at' => now()->addDays(6)->setTime(16, 0),
        ], actor: $this->bookingActor());
        $this->assertSame($originals, array_intersect_key($record->fresh()->getRawOriginal(), $originals));
        $this->assertSame('600111222', $this->customer->fresh()->phone);
    }

    public function test_visitor_html_is_escaped_in_identity_message_and_custom_fields(): void
    {
        $unsafe = '<img src=x onerror="alert(1)"><script>alert(2)</script>';
        $record = $this->interaction([
            'submitted_first_name' => $unsafe, 'message' => $unsafe,
            'custom_fields' => [['id' => 'unsafe', 'label' => $unsafe, 'type' => 'text', 'value' => $unsafe]],
        ]);
        Livewire::test(ViewInteraction::class, ['record' => $record->id])
            ->assertSee(e($unsafe), escape: false)->assertDontSee($unsafe, escape: false);
        $this->assertSame($unsafe, $record->fresh()->custom_fields[0]['value']);
    }

    public static function malformedFields(): iterable
    {
        yield 'invalid JSON' => ['{invalid'];
        yield 'JSON scalar' => ['42'];
        yield 'JSON string' => ['"text"'];
        yield 'object' => ['{"company":"bad"}'];
        yield 'invalid row' => ['[{"label":[],"value":{"nested":true}}]'];
    }

    #[DataProvider('malformedFields')]
    public function test_malformed_stored_json_cannot_break_rendering_or_status_updates(string $json): void
    {
        $record = $this->interaction();
        // Invalid syntax cannot exist in a MySQL JSON column. Check both its physical
        // rejection and the display guard on an in-memory corrupt model, without
        // weakening the schema or disabling JSON validation for the test.
        json_decode($json);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $transient = new Interaction;
            $transient->setRawAttributes([...$record->getAttributes(), 'custom_fields' => $json]);
            $this->assertSame([], $transient->originalCustomFieldsForDisplay());
            try {
                DB::table('interactions')->where('id', $record->id)->update(['custom_fields' => $json]);
                $this->fail('MySQL must reject invalid JSON syntax');
            } catch (QueryException $exception) {
                $this->assertSame(3140, (int) $exception->errorInfo[1]);
            }
            Livewire::test(ViewInteraction::class, ['record' => $record->id])->assertSee('Mensaje original');
            $record->update(['status' => 'contactado']);
            $this->assertNull($record->fresh()->custom_fields);

            return;
        }
        DB::table('interactions')->where('id', $record->id)->update(['custom_fields' => $json]);
        $record = $record->fresh();
        $stored = $record->getRawOriginal('custom_fields');
        $this->assertJsonDataSame(json_decode($json, true), $record->custom_fields);
        $this->assertSame([], $record->originalCustomFieldsForDisplay());
        Livewire::test(ViewInteraction::class, ['record' => $record->id])->assertSee('Mensaje original');
        $record->update(['status' => 'contactado']);
        $this->assertSame($stored, $record->fresh()->getRawOriginal('custom_fields'));
    }

    public static function invalidOriginals(): iterable
    {
        yield 'mode' => [['booking_mode' => 'unknown'], 'booking_mode'];
        yield 'first name length' => [['submitted_first_name' => str_repeat('a', 256)], 'submitted_first_name'];
        yield 'last name length' => [['submitted_last_name' => str_repeat('a', 256)], 'submitted_last_name'];
        yield 'email' => [['submitted_email' => 'invalid'], 'submitted_email'];
        yield 'phone length' => [['submitted_phone' => str_repeat('1', 256)], 'submitted_phone'];
        yield 'time' => [['requested_time' => '25:00'], 'requested_time'];
        yield 'numeric string' => [['custom_fields' => [['id' => 'n', 'label' => 'N', 'type' => 'number', 'value' => '0']]], 'custom_fields'];
        yield 'boolean string' => [['custom_fields' => [['id' => 'b', 'label' => 'B', 'type' => 'checkbox', 'value' => 'false']]], 'custom_fields'];
        yield 'too many fields' => [['custom_fields' => array_fill(0, 51, ['id' => 'a', 'label' => 'A', 'type' => 'text', 'value' => 'x'])], 'custom_fields'];
    }

    #[DataProvider('invalidOriginals')]
    public function test_invalid_originals_are_rejected_before_insertion(array $data, string $field): void
    {
        $this->assertTrue(Validator::make($data, InteractionOriginalData::rules())->fails());
        try {
            $this->interaction($data);
            $this->fail('Invalid original data must be rejected');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }
        $this->assertDatabaseCount('interactions', 0);
    }
}
