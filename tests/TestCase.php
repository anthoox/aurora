<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Support\MySqlIsolation;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();
        MySqlIsolation::verify($app);

        return $app;
    }

    protected function assertJsonDataSame(mixed $expected, mixed $actual): void
    {
        $canonical = function (mixed $value) use (&$canonical): mixed {
            if (! is_array($value)) {
                return $value;
            }
            if (! array_is_list($value)) {
                ksort($value);
            }

            return array_map($canonical, $value);
        };
        // Ignore object key order only; scalar types and list order remain strict.
        $this->assertSame($canonical($expected), $canonical($actual));
    }
}
