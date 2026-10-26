<?php

namespace Tests\Support;

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class MySqlIsolation
{
    public static function verifyConcurrency(Application $app, string $expected): void
    {
        if (! $app->environment('testing') || config('app.env') !== 'testing'
            || config('database.default') !== 'mysql'
            || ! preg_match('/^aurora_(?:concurrency_test|requests_test|contacts_test)_[0-9]{8}_[0-9]{6}_[a-f0-9]{6}$/D', $expected)
            || config('database.connections.mysql.database') !== $expected
            || filled(config('database.connections.mysql.url'))
            || DB::connection('mysql')->getDriverName() !== 'mysql'
            || DB::connection('mysql')->selectOne('SELECT DATABASE() selected_database')->selected_database !== $expected) {
            throw new RuntimeException('Concurrency requires testing and a verified isolated MySQL schema.');
        }
    }

    public static function verify(Application $app): void
    {
        $expected = getenv('AURORA_MYSQL_TEST_DATABASE');
        if (! $app->environment('testing') || config('app.env') !== 'testing'
            || config('database.default') !== 'mysql'
            || ! is_string($expected) || ! preg_match('/^aurora_testing_[0-9]{8}_[0-9]{6}_[a-f0-9]{12}$/D', $expected)
            || config('database.connections.mysql.database') !== $expected
            || filled(config('database.connections.mysql.url'))
            || config('database.connections.mysql.host') !== getenv('AURORA_MYSQL_TEST_HOST')
            || (string) config('database.connections.mysql.port') !== getenv('AURORA_MYSQL_TEST_PORT')) {
            throw new RuntimeException('Testing requires an isolated MySQL schema created by php tests/run-mysql.php. No migrations executed.');
        }
        if (DB::connection('mysql')->selectOne('SELECT DATABASE() selected_database')->selected_database !== $expected) {
            throw new RuntimeException('Effective MySQL schema does not match the isolated testing schema.');
        }
    }
}
