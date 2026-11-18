<?php

namespace Tests\Feature\Api;

use App\Models\ContactMessage;
use App\Models\Interaction;
use App\Models\Service;
use App\Models\Source;
use App\Services\PublicReferenceGenerator;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PublicReferenceResponseVersionTest extends TestCase
{
    use DatabaseTransactions;

    private Source $source;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->source = Source::create(['name' => 'Web', 'slug' => (string) Str::uuid(), 'api_token' => (string) Str::uuid(), 'is_active' => true]);
        $this->service = Service::create(['name' => 'Consulta']);
        $this->source->services()->attach($this->service, ['is_active' => true, 'duration_minutes' => 30]);
    }

    private function payload(string $endpoint, string $mode = 'request_only'): array
    {
        $data = ['first_name' => 'Ana', 'email' => 'ana@example.test', 'message' => 'Consulta'];
        if ($endpoint === 'booking-requests') {
            $data += ['service_id' => $this->service->id, 'booking_mode' => $mode];
            if ($mode !== 'request_only') {
                $data['requested_date'] = now('Europe/Madrid')->addDays(5)->toDateString();
            }
            if ($mode === 'time_slots') {
                $data['requested_time'] = '10:00';
            }
        }

        return $data;
    }

    private function submit(string $endpoint, array $payload, string $key, ?string $version)
    {
        $headers = ['X-Aurora-Token' => $this->source->api_token, 'Idempotency-Key' => $key];
        if ($version !== null) {
            $headers['X-Aurora-Response-Version'] = $version;
        }

        return $this->postJson('/api/'.$endpoint, $payload, $headers);
    }

    private function originalHash(string $endpoint, array $payload): string
    {
        $defaults = $endpoint === 'contact-messages'
            ? ['last_name', 'phone', 'custom_fields']
            : ['last_name', 'phone', 'requested_date', 'requested_time', 'message', 'custom_fields'];
        foreach ($defaults as $field) {
            $payload[$field] ??= null;
        }
        ksort($payload);

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    public static function versions(): iterable
    {
        foreach (['contact-messages' => ['request_only'], 'booking-requests' => ['request_only', 'date_only', 'time_slots']] as $endpoint => $modes) {
            foreach ($modes as $mode) {
                foreach ([null, '1', '2'] as $version) {
                    yield $endpoint.'/'.$mode.'/'.($version ?? 'absent') => [$endpoint, $mode, $version];
                }
            }
        }
    }

    #[DataProvider('versions')]
    public function test_v1_is_unchanged_and_v2_uses_persisted_reference(string $endpoint, string $mode, ?string $version): void
    {
        $payload = $this->payload($endpoint, $mode);
        $response = $this->submit($endpoint, $payload, (string) Str::uuid(), $version)->assertCreated();
        $entity = $endpoint === 'contact-messages' ? ContactMessage::sole() : Interaction::sole();
        $expected = $endpoint === 'contact-messages'
            ? ['message' => 'Mensaje de contacto recibido correctamente', 'contact_message_id' => $entity->id]
            : ['message' => 'Solicitud recibida', 'data' => ['interaction_id' => $entity->id, 'status' => 'nuevo', 'booking_mode' => $mode]];
        if ($version === '2') {
            $expected['response_version'] = 2;
            if ($endpoint === 'contact-messages') {
                $expected['public_reference'] = $entity->public_reference;
            } else {
                $expected['data']['public_reference'] = $entity->public_reference;
            }
            $this->assertMatchesRegularExpression('/\A'.($endpoint === 'contact-messages' ? 'CON' : 'SOL').'\-[0123456789ABCDEFGHJKMNPQRSTVWXYZ]{10}\z/', $entity->public_reference);
        }
        $response->assertExactJson($expected);
        $receipt = DB::table('integration_request_receipts')->sole();
        $this->assertEquals($expected, json_decode($receipt->response, true));
        $this->assertSame($this->originalHash($endpoint, $payload), $receipt->request_hash);
        $this->assertDatabaseCount('public_references', 1);
        $this->assertDatabaseCount('bookings', 0);
    }

    public static function crossVersions(): iterable
    {
        foreach (['contact-messages', 'booking-requests'] as $endpoint) {
            foreach ([[null, '2'], ['1', '2'], ['2', '1'], ['2', null]] as [$first, $retry]) {
                yield $endpoint.'/'.($first ?? 'absent').'->'.($retry ?? 'absent') => [$endpoint, $first, $retry];
            }
        }
    }

    #[DataProvider('crossVersions')]
    public function test_retries_replay_original_receipt_even_after_prefix_change_and_entity_deletion(string $endpoint, ?string $firstVersion, ?string $retryVersion): void
    {
        $key = (string) Str::uuid();
        $payload = $this->payload($endpoint);
        $original = $this->submit($endpoint, $payload, $key, $firstVersion)->assertCreated()->json();
        $receipt = DB::table('integration_request_receipts')->sole();
        $kind = $endpoint === 'contact-messages' ? 'contact' : 'booking_request';
        DB::table('public_reference_prefixes')->insert(['prefix' => 'WEB', 'entity_kind' => $kind, 'created_at' => now()]);
        DB::table('public_reference_settings')->where('entity_kind', $kind)->update(['current_prefix' => 'WEB']);
        $entity = $endpoint === 'contact-messages' ? ContactMessage::sole() : Interaction::sole();
        $entity->delete();

        $this->submit($endpoint, $payload, $key, $retryVersion)->assertCreated()->assertExactJson($original);
        $this->assertEquals($receipt, DB::table('integration_request_receipts')->sole());
        $this->assertDatabaseCount($entity->getTable(), 0);
        $this->assertDatabaseCount('public_references', 1);
        $this->assertDatabaseCount('bookings', 0);
        $this->submit($endpoint, [...$payload, 'message' => 'Distinto'], $key, $retryVersion)->assertConflict();
        $this->assertEquals($receipt, DB::table('integration_request_receipts')->sole());
        $this->submit($endpoint, $payload, $key, '3')->assertUnprocessable()->assertJsonValidationErrors('response_version');
        $this->assertEquals($receipt, DB::table('integration_request_receipts')->sole());
    }

    public static function invalidVersions(): iterable
    {
        foreach (['contact-messages', 'booking-requests'] as $endpoint) {
            foreach (['', '0', '3', '01', '2.0', 'v2', '1,2'] as $version) {
                yield $endpoint.'/'.$version => [$endpoint, $version];
            }
        }
    }

    #[DataProvider('invalidVersions')]
    public function test_invalid_versions_do_not_create_entities_or_receipts(string $endpoint, string $version): void
    {
        $this->submit($endpoint, $this->payload($endpoint), (string) Str::uuid(), $version)
            ->assertUnprocessable()->assertJsonValidationErrors('response_version');
        foreach (['customers', 'contact_messages', 'interactions', 'bookings', 'public_references', 'integration_request_receipts'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    public static function endpoints(): iterable
    {
        yield 'contact' => ['contact-messages'];
        yield 'booking request' => ['booking-requests'];
    }

    #[DataProvider('endpoints')]
    public function test_historical_receipts_without_references_are_replayed_without_backfill(string $endpoint): void
    {
        $key = (string) Str::uuid();
        $payload = $this->payload($endpoint);
        $response = $endpoint === 'contact-messages'
            ? ['message' => 'Recibo histórico', 'contact_message_id' => 123]
            : ['message' => 'Recibo histórico', 'data' => ['interaction_id' => 123, 'status' => 'nuevo', 'booking_mode' => 'request_only']];
        DB::table('integration_request_receipts')->insert([
            'source_id' => $this->source->id, 'operation' => $endpoint === 'contact-messages' ? 'contact-message' : 'booking-request',
            'idempotency_key' => $key, 'request_hash' => $this->originalHash($endpoint, $payload),
            'response' => json_encode($response), 'created_at' => now()->subDays(10), 'updated_at' => now()->subDays(10),
        ]);
        $receipt = DB::table('integration_request_receipts')->sole();
        $this->submit($endpoint, $payload, $key, '2')->assertCreated()->assertExactJson($response);
        $this->assertEquals($receipt, DB::table('integration_request_receipts')->sole());
        foreach (['contact_messages', 'interactions', 'customers', 'public_references'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    #[DataProvider('endpoints')]
    public function test_response_version_is_not_an_accepted_payload_field(string $endpoint): void
    {
        $this->submit($endpoint, [...$this->payload($endpoint), 'response_version' => 2], (string) Str::uuid(), '2')
            ->assertUnprocessable()->assertJsonValidationErrors('response_version');
        $this->assertDatabaseCount('integration_request_receipts', 0);
    }

    #[DataProvider('endpoints')]
    public function test_reference_failure_does_not_leave_a_partial_v2_receipt(string $endpoint): void
    {
        $this->app->instance(PublicReferenceGenerator::class, new class extends PublicReferenceGenerator
        {
            protected function suffix(): string
            {
                throw new \RuntimeException('Controlled reference failure.');
            }
        });
        $this->submit($endpoint, $this->payload($endpoint), (string) Str::uuid(), '2')->assertStatus(500);
        foreach (['contact_messages', 'interactions', 'customers', 'public_references', 'integration_request_receipts'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }
}
