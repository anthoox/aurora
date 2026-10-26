<?php

namespace Tests\Feature\Api;

use App\Http\Middleware\BookingRequestProtocol;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Service;
use App\Models\Source;
use App\Models\User;
use App\Services\GoogleCalendarService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BookingRequestEndpointTest extends TestCase
{
    use RefreshDatabase;

    private Source $source;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-01-15 08:00:00');
        CarbonImmutable::setTestNow('2026-01-15 08:00:00');
        User::factory()->create(); // Exercise the existing database notification observer too.
        $this->service = Service::create(['name' => 'Consulta']);
        $this->source = Source::create(['name' => 'Web', 'slug' => 'web', 'api_token' => 'test-token', 'is_active' => true]);
        $this->source->services()->attach($this->service, ['is_active' => true, 'duration_minutes' => 30]);
        $calendar = Mockery::mock(GoogleCalendarService::class);
        $calendar->shouldNotReceive('createEventFromBooking');
        $calendar->shouldNotReceive('updateEventFromBooking');
        $calendar->shouldNotReceive('deleteEvent');
        $this->app->instance(GoogleCalendarService::class, $calendar);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function payload(array $changes = []): array
    {
        return array_replace([
            'first_name' => 'María', 'last_name' => 'López', 'email' => 'maria@example.test',
            'phone' => '+34 600 333 444', 'service_id' => $this->service->id, 'booking_mode' => 'request_only',
        ], $changes);
    }

    private function submit(array $changes = [], ?string $key = null, array $headers = [])
    {
        return $this->postJson('/api/booking-requests', $this->payload($changes), array_replace([
            'X-Aurora-Token' => $this->source->api_token, 'Idempotency-Key' => $key ?? (string) Str::uuid(),
        ], $headers));
    }

    private function snapshot(): array
    {
        $result = [];
        foreach (['customers', 'interactions', 'bookings', 'notifications', 'integration_request_receipts', 'integration_customer_email_locks'] as $table) {
            $result[$table] = DB::table($table)->get()->map(fn ($row) => (array) $row)->all();
        }

        return $result;
    }

    private function assertCustomFieldsSame(array $expected, array $actual): void
    {
        // MySQL JSON canonicalizes object key order; list order and scalar types must stay exact.
        $sort = function (array $fields): array {
            foreach ($fields as &$field) {
                ksort($field);
            }

            return $fields;
        };
        $this->assertSame($sort($expected), $sort($actual));
    }

    public static function modes(): iterable
    {
        yield 'request_only' => ['request_only', []];
        yield 'date_only' => ['date_only', ['requested_date' => '2026-02-16']];
        yield 'time_slots' => ['time_slots', ['requested_date' => '2026-02-16', 'requested_time' => '10:15']];
    }

    #[DataProvider('modes')]
    public function test_modes_create_original_interactions_without_bookings(string $mode, array $preference): void
    {
        $fields = [
            ['id' => 'n', 'label' => 'Número', 'type' => 'number', 'value' => 0],
            ['id' => 'd', 'label' => 'Decimal', 'type' => 'number', 'value' => 2.5],
            ['id' => 'b', 'label' => 'Consentimiento', 'type' => 'checkbox', 'value' => false],
            ['id' => 't', 'label' => '日本語', 'type' => 'text', 'value' => ''],
            ['id' => 's', 'label' => 'Espacios', 'type' => 'textarea', 'value' => "  texto\n  "],
        ];
        $response = $this->submit(['booking_mode' => $mode, ...$preference, 'message' => '  Mensaje original  ', 'custom_fields' => $fields])->assertCreated();
        $lead = Interaction::findOrFail($response->json('data.interaction_id'));
        $response->assertExactJson(['message' => 'Solicitud recibida', 'data' => ['interaction_id' => $lead->id, 'status' => 'nuevo', 'booking_mode' => $mode]]);
        $this->assertSame('booking', $lead->origin_type);
        $this->assertSame($this->source->id, $lead->source_id);
        $this->assertSame($this->service->id, $lead->service_id);
        $this->assertSame('María', $lead->submitted_first_name);
        $this->assertSame('López', $lead->submitted_last_name);
        $this->assertSame('maria@example.test', $lead->submitted_email);
        $this->assertSame('+34 600 333 444', $lead->submitted_phone);
        $this->assertSame($preference['requested_date'] ?? null, $lead->requested_date?->toDateString());
        $this->assertSame($preference['requested_time'] ?? null, $lead->requested_time ? substr($lead->requested_time, 0, 5) : null);
        $this->assertCustomFieldsSame($fields, $lead->custom_fields);
        $this->assertSame('  Mensaje original  ', $lead->message);
        $this->assertSame($lead->customer_id, Customer::sole()->id);
        $this->assertDatabaseCount('bookings', 0);
        $this->assertDatabaseCount('booking_events', 0);
    }

    public function test_existing_customer_is_never_overwritten_and_phone_is_not_an_identifier(): void
    {
        $customer = Customer::create(['first_name' => 'Original', 'last_name' => 'Ficha', 'email' => ' MARIA@example.test', 'phone' => '111', 'internal_notes' => 'Privadas'])->fresh();
        $original = $customer->getRawOriginal();
        $this->submit(['email' => '  MARIA@EXAMPLE.TEST  '])->assertCreated();
        $this->assertSame($original, $customer->fresh()->getRawOriginal());
        $this->assertSame('MARIA@EXAMPLE.TEST', Interaction::sole()->submitted_email);
        $this->assertSame($customer->id, Interaction::sole()->customer_id);
        $this->submit(['email' => 'otra@example.test', 'phone' => '111'])->assertCreated();
        $this->assertDatabaseCount('customers', 2);
        $this->assertSame('otra@example.test', Customer::where('id', '!=', $customer->id)->sole()->email);
    }

    public function test_new_customer_email_is_normalized_but_original_case_is_preserved(): void
    {
        $this->submit(['email' => '  NUEVA@EXAMPLE.TEST  '])->assertCreated();
        $this->assertSame('nueva@example.test', Customer::sole()->email);
        $this->assertSame('NUEVA@EXAMPLE.TEST', Interaction::sole()->submitted_email);
    }

    public function test_historical_ambiguity_is_rejected_atomically(): void
    {
        Customer::create(['first_name' => 'Uno', 'email' => 'maria@example.test']);
        Customer::create(['first_name' => 'Dos', 'email' => ' maria@example.test']);
        $before = $this->snapshot();
        $this->submit()->assertConflict()->assertExactJson(['message' => 'Conflicto en la solicitud.']);
        $this->assertSame($before, $this->snapshot());
    }

    public static function invalidPayloads(): iterable
    {
        foreach (['customer_id', 'source_id', 'status', 'origin_type', 'notes', 'starts_at', 'ends_at', 'availability_policy', 'metadata', 'unexpected'] as $field) {
            yield "forged {$field}" => [[$field => 'forged'], $field];
        }
        yield 'name limit' => [['first_name' => str_repeat('ñ', 256)], 'first_name'];
        yield 'last limit' => [['last_name' => str_repeat('ñ', 256)], 'last_name'];
        yield 'phone limit' => [['phone' => str_repeat('1', 256)], 'phone'];
        yield 'message limit' => [['message' => str_repeat('a', 5001)], 'message'];
        yield 'bad email' => [['email' => 'bad'], 'email'];
        yield 'numeric service string' => [['service_id' => '1'], 'service_id'];
        yield 'bad mode' => [['booking_mode' => 'other'], 'booking_mode'];
        yield 'request date' => [['requested_date' => '2026-02-16'], 'requested_date'];
        yield 'request empty time' => [['requested_time' => ''], 'requested_time'];
        yield 'date missing' => [['booking_mode' => 'date_only'], 'requested_date'];
        yield 'date has time' => [['booking_mode' => 'date_only', 'requested_date' => '2026-02-16', 'requested_time' => '10:00'], 'requested_time'];
        yield 'time missing' => [['booking_mode' => 'time_slots', 'requested_date' => '2026-02-16'], 'requested_time'];
        yield 'impossible date' => [['booking_mode' => 'date_only', 'requested_date' => '2026-02-30'], 'requested_date'];
        yield 'past date' => [['booking_mode' => 'date_only', 'requested_date' => '2026-01-14'], 'requested_date'];
        yield 'past time' => [['booking_mode' => 'time_slots', 'requested_date' => '2026-01-15', 'requested_time' => '07:00'], 'requested_time'];
        yield 'spring gap' => [['booking_mode' => 'time_slots', 'requested_date' => '2026-03-29', 'requested_time' => '02:30'], 'requested_time'];
        yield 'autumn ambiguity' => [['booking_mode' => 'time_slots', 'requested_date' => '2026-10-25', 'requested_time' => '02:30'], 'requested_time'];
        yield 'number string' => [['custom_fields' => [['id' => 'n', 'label' => 'N', 'type' => 'number', 'value' => '0']]], 'custom_fields'];
        yield 'boolean number' => [['custom_fields' => [['id' => 'b', 'label' => 'B', 'type' => 'checkbox', 'value' => 0]]], 'custom_fields'];
    }

    #[DataProvider('invalidPayloads')]
    public function test_invalid_data_is_rejected_without_writes(array $changes, string $field): void
    {
        $before = $this->snapshot();
        $this->submit($changes)->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_service_membership_activity_and_modes_are_checked(): void
    {
        $other = Service::create(['name' => 'Ajeno']);
        $this->submit(['service_id' => $other->id])->assertUnprocessable()->assertJsonValidationErrors('service_id');
        $this->source->services()->updateExistingPivot($this->service->id, ['is_active' => false]);
        $this->submit()->assertUnprocessable()->assertJsonValidationErrors('service_id');
        $this->source->services()->updateExistingPivot($this->service->id, ['is_active' => true, 'duration_minutes' => null]);
        $this->submit(['booking_mode' => 'time_slots', 'requested_date' => '2026-02-16', 'requested_time' => '10:00'])
            ->assertUnprocessable()->assertJsonValidationErrors('booking_mode');
        $this->assertDatabaseCount('customers', 0);
        $this->assertDatabaseCount('integration_request_receipts', 0);
    }

    public function test_authentication_and_idempotency_header_are_required(): void
    {
        $this->submit(headers: ['X-Aurora-Token' => 'invalid'])->assertUnauthorized();
        $this->submit(headers: ['X-Aurora-Token' => 'TEST-TOKEN'])->assertUnauthorized();
        $this->submit(headers: ['X-Aurora-Token' => ''])->assertUnauthorized();
        $this->submit(headers: ['Idempotency-Key' => ''])->assertUnprocessable();
        $this->submit(headers: ['Idempotency-Key' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
        $this->source->update(['is_active' => false]);
        $this->submit()->assertUnauthorized();
        $this->assertDatabaseCount('interactions', 0);
    }

    public function test_idempotency_preserves_original_response_even_after_status_and_time_change(): void
    {
        $key = (string) Str::uuid();
        $payload = ['booking_mode' => 'date_only', 'requested_date' => '2026-02-16'];
        $first = $this->submit($payload, $key)->assertCreated()->json();
        Interaction::sole()->update(['status' => 'contactado']);
        $before = $this->snapshot();
        Carbon::setTestNow('2027-01-15 08:00:00');
        CarbonImmutable::setTestNow('2027-01-15 08:00:00');
        $this->submit($payload, strtoupper($key))->assertCreated()->assertExactJson($first);
        $this->submit([...$payload, 'first_name' => 'Distinto'], $key)->assertConflict();
        $this->assertSame($before, $this->snapshot());
        $this->assertDatabaseCount('interactions', 1);
    }

    public function test_independent_keys_and_sources_have_independent_receipts(): void
    {
        $key = (string) Str::uuid();
        $first = $this->submit(key: $key)->assertCreated()->json('data.interaction_id');
        $second = $this->submit()->assertCreated()->json('data.interaction_id');
        $source = Source::create(['name' => 'Otra', 'slug' => 'otra', 'api_token' => 'other', 'is_active' => true]);
        $source->services()->attach($this->service, ['is_active' => true, 'duration_minutes' => 30]);
        $third = $this->submit(key: $key, headers: ['X-Aurora-Token' => 'other'])->assertCreated()->json('data.interaction_id');
        $this->assertCount(3, array_unique([$first, $second, $third]));
        $this->assertDatabaseCount('customers', 1);
    }

    public function test_key_order_and_omitted_nullable_fields_do_not_change_the_hash(): void
    {
        $key = (string) Str::uuid();
        $first = $this->submit(key: $key)->assertCreated()->json();
        $payload = array_reverse($this->payload(['message' => null]), true);
        $this->postJson('/api/booking-requests', $payload, ['X-Aurora-Token' => 'test-token', 'Idempotency-Key' => $key])
            ->assertCreated()->assertExactJson($first);
        $this->assertDatabaseCount('interactions', 1);
    }

    public function test_atomic_rollback_and_sanitized_error_when_persistence_fails(): void
    {
        Interaction::creating(function (): void {
            throw new \RuntimeException('secret SQL token test-token');
        });
        $before = $this->snapshot();
        $this->submit()->assertStatus(500)->assertExactJson(['message' => 'No se pudo procesar la solicitud.']);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_raw_json_and_transport_errors_are_uniform(): void
    {
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_AURORA_TOKEN' => 'test-token', 'HTTP_IDEMPOTENCY_KEY' => (string) Str::uuid()];
        $this->call('POST', '/api/booking-requests', [], [], [], $headers, '{broken')->assertStatus(400)->assertHeader('Content-Type', 'application/json');
        $this->call('POST', '/api/booking-requests', [], [], [], [...$headers, 'CONTENT_TYPE' => 'text/plain'], '{}')->assertStatus(415)->assertHeader('Content-Type', 'application/json');
        $this->call('POST', '/api/booking-requests', [], [], [], [...$headers, 'HTTP_ACCEPT' => 'text/html'], '{}')->assertStatus(406)->assertHeader('Content-Type', 'application/json');
        foreach (['[]', '{"custom_fields":{}}', '{"custom_fields":[[]]}'] as $body) {
            $this->call('POST', '/api/booking-requests', [], [], [], $headers, $body)->assertUnprocessable()->assertHeader('Content-Type', 'application/json');
        }
        $this->call('POST', '/api/booking-requests', [], [], [], $headers, str_repeat(' ', BookingRequestProtocol::MAX_BODY_BYTES + 1))
            ->assertStatus(413)->assertHeader('Content-Type', 'application/json');
        $this->assertDatabaseCount('interactions', 0);
        $this->call('POST', '/api/booking-requests', [], [], [], [...$headers, 'CONTENT_TYPE' => 'Application/JSON; charset=utf-8'], json_encode($this->payload()))
            ->assertCreated();
    }

    public function test_maximum_field_lengths_and_valid_transition_hours_are_accepted(): void
    {
        foreach ([['2026-03-29', '03:30'], ['2026-10-25', '03:30']] as [$date, $time]) {
            $this->submit(['booking_mode' => 'time_slots', 'requested_date' => $date, 'requested_time' => $time,
                'first_name' => str_repeat('ñ', 255), 'last_name' => str_repeat('a', 255), 'phone' => str_repeat('1', 255), 'message' => str_repeat('日', 5000)])
                ->assertCreated();
        }
    }

    public function test_body_boundary_and_full_custom_field_contract_fit_the_limit(): void
    {
        $fields = [];
        for ($i = 0; $i < 50; $i++) {
            $fields[] = ['id' => str_repeat('i', 98).sprintf('%02d', $i), 'label' => str_repeat('日', 255), 'type' => 'textarea', 'value' => str_repeat('😀', 5000)];
        }
        // Default JSON escaping expands each emoji into a surrogate pair (12 bytes).
        $body = json_encode($this->payload(['custom_fields' => $fields]), JSON_THROW_ON_ERROR);
        $this->assertLessThan(BookingRequestProtocol::MAX_BODY_BYTES, strlen($body));
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_AURORA_TOKEN' => 'test-token', 'HTTP_IDEMPOTENCY_KEY' => (string) Str::uuid()];
        $padded = $body.str_repeat(' ', BookingRequestProtocol::MAX_BODY_BYTES - strlen($body));
        $this->call('POST', '/api/booking-requests', [], [], [], $headers, $padded)->assertCreated();
        $this->assertCustomFieldsSame($fields, Interaction::sole()->custom_fields);
        $this->call('POST', '/api/booking-requests', [], [], [], [...$headers, 'CONTENT_LENGTH' => 1], $padded.' ')->assertStatus(413);
        $this->assertDatabaseCount('interactions', 1);
    }

    public function test_ip_limit_also_applies_to_invalid_credentials(): void
    {
        $ip = 'booking-requests:ip:'.hash('sha256', '127.0.0.1');
        for ($i = 0; $i < 120; $i++) {
            RateLimiter::hit($ip, 60);
        }
        $this->submit(headers: ['X-Aurora-Token' => 'bad'])->assertStatus(429)->assertHeader('Retry-After');
        $this->assertDatabaseCount('customers', 0);
    }

    public function test_rate_limits_return_json_without_new_records(): void
    {
        $key = 'booking-requests:source:'.$this->source->id;
        for ($i = 0; $i < 60; $i++) {
            RateLimiter::hit($key, 60);
        }
        $this->submit()->assertStatus(429)->assertHeader('Retry-After')->assertHeader('Content-Type', 'application/json');
        $this->assertDatabaseCount('interactions', 0);
    }

    public function test_requested_slot_may_be_occupied_and_availability_remains_unchanged(): void
    {
        $customer = Customer::create(['first_name' => 'Ocupado', 'email' => 'occupied@example.test']);
        $this->source->openingHours()->create(['day_of_week' => 1, 'opens_at' => '09:00', 'closes_at' => '12:00']);
        Booking::withoutEvents(fn () => Booking::create([
            'customer_id' => $customer->id, 'source_id' => $this->source->id, 'service_id' => $this->service->id,
            'status' => 'confirmada', 'booking_mode' => 'time_slots', 'availability_policy' => 'blocking',
            'starts_at' => '2026-02-16 10:00:00', 'ends_at' => '2026-02-16 11:00:00',
        ]));
        $url = '/api/availability?service_id='.$this->service->id.'&date=2026-02-16';
        $before = $this->getJson($url, ['X-Aurora-Token' => 'test-token'])->assertOk()->json();
        $this->submit(['booking_mode' => 'time_slots', 'requested_date' => '2026-02-16', 'requested_time' => '10:15'])->assertCreated();
        $this->getJson($url, ['X-Aurora-Token' => 'test-token'])->assertOk()->assertExactJson($before);
        $this->assertDatabaseCount('bookings', 1);
        $this->assertDatabaseCount('booking_events', 0);
    }
}
