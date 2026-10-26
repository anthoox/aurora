<?php

namespace Tests\Feature\Api;

use App\Http\Middleware\ContactMessageProtocol;
use App\Models\ContactMessage;
use App\Models\Customer;
use App\Models\Service;
use App\Models\Source;
use App\Models\User;
use App\Services\ContactMessageConverter;
use App\Services\GoogleCalendarService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesCrmUsers;
use Tests\TestCase;

class ContactMessageReceptionTest extends TestCase
{
    use CreatesCrmUsers;
    use RefreshDatabase;

    private Source $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->source = Source::create(['name' => 'Web', 'slug' => 'contact-web', 'api_token' => 'contact-token', 'is_active' => true]);
        User::factory()->create(); // Existing observer notification, no human role needed for reception.
        $calendar = Mockery::mock(GoogleCalendarService::class);
        $calendar->shouldNotReceive('createEventFromBooking');
        $calendar->shouldNotReceive('updateEventFromBooking');
        $calendar->shouldNotReceive('deleteEvent');
        $this->app->instance(GoogleCalendarService::class, $calendar);
    }

    private function payload(array $changes = []): array
    {
        return array_replace(['first_name' => 'María', 'email' => 'MARIA@example.test', 'message' => '  Consulta original  '], $changes);
    }

    private function submit(array $changes = [], ?string $key = null, array $headers = [])
    {
        return $this->postJson('/api/contact-messages', $this->payload($changes), array_replace([
            'X-Aurora-Token' => 'contact-token', 'Idempotency-Key' => $key ?? (string) Str::uuid(),
        ], $headers));
    }

    private function snapshot(): array
    {
        $result = [];
        foreach (['customers', 'contact_messages', 'interactions', 'bookings', 'booking_events', 'notifications', 'integration_request_receipts'] as $table) {
            $result[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        }

        return $result;
    }

    private static function fields(): array
    {
        return [
            ['id' => 'zero', 'label' => 'Cero', 'type' => 'number', 'value' => 0],
            ['id' => 'decimal', 'label' => 'Decimal', 'type' => 'number', 'value' => 2.5],
            ['id' => 'false', 'label' => 'Consentimiento', 'type' => 'checkbox', 'value' => false],
            ['id' => 'unicode', 'label' => '日本語', 'type' => 'text', 'value' => ''],
            ['id' => 'space', 'label' => 'Espacios', 'type' => 'textarea', 'value' => "  línea\n  "],
        ];
    }

    public function test_reception_only_creates_contact_and_never_even_queries_customers(): void
    {
        $existing = Customer::create(['first_name' => 'Ficha', 'email' => 'maria@example.test', 'phone' => '111', 'internal_notes' => 'Privadas'])->fresh();
        $original = $existing->getRawOriginal();
        $queries = [];
        $recording = true;
        DB::listen(function ($query) use (&$queries, &$recording): void {
            if ($recording) {
                $queries[] = strtolower($query->sql);
            }
        });
        $response = $this->submit(['first_name' => '  María nueva  ', 'email' => '  MARIA@example.test  ',
            'phone' => '+34 600 333 444', 'custom_fields' => self::fields()])->assertCreated();
        $recording = false;
        $contact = ContactMessage::sole();
        $response->assertExactJson(['message' => 'Mensaje de contacto recibido correctamente', 'contact_message_id' => $contact->id]);
        $this->assertNull($contact->customer_id);
        $this->assertNull($contact->interaction_id);
        $this->assertSame($this->source->id, $contact->source_id);
        $this->assertSame('nuevo', $contact->status);
        $this->assertSame('  María nueva  ', $contact->first_name);
        $this->assertSame('MARIA@example.test', $contact->email);
        $this->assertSame('  Consulta original  ', $contact->message);
        $this->assertJsonDataSame(self::fields(), $contact->custom_fields);
        $this->assertSame($original, $existing->fresh()->getRawOriginal());
        $this->assertSame([], array_values(array_filter($queries, fn ($sql) => str_contains($sql, '`customers`'))));
        $this->assertDatabaseCount('customers', 1);
        $this->assertDatabaseCount('interactions', 0);
        $this->assertDatabaseCount('bookings', 0);
        $this->assertDatabaseCount('booking_events', 0);
    }

    public function test_required_fields_and_optional_defaults(): void
    {
        $this->submit()->assertCreated();
        $contact = ContactMessage::sole();
        foreach (['customer_id', 'interaction_id', 'last_name', 'phone', 'custom_fields', 'converted_at', 'responded_at'] as $field) {
            $this->assertNull($contact->$field);
        }
        $this->assertDatabaseCount('customers', 0);
    }

    public static function invalidData(): iterable
    {
        foreach (['customer_id', 'interaction_id', 'source_id', 'status', 'converted_at', 'responded_at', 'metadata', 'notes'] as $field) {
            yield "forged {$field}" => [[$field => 123], $field];
        }
        foreach (['first_name', 'last_name', 'email', 'phone'] as $field) {
            yield "length {$field}" => [[$field => str_repeat('a', 256)], $field];
        }
        foreach (['first_name', 'email', 'message'] as $field) {
            yield "required {$field}" => [[$field => null], $field];
        }
        yield 'long message' => [['message' => str_repeat('x', 5001)], 'message'];
        yield 'bad email' => [['email' => 'invalid'], 'email'];
        yield 'numeric string' => [['custom_fields' => [['id' => 'n', 'label' => 'N', 'type' => 'number', 'value' => '0']]], 'custom_fields'];
    }

    #[DataProvider('invalidData')]
    public function test_invalid_data_has_no_writes(array $changes, string $field): void
    {
        $before = $this->snapshot();
        $this->submit($changes)->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_invalid_credentials_and_uuid(): void
    {
        $before = $this->snapshot();
        foreach (['invalid', '', 'CONTACT-TOKEN'] as $token) {
            $this->submit(headers: ['X-Aurora-Token' => $token])->assertUnauthorized()->assertHeader('Content-Type', 'application/json');
        }
        foreach (['invalid', ''] as $key) {
            $this->submit(headers: ['Idempotency-Key' => $key])->assertUnprocessable();
        }
        $this->source->update(['is_active' => false]);
        $this->submit()->assertUnauthorized();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_idempotency_stores_original_response_without_repeating_notifications(): void
    {
        $key = (string) Str::uuid();
        $first = $this->submit(['custom_fields' => self::fields()], $key)->assertCreated()->json();
        $before = $this->snapshot();
        $this->submit(['custom_fields' => self::fields()], strtoupper($key))->assertCreated()->assertExactJson($first);
        $this->submit(['message' => 'Otra consulta'], $key)->assertConflict();
        $this->assertSame($before, $this->snapshot());
        $this->assertDatabaseCount('contact_messages', 1);
        $this->assertDatabaseCount('integration_request_receipts', 1);
        $this->submit(['custom_fields' => self::fields()])->assertCreated();
        $this->assertDatabaseCount('contact_messages', 2);
        $this->assertDatabaseCount('customers', 0);
    }

    public function test_transport_errors_and_body_size(): void
    {
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_AURORA_TOKEN' => 'contact-token', 'HTTP_IDEMPOTENCY_KEY' => (string) Str::uuid()];
        $this->call('POST', '/api/contact-messages', [], [], [], $headers, '{broken')->assertStatus(400)->assertHeader('Content-Type', 'application/json');
        $this->call('POST', '/api/contact-messages', [], [], [], [...$headers, 'CONTENT_TYPE' => 'text/plain'], '{}')->assertStatus(415);
        foreach (['[]', '{"custom_fields":{}}', '{"custom_fields":[[]]}'] as $body) {
            $this->call('POST', '/api/contact-messages', [], [], [], $headers, $body)->assertUnprocessable();
        }
        $body = json_encode($this->payload());
        $padded = $body.str_repeat(' ', ContactMessageProtocol::MAX_BODY_BYTES - strlen($body));
        $this->call('POST', '/api/contact-messages', [], [], [], $headers, $padded)->assertCreated();
        $this->call('POST', '/api/contact-messages', [], [], [], [...$headers, 'CONTENT_LENGTH' => 1], $padded.' ')->assertStatus(413);
        $this->assertDatabaseCount('contact_messages', 1);
        $this->assertDatabaseCount('customers', 0);
    }

    public function test_rate_limits_are_scoped_to_contacts(): void
    {
        for ($i = 0; $i < 60; $i++) {
            RateLimiter::hit('contact-messages:source:'.$this->source->id, 60);
        }
        $this->submit()->assertStatus(429)->assertHeader('Retry-After');
        RateLimiter::clear('contact-messages:source:'.$this->source->id);
        for ($i = 0; $i < 120; $i++) {
            RateLimiter::hit('contact-messages:ip:'.hash('sha256', '127.0.0.1'), 60);
        }
        $this->submit(headers: ['X-Aurora-Token' => 'invalid'])->assertStatus(429);
        $this->assertDatabaseCount('contact_messages', 0);
    }

    public static function roles(): iterable
    {
        yield 'admin' => ['admin', true];
        yield 'manager' => ['manager', true];
        yield 'operator' => ['operator', false];
    }

    #[DataProvider('roles')]
    public function test_received_contact_can_only_be_converted_by_authorized_human(string $role, bool $allowed): void
    {
        $key = (string) Str::uuid();
        $first = $this->submit(['custom_fields' => self::fields()], $key)->assertCreated()->json();
        $this->assertDatabaseCount('customers', 0);
        $actor = $this->createCrmUser($role);
        $service = Service::create(['name' => 'Consulta']);
        $this->source->services()->attach($service, ['is_active' => true, 'duration_minutes' => 30]);
        $converter = app(ContactMessageConverter::class);
        $contact = ContactMessage::sole();
        if (! $allowed) {
            $before = $this->snapshot();
            try {
                $converter->convert($contact, ['service_id' => $service->id], $actor);
                $this->fail('Expected authorization denial');
            } catch (AuthorizationException) {
                $this->assertSame($before, $this->snapshot());
            }

            return;
        }
        $lead = $converter->convert($contact, ['service_id' => $service->id], $actor);
        $this->assertSame($lead->id, $contact->fresh()->interaction_id);
        $this->assertSame($contact->first_name, $lead->submitted_first_name);
        $this->assertSame($contact->email, $lead->submitted_email);
        $this->assertJsonDataSame($contact->custom_fields, $lead->custom_fields);
        $this->assertDatabaseCount('customers', 1);
        $this->assertDatabaseCount('contact_message_events', 1);
        $before = $this->snapshot();
        $this->submit(['custom_fields' => self::fields()], $key)->assertCreated()->assertExactJson($first);
        $this->assertSame($before, $this->snapshot());
        $this->assertDatabaseCount('bookings', 0);
    }

    public function test_receipt_operations_are_independent_from_d2(): void
    {
        $key = (string) Str::uuid();
        $this->submit(key: $key)->assertCreated();
        $service = Service::create(['name' => 'Consulta']);
        $this->source->services()->attach($service, ['is_active' => true]);
        $this->postJson('/api/booking-requests', ['first_name' => 'Reserva', 'email' => 'booking@example.test', 'service_id' => $service->id, 'booking_mode' => 'request_only'], [
            'X-Aurora-Token' => 'contact-token', 'Idempotency-Key' => $key,
        ])->assertCreated();
        $this->assertDatabaseCount('integration_request_receipts', 2);
        $this->assertDatabaseCount('contact_messages', 1);
        $this->assertDatabaseCount('interactions', 1);
        $this->assertDatabaseCount('bookings', 0);
    }

    public function test_persistence_failure_is_atomic_and_sanitized(): void
    {
        ContactMessage::created(function (): void {
            throw new \RuntimeException('SQL private-message contact-token');
        });
        $before = $this->snapshot();
        $this->submit()->assertStatus(500)->assertExactJson(['message' => 'No se pudo procesar la solicitud.']);
        $this->assertSame($before, $this->snapshot());
    }
}
