<?php

namespace Tests\Concerns;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Tests\Support\MySqlIsolation;

trait RebuildsMySqlDatabase
{
    use DatabaseMigrations;

    /**
     * Keep real commits/afterCommit callbacks without rolling back historical DDL.
     */
    public function runDatabaseMigrations()
    {
        MySqlIsolation::verify($this->app);
        $this->beforeRefreshingDatabase();
        $this->refreshTestDatabase();
        $this->afterRefreshingDatabase();

        $this->beforeApplicationDestroyed(function () {
            MySqlIsolation::verify($this->app);
            // Other classes use RefreshDatabase and must rebuild after this wipe.
            RefreshDatabaseState::$migrated = false;
            $this->artisan('db:wipe', ['--database' => 'mysql', '--force' => true])
                ->assertExitCode(0);
        });
    }
}
