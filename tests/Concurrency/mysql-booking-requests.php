<?php

// php tests/Concurrency/mysql-booking-requests.php
// New random schema only. Never selects, migrates or cleans the real application database.
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Service;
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
$worker = ($argv[1] ?? '') === 'worker';
$database = $worker ? ($argv[2] ?? '') : 'aurora_requests_test_'.date('Ymd_His').'_'.bin2hex(random_bytes(3));
if (! preg_match('/^aurora_requests_test_[a-zA-Z0-9_]+$/D', $database)) {
    throw new RuntimeException('Unsafe test schema.');
}
$mysql = config('database.connections.mysql');
$mysql['url'] = null;
$mysql['database'] = $database;
config(['database.default' => 'mysql', 'database.connections.mysql' => $mysql,
    'app.env' => 'testing', 'app.debug' => false, 'cache.default' => 'array',
    'session.driver' => 'array', 'logging.default' => 'stderr']);
DB::purge('mysql');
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
    MySqlIsolation::verifyConcurrency($app, $database);
    [$script, $mode, $dbName, $directory, $index] = $argv;
    $input = json_decode(file_get_contents($directory.'/input.json'), true, flags: JSON_THROW_ON_ERROR);
    $calendar = Mockery::mock(GoogleCalendarService::class);
    $calendar->shouldNotReceive('createEventFromBooking');
    $calendar->shouldNotReceive('updateEventFromBooking');
    $calendar->shouldNotReceive('deleteEvent');
    $app->instance(GoogleCalendarService::class, $calendar);
    $connectionId = DB::selectOne('SELECT CONNECTION_ID() id')->id;
    $used = false;
    $receiptWait = [];
    DB::listen(function ($query) use ($input, $directory, $index, $wait, &$used, &$receiptWait): void {
        if (str_contains($query->sql, 'integration_request_receipts') && str_starts_with($query->sql, 'insert')) {
            $receiptWait[] = $query->time;
            if ($input['scenario'] !== 'customer') {
                usleep(300000); // Hold the receipt transaction so a competitor must wait.
            }
        }
        if ($input['scenario'] === 'customer' && ! $used && str_contains($query->sql, 'service_source') && str_starts_with($query->sql, 'select')) {
            $used = true;
            touch($directory.'/customer-'.$index);
            $wait($directory.'/customer-'.(1 - (int) $index));
        }
    });
    touch($directory.'/ready-'.$index);
    $wait($directory.'/go');
    $entry = $input['requests'][$index];
    $request = Request::create('/api/booking-requests', 'POST', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_AURORA_TOKEN' => $entry['token'], 'HTTP_IDEMPOTENCY_KEY' => $entry['key'],
    ], json_encode($entry['payload'], JSON_THROW_ON_ERROR));
    $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
    $response = $kernel->handle($request);
    file_put_contents($directory.'/result-'.$index.'.json', json_encode([
        'connection_id' => $connectionId, 'http' => $response->getStatusCode(),
        'body' => json_decode($response->getContent(), true), 'receipt_insert_ms' => $receiptWait,
    ], JSON_THROW_ON_ERROR));
    $kernel->terminate($request, $response);
    Mockery::close();
    exit;
}

$admin = new PDO('mysql:host='.$mysql['host'].';port='.$mysql['port'].';charset=utf8mb4', $mysql['username'], $mysql['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$admin->exec('CREATE DATABASE `'.$database.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
MySqlIsolation::verifyConcurrency($app, $database);
echo 'Isolated database: '.$database.PHP_EOL;
Artisan::call('migrate', ['--database' => 'mysql', '--force' => true]);
User::factory()->create();
$root = sys_get_temp_dir().'/'.$database;
mkdir($root);
$report = ['database' => $database, 'server' => DB::selectOne('SELECT VERSION() version, @@transaction_isolation isolation_level'), 'runs' => []];
$failures = 0;
foreach (['same_key', 'changed_content', 'customer'] as $scenario) {
    for ($round = 0; $round < 3; $round++) {
        $directory = $root.'/'.$scenario.'-'.$round;
        mkdir($directory);
        $requests = [];
        $key = (string) Str::uuid();
        $firstSource = null;
        for ($index = 0; $index < 2; $index++) {
            if ($index === 0 || $scenario === 'customer') {
                $service = Service::create(['name' => 'Test']);
                $source = Source::create(['name' => 'Test', 'slug' => $scenario.'-'.$round.'-'.$index,
                    'api_token' => bin2hex(random_bytes(16)), 'is_active' => true]);
                $source->services()->attach($service, ['is_active' => true, 'duration_minutes' => 30]);
                $firstSource ??= $source;
            } else {
                $source = $firstSource;
            }
            $requests[] = ['token' => $source->api_token, 'key' => $scenario === 'customer' ? (string) Str::uuid() : $key,
                'payload' => ['first_name' => $scenario === 'changed_content' ? 'Name '.$index : 'Name',
                    'email' => $scenario.'-'.$round.'@example.test', 'booking_mode' => 'request_only', 'service_id' => $service->id]];
        }
        file_put_contents($directory.'/input.json', json_encode(compact('scenario', 'requests'), JSON_THROW_ON_ERROR));
        $processes = [];
        for ($index = 0; $index < 2; $index++) {
            $processes[] = proc_open([PHP_BINARY, __FILE__, 'worker', $database, $directory, (string) $index], [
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
        $expected = $scenario === 'changed_content' ? [201, 409] : [201, 201];
        $sourceIds = Source::where('slug', 'like', $scenario.'-'.$round.'-%')->pluck('id');
        $interactionCount = Interaction::whereIn('source_id', $sourceIds)->count();
        $customerCount = Customer::where('email', $scenario.'-'.$round.'@example.test')->count();
        $receipts = DB::table('integration_request_receipts')->whereIn('source_id', $sourceIds)->count();
        $expectedCount = $scenario === 'customer' ? 2 : 1;
        $pass = $statuses === $expected && $interactionCount === $expectedCount && $customerCount === 1
            && $receipts === $expectedCount && DB::table('bookings')->count() === 0
            && count(array_unique(array_column($results, 'connection_id'))) === 2
            && $exits === [0, 0]
            && ($scenario !== 'same_key' || $results[0]['body'] == $results[1]['body']);
        $entry = compact('scenario', 'round', 'pass', 'interactionCount', 'customerCount', 'receipts', 'results');
        $report['runs'][] = $entry;
        echo json_encode($entry, JSON_UNESCAPED_UNICODE).PHP_EOL;
        $failures += $pass ? 0 : 1;
    }
}
$report['failures'] = $failures;
file_put_contents($root.'/report.json', json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo 'Report: '.$root.'/report.json'.PHP_EOL;
echo 'Schema retained. Real application data untouched.'.PHP_EOL;
exit($failures ? 1 : 0);
