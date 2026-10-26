<?php

// Safe entry point: php tests/run-mysql.php [PHPUnit arguments]
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\MySqlIsolation;

require dirname(__DIR__).'/vendor/autoload.php';
putenv('APP_ENV=testing');
$_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'testing';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$mysql = config('database.connections.mysql');
$database = 'aurora_testing_'.date('Ymd_His').'_'.bin2hex(random_bytes(6));
// Server-only PDO connection: never select the development database.
$admin = new PDO('mysql:host='.$mysql['host'].';port='.$mysql['port'].';charset=utf8mb4', $mysql['username'], $mysql['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$admin->exec('CREATE DATABASE `'.$database.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$mysql['url'] = null;
$mysql['database'] = $database;
$mysql['unix_socket'] = '';
config(['database.default' => 'mysql', 'database.connections.mysql' => $mysql]);
DB::purge('mysql');
foreach ([
    'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => $database,
    'DB_URL' => '', 'DB_HOST' => $mysql['host'], 'DB_PORT' => $mysql['port'],
    'DB_USERNAME' => $mysql['username'], 'DB_PASSWORD' => $mysql['password'], 'DB_SOCKET' => '',
    'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'MAIL_MAILER' => 'array', 'QUEUE_CONNECTION' => 'sync',
    'AURORA_MYSQL_TEST_DATABASE' => $database, 'AURORA_MYSQL_TEST_HOST' => $mysql['host'],
    'AURORA_MYSQL_TEST_PORT' => (string) $mysql['port'],
] as $name => $value) {
    putenv($name.'='.$value);
    $_ENV[$name] = $_SERVER[$name] = $value;
}
MySqlIsolation::verify($app);
$metadata = DB::selectOne('SELECT DATABASE() selected_database, VERSION() version');
echo json_encode(['environment' => $app->environment(), 'driver' => DB::getDriverName(), 'host' => $mysql['host'],
    'port' => $mysql['port'], 'database' => $metadata->selected_database, 'version' => $metadata->version], JSON_THROW_ON_ERROR).PHP_EOL;
$root = sys_get_temp_dir().'/'.$database;
mkdir($root);
$arguments = array_slice($argv, 1);
$command = $arguments === ['--concurrency']
    ? [PHP_BINARY, __DIR__.'/Concurrency/mysql-contact-messages.php']
    : [PHP_BINARY, dirname(__DIR__).'/vendor/phpunit/phpunit/phpunit', '--no-progress', '--log-junit', $root.'/junit.xml', ...$arguments];
$process = proc_open($command, [
    0 => ['pipe', 'r'], 1 => ['file', $root.'/phpunit.log', 'w'], 2 => ['file', $root.'/stderr.log', 'w'],
], $pipes, dirname(__DIR__));
if (! is_resource($process)) {
    throw new RuntimeException('Could not start PHPUnit.');
}
fclose($pipes[0]);
$exit = proc_close($process);
$output = file_get_contents($root.'/phpunit.log');
echo strlen($output) > 20000 ? substr($output, -6000) : $output;
echo file_get_contents($root.'/stderr.log');
echo 'Reports: '.$root.PHP_EOL;
// Capture failures first, then clean only the freshly-created, verified testing schema.
MySqlIsolation::verify($app);
Artisan::call('migrate:fresh', ['--database' => 'mysql', '--force' => true]);
$counts = [];
foreach (['customers', 'contact_messages', 'interactions', 'bookings', 'notifications', 'integration_request_receipts'] as $table) {
    $counts[$table] = DB::table($table)->count();
}
echo 'Post-run isolated cleanup: '.json_encode($counts, JSON_THROW_ON_ERROR).PHP_EOL;
exit($exit);
