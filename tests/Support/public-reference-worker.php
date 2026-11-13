<?php

// Worker used only by PublicReferencesTest in the runner's verified isolated database.
use App\Models\ContactMessage;
use App\Services\PublicReferenceGenerator;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\MySqlIsolation;

[$script, $directory, $index] = $argv;
$startedAt = microtime(true);
$report = static function (string $stage) use ($index, $startedAt): void {
    fwrite(STDERR, sprintf("Worker %s PID %d +%.3fs: %s\n", $index, getmypid(), microtime(true) - $startedAt, $stage));
};
$report('PHP started; loading autoloader');
require dirname(__DIR__, 2).'/vendor/autoload.php';
$report('Autoloader loaded; creating application');
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$report('Application created; bootstrapping kernel');
$app->make(Kernel::class)->bootstrap();
$report('Kernel bootstrapped; verifying isolated MySQL connection');
MySqlIsolation::verify($app);
$report('Isolated MySQL connection verified');
$app->instance(PublicReferenceGenerator::class, new class extends PublicReferenceGenerator
{
    private bool $first = true;

    protected function suffix(): string
    {
        if ($this->first) {
            $this->first = false;

            return '0000000000';
        }

        return parent::suffix();
    }
});
$report('Reaching reference barrier');
file_put_contents($directory.'/ready-'.$index, 'ready');
$deadline = microtime(true) + 30;
while (! is_file($directory.'/go')) {
    if (microtime(true) > $deadline) {
        throw new RuntimeException('Reference barrier timeout.');
    }
    usleep(10000);
}
$report('Barrier released; creating contact');
$contact = ContactMessage::create(['first_name' => 'Concurrent', 'email' => 'worker'.$index.'@example.test', 'message' => 'Hello', 'status' => 'nuevo']);
file_put_contents($directory.'/result-'.$index, json_encode([
    'id' => $contact->id, 'reference' => $contact->public_reference,
    'connection' => DB::selectOne('SELECT CONNECTION_ID() AS id')->id,
], JSON_THROW_ON_ERROR));
$report('Result written');
