<?php

namespace Tests\Feature;

use App\Models\ContactMessage;
use App\Models\User;
use App\Services\PublicReferenceSettingsService;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Concerns\CreatesCrmUsers;
use Tests\Concerns\RebuildsMySqlDatabase;
use Tests\TestCase;

class PublicReferenceSettingsConcurrencyTest extends TestCase
{
    use CreatesCrmUsers;
    use RebuildsMySqlDatabase;

    private const DEFAULTS = ['contact' => 'CON', 'booking_request' => 'SOL', 'booking' => 'RES'];

    public function test_competing_categories_and_issuance_serialize_on_settings_locks(): void
    {
        $admin = $this->createCrmUser('admin');
        $results = $this->race($admin, [
            ['action' => 'configure', 'prefixes' => [...self::DEFAULTS, 'contact' => 'SHARED']],
            ['action' => 'configure', 'prefixes' => [...self::DEFAULTS, 'booking_request' => 'SHARED']],
        ]);
        $statuses = array_column($results, 'status');
        sort($statuses);
        $this->assertSame(['rejected', 'saved'], $statuses);
        $this->assertNotSame($results[0]['connection'], $results[1]['connection']);
        $winner = $results[0]['status'] === 'saved' ? 'contact' : 'booking_request';
        $this->assertDatabaseHas('public_reference_prefixes', ['prefix' => 'SHARED', 'entity_kind' => $winner]);
        $this->assertSame([...self::DEFAULTS, $winner => 'SHARED'], array_replace(self::DEFAULTS,
            app(PublicReferenceSettingsService::class)->current($admin)));
        $this->assertDatabaseCount('public_reference_prefixes', 4);

        app(PublicReferenceSettingsService::class)->update($admin, self::DEFAULTS);
        $old = ContactMessage::create(['first_name' => 'Original', 'email' => 'old@example.test', 'message' => 'Hola']);
        $reference = $old->public_reference;
        $issuedBefore = DB::table('public_references')->where('entity_id', $old->id)->first();
        $results = $this->race($admin, [
            ['action' => 'configure', 'prefixes' => [...self::DEFAULTS, 'contact' => 'WEB']],
            ['action' => 'issue'],
        ]);
        $this->assertSame('saved', $results[0]['status']);
        $this->assertSame('issued', $results[1]['status']);
        $this->assertNotSame($results[0]['connection'], $results[1]['connection']);
        $this->assertMatchesRegularExpression('/\A(?:CON|WEB)-[0-9A-HJKMNP-TV-Z]{10}\z/', $results[1]['reference']);
        $this->assertDatabaseHas('public_references', [
            'entity_kind' => 'contact', 'entity_id' => $results[1]['id'],
            'public_reference' => $results[1]['reference'], 'prefix' => explode('-', $results[1]['reference'])[0],
        ]);
        $this->assertEquals($issuedBefore, DB::table('public_references')->where('entity_id', $old->id)->first());
        $this->assertSame($reference, $old->fresh()->public_reference);
        $new = ContactMessage::create(['first_name' => 'After', 'email' => 'after@example.test', 'message' => 'Hola']);
        $this->assertStringStartsWith('WEB-', $new->public_reference);
        $this->assertDatabaseCount('public_references', 3);
    }

    private function race(User $actor, array $inputs): array
    {
        $directory = sys_get_temp_dir().'/aurora-prefix-race-'.bin2hex(random_bytes(8));
        mkdir($directory);
        $processes = [];
        $diagnostics = static function () use (&$processes, $directory): string {
            $output = 'Artifacts: '.$directory;
            foreach ($processes as $index => $process) {
                $output .= PHP_EOL.'Worker '.$index.' exit='.var_export($process->getExitCode(), true)
                    .PHP_EOL.$process->getErrorOutput().PHP_EOL.$process->getOutput();
            }

            return $output;
        };
        DB::beginTransaction();
        try {
            // Hold the same locks as the service, so both workers must actually wait for them.
            DB::table('public_reference_settings')->orderBy('entity_kind')->lockForUpdate()->get();
            foreach ($inputs as $index => $input) {
                file_put_contents($directory.'/input-'.$index, json_encode([...$input, 'actor' => $actor->id], JSON_THROW_ON_ERROR));
                $processes[$index] = new Process([PHP_BINARY, base_path('tests/Support/public-reference-settings-worker.php'), $directory, (string) $index], base_path());
                $processes[$index]->start();
            }
            $startupDeadline = microtime(true) + 50;
            while (! is_file($directory.'/ready-0') || ! is_file($directory.'/ready-1')) {
                foreach ($processes as $process) {
                    if (! $process->isRunning()) {
                        $this->fail('Worker exited before startup barrier.'.$diagnostics());
                    }
                }
                if (microtime(true) > $startupDeadline) {
                    $this->fail('Worker startup timed out.'.$diagnostics());
                }
                usleep(10000);
            }
            touch($directory.'/go');
            $executionDeadline = microtime(true) + 30;
            while (! is_file($directory.'/attempt-0') || ! is_file($directory.'/attempt-1')) {
                foreach ($processes as $process) {
                    if (! $process->isRunning()) {
                        $this->fail('Worker exited before requesting settings locks.'.$diagnostics());
                    }
                }
                if (microtime(true) > $executionDeadline) {
                    $this->fail('Workers did not request settings locks.'.$diagnostics());
                }
                usleep(10000);
            }
            $this->assertFileDoesNotExist($directory.'/result-0');
            $this->assertFileDoesNotExist($directory.'/result-1');
            DB::rollBack(); // Release only the test's lock-holding transaction, without writes.
            do {
                $running = false;
                foreach ($processes as $process) {
                    $running = $process->isRunning() || $running;
                }
                if ($running && microtime(true) > $executionDeadline) {
                    $this->fail('Workers timed out after releasing locks.'.$diagnostics());
                }
                if ($running) {
                    usleep(10000);
                }
            } while ($running);
            $results = [];
            foreach ($processes as $index => $process) {
                $this->assertSame(0, $process->getExitCode(), $diagnostics());
                $this->assertFileExists($directory.'/result-'.$index, $diagnostics());
                $results[] = json_decode(file_get_contents($directory.'/result-'.$index), true, flags: JSON_THROW_ON_ERROR);
            }

            return $results;
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(0);
                }
            }
        }
    }
}
