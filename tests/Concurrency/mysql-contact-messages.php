<?php

// Entry point: php tests/run-mysql.php --concurrency
use App\Models\ContactMessage;
use App\Models\Source;
use App\Models\User;
use App\Services\GoogleCalendarService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\MySqlIsolation;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
MySqlIsolation::verify($app);
$database = config('database.connections.mysql.database');
$worker = ($argv[1] ?? '') === 'worker';
$wait = function (string $file): void {
    $deadline = microtime(true) + 25;
    while (! is_file($file)) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('Worker barrier timed out.');
        }
        usleep(10000);
    }
};
if ($worker) {
    [$script, $mode, $directory, $index] = $argv;
    $input = json_decode(file_get_contents($directory.'/input.json'), true, flags: JSON_THROW_ON_ERROR);
    $calendar = Mockery::mock(GoogleCalendarService::class);
    $calendar->shouldNotReceive('createEventFromBooking');
    $calendar->shouldNotReceive('updateEventFromBooking');
    $calendar->shouldNotReceive('deleteEvent');
    $app->instance(GoogleCalendarService::class, $calendar);
    $connection = DB::selectOne('SELECT CONNECTION_ID() id')->id;
    $waits = [];
    DB::listen(function ($query) use (&$waits): void {
        if (str_contains($query->sql, 'integration_request_receipts') && str_starts_with($query->sql, 'insert')) {
            $waits[] = $query->time;
            usleep(300000);
        }
    });
    touch($directory.'/ready-'.$index);
    $wait($directory.'/go');
    $entry = $input['requests'][$index];
    $request = Request::create('/api/contact-messages', 'POST', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_AURORA_TOKEN' => $entry['token'], 'HTTP_IDEMPOTENCY_KEY' => $entry['key'],
    ], json_encode($entry['payload'], JSON_THROW_ON_ERROR));
    $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
    $response = $kernel->handle($request);
    file_put_contents($directory.'/result-'.$index.'.json', json_encode([
        'connection' => $connection, 'http' => $response->getStatusCode(), 'body' => json_decode($response->getContent(), true), 'receipt_wait_ms' => $waits,
    ], JSON_THROW_ON_ERROR));
    $kernel->terminate($request, $response);
    Mockery::close();
    exit;
}
Artisan::call('migrate', ['--database' => 'mysql', '--force' => true]);
User::factory()->create();
$root = sys_get_temp_dir().'/'.$database.'/concurrency';
mkdir($root);
$report = ['database' => $database, 'runs' => []];
$failures = 0;
foreach (['same_key', 'changed_content', 'distinct_keys'] as $scenario) {
    for ($round = 0; $round < 3; $round++) {
        $directory = $root.'/'.$scenario.'-'.$round;
        mkdir($directory);
        $source = Source::create(['name' => 'Test', 'slug' => $scenario.'-'.$round, 'api_token' => bin2hex(random_bytes(16)), 'is_active' => true]);
        $key = (string) Str::uuid();
        $requests = [];
        foreach ([0, 1] as $index) {
            $requests[] = ['token' => $source->api_token, 'key' => $scenario === 'distinct_keys' ? (string) Str::uuid() : $key,
                'payload' => ['first_name' => 'Test', 'email' => 'same@example.test',
                    'message' => $scenario === 'changed_content' ? 'Message '.$index : 'Same message']];
        }
        file_put_contents($directory.'/input.json', json_encode(compact('requests'), JSON_THROW_ON_ERROR));
        $processes = [];
        foreach ([0, 1] as $index) {
            $processes[] = proc_open([PHP_BINARY, __FILE__, 'worker', $directory, (string) $index], [
                0 => ['pipe', 'r'], 1 => ['file', $directory.'/stdout-'.$index, 'w'], 2 => ['file', $directory.'/stderr-'.$index, 'w'],
            ], $pipes);
            fclose($pipes[0]);
        }
        $wait($directory.'/ready-0');
        $wait($directory.'/ready-1');
        touch($directory.'/go');
        $exits = array_map(fn ($process) => proc_close($process), $processes);
        $results = [];
        foreach ([0, 1] as $index) {
            $file = $directory.'/result-'.$index.'.json';
            $results[] = is_file($file) ? json_decode(file_get_contents($file), true) : ['http' => 0];
        }
        $statuses = array_column($results, 'http');
        sort($statuses);
        $contacts = ContactMessage::where('source_id', $source->id)->count();
        $receipts = DB::table('integration_request_receipts')->where('source_id', $source->id)->where('operation', 'contact-message')->count();
        $expected = $scenario === 'distinct_keys' ? 2 : 1;
        $pass = $statuses === ($scenario === 'changed_content' ? [201, 409] : [201, 201])
            && $contacts === $expected && $receipts === $expected && $exits === [0, 0]
            && count(array_unique(array_column($results, 'connection'))) === 2
            && DB::table('customers')->count() === 0 && DB::table('interactions')->count() === 0 && DB::table('bookings')->count() === 0
            && DB::table('notifications')->count() === ContactMessage::count()
            && ContactMessage::where('source_id', $source->id)->where(fn ($q) => $q->whereNotNull('customer_id')->orWhereNotNull('interaction_id'))->count() === 0
            && ($scenario !== 'same_key' || $results[0]['body'] == $results[1]['body']);
        $entry = compact('scenario', 'round', 'pass', 'contacts', 'receipts', 'results');
        $report['runs'][] = $entry;
        echo json_encode($entry, JSON_UNESCAPED_UNICODE).PHP_EOL;
        $failures += $pass ? 0 : 1;
    }
}
$report['failures'] = $failures;
file_put_contents($root.'/report.json', json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo 'Concurrency report: '.$root.'/report.json'.PHP_EOL;
exit($failures ? 1 : 0);
