<?php

// Standalone, isolated MySQL test: php tests/Concurrency/mysql-contact-conversions.php
use App\Models\ContactMessage;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Service;
use App\Models\Source;
use App\Models\User;
use App\Services\ContactMessageConverter;
use App\Services\GoogleCalendarService;
use Database\Seeders\RolesSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\MySqlIsolation;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$worker = ($argv[1] ?? '') === 'worker';
$database = $worker ? ($argv[2] ?? '') : 'aurora_contacts_test_'.date('Ymd_His').'_'.bin2hex(random_bytes(3));
if (! preg_match('/^aurora_contacts_test_[a-zA-Z0-9_]+$/D', $database)) {
    throw new RuntimeException('Unsafe test schema.');
}
$mysql = config('database.connections.mysql');
$mysql['url'] = null;
$mysql['database'] = $database;
config(['database.default' => 'mysql', 'database.connections.mysql' => $mysql, 'app.env' => 'testing',
    'app.debug' => false, 'cache.default' => 'array', 'session.driver' => 'array', 'logging.default' => 'stderr']);
DB::purge('mysql');
$wait = function (string $file): void {
    $deadline = microtime(true) + 25;
    while (! is_file($file)) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('Barrier timed out.');
        }
        usleep(10000);
    }
};
if ($worker) {
    MySqlIsolation::verifyConcurrency($app, $database);
    [$script, $mode, $dbName, $directory, $index] = $argv;
    $input = json_decode(file_get_contents($directory.'/input.json'), true, flags: JSON_THROW_ON_ERROR);
    $entry = $input['requests'][$index];
    $calendar = Mockery::mock(GoogleCalendarService::class);
    $calendar->shouldNotReceive('createEventFromBooking');
    $calendar->shouldNotReceive('updateEventFromBooking');
    $calendar->shouldNotReceive('deleteEvent');
    $app->instance(GoogleCalendarService::class, $calendar);
    $connectionId = DB::selectOne('SELECT CONNECTION_ID() id')->id;
    $contact = isset($entry['contact_id']) ? ContactMessage::findOrFail($entry['contact_id']) : null;
    $actor = User::findOrFail($entry['actor_id']);
    $used = false;
    $locks = [];
    DB::listen(function ($query) use ($input, $directory, $index, $wait, &$used, &$locks): void {
        if (str_contains($query->sql, 'for update')) {
            $locks[] = ['ms' => $query->time, 'table' => str_contains($query->sql, 'contact_messages') ? 'contact' : 'other'];
        }
        if ($input['scenario'] === 'same_contact' && str_contains($query->sql, '`contact_messages`') && str_contains($query->sql, 'for update')) {
            usleep(300000);
        }
        if ($input['scenario'] !== 'same_contact' && ! $used && str_contains($query->sql, 'service_source') && str_starts_with($query->sql, 'select')) {
            $used = true;
            touch($directory.'/customer-'.$index);
            $wait($directory.'/customer-'.(1 - (int) $index));
        }
    });
    touch($directory.'/ready-'.$index);
    $wait($directory.'/go');
    if ($contact) {
        try {
            $interaction = app(ContactMessageConverter::class)->convert($contact, ['service_id' => $entry['service_id']], $actor);
            $status = 201;
            $body = ['interaction_id' => $interaction->id];
        } catch (ValidationException $exception) {
            $status = 422;
            $body = ['errors' => $exception->errors()];
        }
    } else {
        $request = Request::create('/api/booking-requests', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_AURORA_TOKEN' => $entry['token'], 'HTTP_IDEMPOTENCY_KEY' => $entry['key'],
        ], json_encode($entry['payload'], JSON_THROW_ON_ERROR));
        $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
        $response = $kernel->handle($request);
        $status = $response->getStatusCode();
        $body = json_decode($response->getContent(), true);
        $kernel->terminate($request, $response);
    }
    file_put_contents($directory.'/result-'.$index.'.json', json_encode([
        'connection_id' => $connectionId, 'status' => $status, 'body' => $body, 'locks' => $locks,
    ], JSON_THROW_ON_ERROR));
    Mockery::close();
    exit;
}

// Server connection has no selected application schema.
$admin = new PDO('mysql:host='.$mysql['host'].';port='.$mysql['port'].';charset=utf8mb4', $mysql['username'], $mysql['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$admin->exec('CREATE DATABASE `'.$database.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
MySqlIsolation::verifyConcurrency($app, $database);
echo 'Isolated database: '.$database.PHP_EOL;
Artisan::call('migrate', ['--database' => 'mysql', '--force' => true]);
(new RolesSeeder)->run();
$actors = [User::factory()->create()->assignRole('admin'), User::factory()->create()->assignRole('manager')];
$root = sys_get_temp_dir().'/'.$database;
mkdir($root);
$report = ['database' => $database, 'server' => DB::selectOne('SELECT VERSION() version, @@transaction_isolation isolation_level'), 'runs' => []];
$failures = 0;
foreach (['same_contact', 'two_contacts', 'contact_and_d2'] as $scenario) {
    for ($round = 0; $round < 3; $round++) {
        $directory = $root.'/'.$scenario.'-'.$round;
        mkdir($directory);
        $requests = [];
        $contactIds = [];
        $sourceIds = [];
        $email = $scenario.'-'.$round.'@example.test';
        for ($index = 0; $index < 2; $index++) {
            if ($index === 0 || $scenario !== 'same_contact') {
                $service = Service::create(['name' => 'Test']);
                $source = Source::create(['name' => 'Test', 'slug' => $scenario.'-'.$round.'-'.$index,
                    'api_token' => bin2hex(random_bytes(16)), 'is_active' => true]);
                $source->services()->attach($service, ['is_active' => true, 'duration_minutes' => 30]);
                $sourceIds[] = $source->id;
                if ($index === 0 || $scenario !== 'contact_and_d2') {
                    $contact = ContactMessage::create(['source_id' => $source->id, 'first_name' => 'Original',
                        'email' => $email, 'message' => 'Original', 'status' => 'nuevo']);
                    $contactIds[] = $contact->id;
                }
            }
            if ($scenario === 'contact_and_d2' && $index === 1) {
                $requests[] = ['actor_id' => $actors[$index]->id, 'token' => $source->api_token, 'key' => (string) Str::uuid(),
                    'payload' => ['first_name' => 'WordPress', 'email' => $email, 'service_id' => $service->id, 'booking_mode' => 'request_only']];
            } else {
                $requests[] = ['actor_id' => $actors[$index]->id, 'service_id' => $service->id, 'contact_id' => $contact->id];
            }
        }
        file_put_contents($directory.'/input.json', json_encode(compact('scenario', 'requests'), JSON_THROW_ON_ERROR));
        $processes = [];
        foreach ([0, 1] as $index) {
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
            $results[] = is_file($file) ? json_decode(file_get_contents($file), true) : ['status' => 0];
        }
        $statuses = array_column($results, 'status');
        sort($statuses);
        $expected = $scenario === 'same_contact' ? [201, 422] : [201, 201];
        $interactionCount = Interaction::whereIn('source_id', $sourceIds)->count();
        $converted = ContactMessage::whereIn('id', $contactIds)->whereNotNull('interaction_id')->where('status', 'convertido')->count();
        $customerCount = Customer::where('email', $email)->count();
        $eventCount = DB::table('contact_message_events')->whereIn('contact_message_id', $contactIds)->where('type', 'converted')->count();
        $pass = $statuses === $expected && $interactionCount === ($scenario === 'same_contact' ? 1 : 2)
            && $converted === count($contactIds) && $eventCount === count($contactIds) && $customerCount === 1
            && count(array_unique(array_column($results, 'connection_id'))) === 2 && $exits === [0, 0]
            && DB::table('bookings')->count() === 0;
        $entry = compact('scenario', 'round', 'pass', 'interactionCount', 'converted', 'customerCount', 'eventCount', 'results');
        $report['runs'][] = $entry;
        echo json_encode($entry, JSON_UNESCAPED_UNICODE).PHP_EOL;
        $failures += $pass ? 0 : 1;
    }
}
$report['failures'] = $failures;
file_put_contents($root.'/report.json', json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo 'Report: '.$root.'/report.json'.PHP_EOL;
echo 'Schema retained; no real application data accessed.'.PHP_EOL;
exit($failures ? 1 : 0);
