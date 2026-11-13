<?php

namespace Tests\Feature;

use App\Filament\Resources\Bookings\Pages\CreateBooking;
use App\Models\Booking;
use App\Models\ContactMessage;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Service;
use App\Models\Source;
use App\Services\BookingScheduler;
use App\Services\PublicReferenceGenerator;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\CreatesCrmUsers;
use Tests\Concerns\RebuildsMySqlDatabase;
use Tests\TestCase;

class PublicReferencesTest extends TestCase
{
    use CreatesCrmUsers;
    use RebuildsMySqlDatabase;

    private function contact(array $extra = []): ContactMessage
    {
        return ContactMessage::create(array_replace([
            'first_name' => 'Test', 'email' => 'test@example.test', 'message' => 'Hello', 'status' => 'nuevo',
        ], $extra));
    }

    private function context(): array
    {
        $source = Source::create(['name' => 'Web', 'slug' => (string) Str::uuid(), 'api_token' => (string) Str::uuid(), 'is_active' => true]);
        $service = Service::create(['name' => 'Test']);
        $source->services()->attach($service, ['is_active' => true, 'duration_minutes' => 30]);
        $customer = Customer::create(['first_name' => 'Test', 'email' => Str::uuid().'@example.test']);

        return ['source_id' => $source->id, 'service_id' => $service->id, 'customer_id' => $customer->id];
    }

    private function suffixes(array $values): PublicReferenceGenerator
    {
        $generator = new class($values) extends PublicReferenceGenerator
        {
            public function __construct(private array $values) {}

            protected function suffix(): string
            {
                return array_shift($this->values) ?? throw new \RuntimeException('Unexpected extra candidate.');
            }
        };
        $this->app->instance(PublicReferenceGenerator::class, $generator);

        return $generator;
    }

    public function test_each_eligible_model_and_quiet_creation_have_distinct_formatted_references(): void
    {
        $context = $this->context();
        $contact = $this->contact();
        $request = Interaction::create([...$context, 'origin_type' => 'booking', 'status' => 'nuevo']);
        $booking = Booking::create([...$context, 'booking_mode' => 'request_only', 'status' => 'pendiente']);
        foreach ([[$contact, 'CON'], [$request, 'SOL'], [$booking, 'RES']] as [$entity, $prefix]) {
            $this->assertMatchesRegularExpression('/\A'.$prefix.'-[0123456789ABCDEFGHJKMNPQRSTVWXYZ]{10}\z/', $entity->public_reference);
        }
        Interaction::create([...$context, 'origin_type' => 'contact', 'status' => 'nuevo']);
        $quiet = ContactMessage::withoutEvents(fn () => $this->contact());
        $this->assertNotSame($contact->public_reference, $quiet->public_reference);
        $this->assertDatabaseCount('public_references', 4);
        $this->assertCount(4, DB::table('public_references')->pluck('public_reference')->unique());
    }

    public function test_forced_code_collision_retries_without_duplicate_entity(): void
    {
        $this->suffixes(['AAAAAAAAAA', 'AAAAAAAAAA', 'BBBBBBBBBB']);
        $this->assertSame('CON-AAAAAAAAAA', $this->contact()->public_reference);
        $this->assertSame('CON-BBBBBBBBBB', $this->contact()->public_reference);
        $this->assertDatabaseCount('contact_messages', 2);
        $this->assertDatabaseCount('public_references', 2);
    }

    public function test_exhaustion_rolls_back_entity_and_model_identity(): void
    {
        $this->suffixes(array_fill(0, 6, 'AAAAAAAAAA'));
        $this->contact();
        $contact = new ContactMessage(['first_name' => 'Retry', 'email' => 'retry@example.test', 'message' => 'Hello']);
        try {
            $contact->save();
            $this->fail('Expected bounded collision failure.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Reference collision retry limit reached.', $error->getMessage());
        }
        $this->assertFalse($contact->exists);
        $this->assertNull($contact->id);
        $this->assertDatabaseCount('contact_messages', 1);
        $this->assertDatabaseCount('public_references', 1);
    }

    public function test_outer_transaction_rollback_removes_entity_and_reference(): void
    {
        try {
            DB::transaction(function () {
                $this->contact();
                throw new \RuntimeException('Rollback');
            });
        } catch (\RuntimeException $error) {
            $this->assertSame('Rollback', $error->getMessage());
        }
        $this->assertDatabaseCount('contact_messages', 0);
        $this->assertDatabaseCount('public_references', 0);
    }

    public function test_references_survive_status_changes_deletion_and_reject_reused_ids(): void
    {
        $contact = $this->contact();
        $id = $contact->id;
        $code = $contact->public_reference;
        $contact->update(['status' => 'respondido']);
        $this->assertSame($code, $contact->fresh()->public_reference);
        $contact->delete();
        $this->assertDatabaseHas('public_references', ['entity_id' => $id, 'public_reference' => $code]);
        $replacement = new ContactMessage(['first_name' => 'Other', 'email' => 'other@example.test', 'message' => 'Hello']);
        $replacement->id = $id;
        try {
            $replacement->save();
            $this->fail('Deleted entity identities must remain reserved.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('permanently reserved', $error->getMessage());
        }
        $this->assertDatabaseCount('contact_messages', 0);
        $this->assertDatabaseCount('public_references', 1);
    }

    public function test_database_rejects_reference_mutation_deletion_and_prefix_reassignment(): void
    {
        $contact = $this->contact();
        foreach ([
            fn () => DB::table('public_references')->update(['public_reference' => 'CON-BBBBBBBBBB']),
            fn () => DB::table('public_references')->delete(),
            fn () => DB::table('public_reference_prefixes')->where('prefix', 'CON')->update(['entity_kind' => 'booking']),
            fn () => DB::table('public_reference_prefixes')->where('prefix', 'CON')->delete(),
        ] as $mutation) {
            try {
                $mutation();
                $this->fail('Expected immutable database record.');
            } catch (QueryException $error) {
                $this->assertStringContainsString('immutable', $error->getMessage());
            }
        }
        $this->assertSame($contact->public_reference, $contact->fresh()->public_reference);
    }

    public function test_prefix_change_only_affects_future_references_and_keeps_old_namespace(): void
    {
        $first = $this->contact();
        DB::table('public_reference_prefixes')->insert(['prefix' => 'WEB', 'entity_kind' => 'contact', 'created_at' => now()]);
        DB::table('public_reference_settings')->where('entity_kind', 'contact')->update(['current_prefix' => 'WEB']);
        $second = $this->contact();
        $this->assertStringStartsWith('CON-', $first->fresh()->public_reference);
        $this->assertStringStartsWith('WEB-', $second->public_reference);
        $this->assertDatabaseHas('public_reference_prefixes', ['prefix' => 'CON', 'entity_kind' => 'contact']);
        $this->expectException(QueryException::class);
        DB::table('public_reference_settings')->where('entity_kind', 'booking')->update(['current_prefix' => 'CON']);
    }

    public function test_contact_and_booking_request_api_v1_replay_keep_exact_original_responses(): void
    {
        $context = $this->context();
        $source = Source::findOrFail($context['source_id']);
        foreach (['contact-messages', 'booking-requests'] as $endpoint) {
            $headers = ['X-Aurora-Token' => $source->api_token, 'Idempotency-Key' => (string) Str::uuid()];
            $payload = ['first_name' => 'Visitor', 'email' => 'visitor@example.test', 'message' => 'Hello'];
            if ($endpoint === 'booking-requests') {
                $payload += ['service_id' => $context['service_id'], 'booking_mode' => 'request_only'];
            }
            $response = $this->postJson('/api/'.$endpoint, $payload, $headers)->assertCreated();
            if ($endpoint === 'contact-messages') {
                $entity = ContactMessage::sole();
                $response->assertExactJson(['message' => 'Mensaje de contacto recibido correctamente', 'contact_message_id' => $entity->id]);
            } else {
                $entity = Interaction::sole();
                $response->assertExactJson(['message' => 'Solicitud recibida', 'data' => ['interaction_id' => $entity->id, 'status' => 'nuevo', 'booking_mode' => 'request_only']]);
            }
            $reference = $entity->public_reference;
            $receipt = DB::table('integration_request_receipts')->where('idempotency_key', $headers['Idempotency-Key'])->first()->response;
            $entity->update(['status' => $endpoint === 'contact-messages' ? 'respondido' : 'contactado']);
            $this->postJson('/api/'.$endpoint, $payload, $headers)->assertCreated()->assertExactJson($response->json());
            $this->assertSame($receipt, DB::table('integration_request_receipts')->where('idempotency_key', $headers['Idempotency-Key'])->first()->response);
            $this->assertSame($reference, $entity->fresh()->public_reference);
        }
        $this->assertDatabaseCount('bookings', 0);
        $this->assertDatabaseCount('public_references', 2);
    }

    public function test_request_to_booking_preserves_both_independent_references(): void
    {
        $context = $this->context();
        $request = Interaction::create([...$context, 'origin_type' => 'booking', 'status' => 'nuevo', 'booking_mode' => 'request_only']);
        $code = $request->public_reference;
        $booking = app(BookingScheduler::class)->createFromInteraction($request, ['booking_mode' => 'request_only', 'status' => 'pendiente'], $this->createCrmUser('admin'));
        $this->assertSame($code, $request->fresh()->public_reference);
        $this->assertStringStartsWith('RES-', $booking->public_reference);
        $this->assertSame($request->id, $booking->interaction_id);
        $this->assertNotSame($code, $booking->public_reference);
        $this->assertSame('pendiente', $booking->status);
    }

    public function test_old_records_and_receipts_are_not_backfilled_on_read_or_update(): void
    {
        $id = DB::table('contact_messages')->insertGetId(['first_name' => 'Old', 'email' => 'old@example.test', 'message' => 'Old', 'status' => 'nuevo']);
        $contact = ContactMessage::findOrFail($id);
        $this->assertNull($contact->public_reference);
        $contact->update(['status' => 'respondido']);
        $this->assertNull($contact->fresh()->public_reference);
        $this->assertDatabaseCount('public_references', 0);
    }

    public function test_concurrent_creations_use_independent_connections_and_resolve_a_shared_candidate(): void
    {
        $directory = sys_get_temp_dir().'/aurora-reference-'.bin2hex(random_bytes(8));
        mkdir($directory);
        $processes = [];
        $statuses = [];
        $startedAt = microtime(true);
        $diagnostics = static function () use ($directory, &$statuses, $startedAt): string {
            $details = [sprintf('Elapsed: %.3fs; PHP: %s; artifacts: %s', microtime(true) - $startedAt, PHP_BINARY, $directory)];
            foreach ([0, 1] as $index) {
                $status = $statuses[$index] ?? [];
                $details[] = sprintf('Worker %d: PID=%s running=%s exitcode=%s ready=%s', $index,
                    $status['pid'] ?? 'unknown', isset($status['running']) ? ($status['running'] ? 'yes' : 'no') : 'unknown',
                    $status['exitcode'] ?? 'unknown', is_file($directory.'/ready-'.$index) ? 'yes' : 'no');
                foreach (['err' => 'stderr', 'out' => 'stdout'] as $prefix => $label) {
                    $path = $directory.'/'.$prefix.'-'.$index;
                    $details[] = $label.': '.(is_file($path) ? (file_get_contents($path) ?: '(empty)') : '(unavailable)');
                }
            }

            return implode(PHP_EOL, $details);
        };
        try {
            foreach ([0, 1] as $index) {
                $processes[$index] = proc_open([PHP_BINARY, base_path('tests/Support/public-reference-worker.php'), $directory, (string) $index], [
                    0 => ['pipe', 'r'], 1 => ['file', $directory.'/out-'.$index, 'w'], 2 => ['file', $directory.'/err-'.$index, 'w'],
                ], $pipes, base_path());
                $this->assertIsResource($processes[$index]);
                fclose($pipes[0]);
            }
            $startupDeadline = $startedAt + 50;
            while (true) {
                foreach ($processes as $index => $process) {
                    $statuses[$index] = proc_get_status($process);
                    if (! $statuses[$index]['running']) {
                        $this->fail('Worker '.$index.' exited before the reference barrier was released.'.PHP_EOL.$diagnostics());
                    }
                }
                if (is_file($directory.'/ready-0') && is_file($directory.'/ready-1')) {
                    break;
                }
                if (microtime(true) > $startupDeadline) {
                    $this->fail('Workers did not reach the reference barrier within 50s.'.PHP_EOL.$diagnostics());
                }
                usleep(10000);
            }
            touch($directory.'/go');
            // Match the worker's existing 30s barrier wait, independently of startup.
            $executionDeadline = microtime(true) + 30;
            do {
                $running = false;
                foreach ($processes as $index => $process) {
                    // Preserve the exit code from the first observed termination.
                    if ($statuses[$index]['running']) {
                        $statuses[$index] = proc_get_status($process);
                    }
                    if (! $statuses[$index]['running'] && $statuses[$index]['exitcode'] !== 0) {
                        $this->fail('Worker '.$index.' failed during reference creation.'.PHP_EOL.$diagnostics());
                    }
                    $running = $running || $statuses[$index]['running'];
                }
                if ($running && microtime(true) > $executionDeadline) {
                    $this->fail('Concurrent reference creation timed out after 30s.'.PHP_EOL.$diagnostics());
                }
                if ($running) {
                    usleep(10000);
                }
            } while ($running);
            $results = [];
            foreach ([0, 1] as $index) {
                $this->assertFileExists($directory.'/result-'.$index, $diagnostics());
                $results[] = json_decode(file_get_contents($directory.'/result-'.$index), true, flags: JSON_THROW_ON_ERROR);
            }
            $this->assertNotSame($results[0]['connection'], $results[1]['connection']);
            $this->assertNotSame($results[0]['id'], $results[1]['id']);
            $this->assertNotSame($results[0]['reference'], $results[1]['reference']);
            $this->assertContains('CON-0000000000', array_column($results, 'reference'));
            $this->assertDatabaseCount('contact_messages', 2);
            $this->assertDatabaseCount('public_references', 2);
        } finally {
            foreach ($processes as $process) {
                if (is_resource($process)) {
                    if (proc_get_status($process)['running']) {
                        proc_terminate($process);
                    }
                    proc_close($process);
                }
            }
        }
    }

    public function test_unique_entity_constraint_and_non_collision_errors_are_not_retried(): void
    {
        $contact = $this->contact();
        try {
            DB::table('public_references')->insert(['entity_kind' => 'contact', 'entity_id' => $contact->id,
                'prefix' => 'CON', 'public_reference' => 'CON-1111111111', 'created_at' => now()]);
            $this->fail('An entity cannot receive two references.');
        } catch (UniqueConstraintViolationException $error) {
            $this->assertStringContainsString('public_reference_entity_unique', $error->getMessage());
        }
        DB::table('public_reference_settings')->where('entity_kind', 'contact')->delete();
        try {
            $this->contact();
            $this->fail('Missing settings must fail closed.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Reference prefix is unavailable.', $error->getMessage());
        }
        $this->assertDatabaseCount('contact_messages', 1);
        $this->assertDatabaseCount('public_references', 1);
    }

    public function test_manual_and_legacy_scheduler_creation_receive_references(): void
    {
        $context = $this->context();
        $scheduler = app(BookingScheduler::class);
        $manual = $scheduler->createManual([...$context, 'booking_mode' => 'request_only', 'status' => 'pendiente'], $this->createCrmUser('admin'));
        $legacy = $scheduler->createRequest(Source::findOrFail($context['source_id']), Service::findOrFail($context['service_id']), [
            'first_name' => 'Legacy', 'email' => 'legacy@example.test', 'booking_mode' => 'request_only',
        ]);
        $this->assertStringStartsWith('RES-', $manual->public_reference);
        $this->assertStringStartsWith('RES-', $legacy->public_reference);
        $this->assertNotSame($manual->public_reference, $legacy->public_reference);
    }

    public function test_historical_v1_receipt_is_replayed_without_backfill(): void
    {
        $context = $this->context();
        $source = Source::findOrFail($context['source_id']);
        $id = DB::table('contact_messages')->insertGetId(['first_name' => 'Old', 'email' => 'old@example.test', 'message' => 'Old', 'status' => 'nuevo']);
        $payload = ['first_name' => 'Old', 'email' => 'old@example.test', 'message' => 'Old'];
        $canonical = $payload + ['last_name' => null, 'phone' => null, 'custom_fields' => null];
        ksort($canonical);
        $key = (string) Str::uuid();
        $response = ['message' => 'Historical receipt', 'contact_message_id' => $id];
        DB::table('integration_request_receipts')->insert([
            'source_id' => $source->id, 'operation' => 'contact-message', 'idempotency_key' => $key,
            'request_hash' => hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)),
            'contact_message_id' => $id, 'response' => json_encode($response), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $original = DB::table('integration_request_receipts')->sole()->response;
        $this->postJson('/api/contact-messages', $payload, ['X-Aurora-Token' => $source->api_token, 'Idempotency-Key' => $key])
            ->assertCreated()->assertExactJson($response);
        $this->assertSame($original, DB::table('integration_request_receipts')->sole()->response);
        $this->assertNull(ContactMessage::findOrFail($id)->public_reference);
        $this->assertDatabaseCount('public_references', 0);
    }

    public function test_reference_failure_rolls_back_api_records_customers_and_receipts(): void
    {
        $context = $this->context();
        $source = Source::findOrFail($context['source_id']);
        $this->suffixes([]);
        foreach (['contact-messages', 'booking-requests'] as $endpoint) {
            $payload = ['first_name' => 'Failure', 'email' => 'failure@example.test', 'message' => 'Hello'];
            if ($endpoint === 'booking-requests') {
                $payload += ['service_id' => $context['service_id'], 'booking_mode' => 'request_only'];
            }
            $this->postJson('/api/'.$endpoint, $payload, ['X-Aurora-Token' => $source->api_token, 'Idempotency-Key' => (string) Str::uuid()])->assertStatus(500);
        }
        foreach (['contact_messages', 'interactions', 'bookings', 'public_references', 'integration_request_receipts'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertDatabaseCount('customers', 1);
    }

    public function test_filament_manual_creation_persists_a_reference(): void
    {
        $context = $this->context();
        $this->actingAs($this->createCrmUser('admin'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(CreateBooking::class)
            ->fillForm([...$context, 'booking_date' => now()->addDays(5)->toDateString(),
                'start_time' => '10:00', 'duration_minutes' => 30, 'status' => 'pendiente'])
            ->call('create')->assertHasNoFormErrors();
        $this->assertStringStartsWith('RES-', Booking::sole()->public_reference);
        $this->assertDatabaseCount('public_references', 1);
    }

    public function test_bulk_identity_and_request_origin_changes_are_rejected(): void
    {
        $context = $this->context();
        $request = Interaction::create([...$context, 'origin_type' => 'booking', 'status' => 'nuevo']);
        foreach ([['id' => $request->id + 100], ['origin_type' => 'contact']] as $change) {
            try {
                DB::table('interactions')->where('id', $request->id)->update($change);
                $this->fail('Identity changes must fail.');
            } catch (QueryException $error) {
                $this->assertStringContainsString('immutable', $error->getMessage());
            }
        }
        $this->assertStringStartsWith('SOL-', $request->fresh()->public_reference);
    }

    public function test_deadlock_retry_reinserts_and_preserves_original_validation_state(): void
    {
        $context = $this->context();
        $seen = [];
        Interaction::saving(function (Interaction $entity) use (&$seen): void {
            $seen[] = array_keys($entity->getDirty());
        });
        $this->app->instance(PublicReferenceGenerator::class, new class extends PublicReferenceGenerator
        {
            private bool $first = true;

            protected function suffix(): string
            {
                if ($this->first) {
                    $this->first = false;
                    throw new \PDOException('Deadlock found when trying to get lock; try restarting transaction', 1213);
                }

                return 'AAAAAAAAAA';
            }
        });
        $request = Interaction::create([...$context, 'origin_type' => 'booking', 'status' => 'nuevo', 'submitted_email' => 'original@example.test']);
        $this->assertCount(2, $seen);
        foreach ($seen as $dirty) {
            $this->assertContains('submitted_email', $dirty);
        }
        $this->assertSame('SOL-AAAAAAAAAA', $request->public_reference);
        $this->assertDatabaseCount('interactions', 1);
        $this->assertDatabaseCount('public_references', 1);
        $this->assertDatabaseHas('public_references', ['entity_kind' => 'booking_request', 'entity_id' => $request->id]);
    }

    public function test_original_model_validation_is_not_bypassed_by_creation_transaction(): void
    {
        $context = $this->context();
        try {
            Interaction::create([...$context, 'origin_type' => 'booking', 'submitted_email' => 'invalid-address']);
            $this->fail('Original identity validation must still run.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('submitted_email', $error->errors());
        }
        $this->assertDatabaseCount('interactions', 0);
        $this->assertDatabaseCount('public_references', 0);
    }

    public function test_post_commit_failure_preserves_identity_and_resaving_does_not_duplicate(): void
    {
        $failure = new \RuntimeException('Controlled post-commit failure');
        $callbackCount = 0;
        ContactMessage::saved(function () use ($failure, &$callbackCount): void {
            if ($callbackCount++ === 0) {
                DB::afterCommit(fn () => throw $failure);
            }
        });
        $contact = new ContactMessage(['first_name' => 'Post commit', 'email' => 'postcommit@example.test', 'message' => 'Original', 'status' => 'nuevo']);
        try {
            $contact->save();
            $this->fail('The post-commit exception must still propagate.');
        } catch (\RuntimeException $error) {
            $this->assertSame($failure, $error);
        }
        $this->assertSame(0, DB::transactionLevel());
        $this->assertTrue($contact->exists);
        $this->assertTrue($contact->wasRecentlyCreated);
        $id = $contact->getKey();
        $this->assertNotNull($id);
        $this->assertSame($id, ContactMessage::sole()->getKey());
        $this->assertSame($contact->getAttributes(), $contact->getRawOriginal());
        $this->assertFalse($contact->isDirty());
        $reference = $contact->public_reference;
        $this->assertStringStartsWith('CON-', $reference);
        $this->assertDatabaseHas('public_references', ['entity_kind' => 'contact', 'entity_id' => $id, 'public_reference' => $reference]);
        $contact->message = 'Edited after callback failure';
        $this->assertTrue($contact->save());
        $this->assertSame($id, $contact->getKey());
        $this->assertSame('Edited after callback failure', $contact->fresh()->message);
        $this->assertSame($reference, $contact->fresh()->public_reference);
        $this->assertDatabaseCount('contact_messages', 1);
        $this->assertDatabaseCount('public_references', 1);
    }

    public function test_real_rollback_restores_model_identity_after_generation_failure(): void
    {
        // The same exception class/message as the post-commit case, before commit.
        $this->app->instance(PublicReferenceGenerator::class, new class extends PublicReferenceGenerator
        {
            protected function suffix(): string
            {
                throw new \RuntimeException('Controlled post-commit failure');
            }
        });
        $contact = new ContactMessage(['first_name' => 'Rollback', 'email' => 'rollback@example.test', 'message' => 'Original']);
        $attributes = $contact->getAttributes();
        $original = $contact->getRawOriginal();
        try {
            $contact->save();
            $this->fail('Expected generation failure.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Controlled post-commit failure', $error->getMessage());
        }
        $this->assertFalse($contact->exists);
        $this->assertFalse($contact->wasRecentlyCreated);
        $this->assertNull($contact->getKey());
        $this->assertSame($attributes, $contact->getAttributes());
        $this->assertSame($original, $contact->getRawOriginal());
        $this->assertTrue($contact->isDirty('email'));
        $this->assertSame(0, DB::transactionLevel());
        $this->assertDatabaseCount('contact_messages', 0);
        $this->assertDatabaseCount('public_references', 0);
        $this->app->instance(PublicReferenceGenerator::class, new PublicReferenceGenerator);
        $this->assertTrue($contact->save());
        $this->assertTrue($contact->exists);
        $this->assertStringStartsWith('CON-', $contact->public_reference);
        $this->assertDatabaseCount('contact_messages', 1);
        $this->assertDatabaseCount('public_references', 1);
    }

    public function test_nested_generation_failure_restores_model_after_savepoint_rollback(): void
    {
        $this->suffixes([]);
        $contact = new ContactMessage(['first_name' => 'Nested', 'email' => 'nested@example.test', 'message' => 'Original']);
        DB::beginTransaction();
        try {
            try {
                $contact->save();
                $this->fail('Expected nested generation failure.');
            } catch (\RuntimeException $error) {
                $this->assertSame('Unexpected extra candidate.', $error->getMessage());
            }
            $this->assertSame(1, DB::transactionLevel());
            $this->assertFalse($contact->exists);
            $this->assertNull($contact->getKey());
            $this->assertDatabaseCount('contact_messages', 0);
            $this->assertDatabaseCount('public_references', 0);
        } finally {
            DB::rollBack();
        }
    }
}
