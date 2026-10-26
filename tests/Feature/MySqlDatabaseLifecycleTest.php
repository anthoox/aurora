<?php

namespace Tests\Feature;

use App\Models\Customer;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RebuildsMySqlDatabase;
use Tests\TestCase;

class MySqlDatabaseLifecycleTest extends TestCase
{
    use RebuildsMySqlDatabase;

    public static function isolatedRuns(): array
    {
        return ['first committed fixture' => [1], 'second committed fixture' => [2]];
    }

    #[DataProvider('isolatedRuns')]
    public function test_each_run_starts_empty_and_executes_real_after_commit(int $run): void
    {
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame(0, Customer::count());
        $this->assertSame(1, (int) DB::selectOne('SELECT @@SESSION.foreign_key_checks enabled')->enabled);
        $called = false;

        DB::transaction(function () use ($run, &$called): void {
            Customer::create(['first_name' => 'Lifecycle', 'email' => 'lifecycle'.$run.'@example.test']);
            DB::afterCommit(function () use (&$called): void {
                $called = true;
            });
            $this->assertFalse($called);
        });

        $this->assertTrue($called);
        $this->assertSame(1, Customer::count());
    }

    public function test_customer_foreign_key_still_rejects_orphan_bookings(): void
    {
        $this->assertSame(0, Customer::count());
        try {
            DB::table('bookings')->insert(['customer_id' => 999999, 'starts_at' => now()]);
            $this->fail('The customer foreign key must remain enforced.');
        } catch (QueryException $exception) {
            $this->assertSame(1452, $exception->errorInfo[1]);
            $this->assertStringContainsString('bookings_customer_id_foreign', $exception->getMessage());
        }
    }
}
