<?php

use App\Models\ContactMessage;
use App\Models\User;
use App\Services\PublicReferenceSettingsService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\MySqlIsolation;

[$script, $directory, $index] = $argv;
fwrite(STDERR, 'Worker '.$index.' PID '.getmypid().': starting'.PHP_EOL);
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
MySqlIsolation::verify($app);
$input = json_decode(file_get_contents($directory.'/input-'.$index), true, flags: JSON_THROW_ON_ERROR);
$actor = User::findOrFail($input['actor']);
DB::connection()->beforeExecuting(static function (string $sql) use ($directory, $index): void {
    if (str_contains($sql, 'public_reference_settings') && str_contains($sql, 'for update')) {
        touch($directory.'/attempt-'.$index);
    }
});
fwrite(STDERR, 'Worker '.$index.': isolated MySQL verified; ready'.PHP_EOL);
touch($directory.'/ready-'.$index);
$deadline = microtime(true) + 30;
while (! is_file($directory.'/go')) {
    if (microtime(true) > $deadline) {
        throw new RuntimeException('Configuration worker barrier timed out.');
    }
    usleep(10000);
}
try {
    if ($input['action'] === 'configure') {
        app(PublicReferenceSettingsService::class)->update($actor, $input['prefixes']);
        $result = ['status' => 'saved'];
    } elseif ($input['action'] === 'issue') {
        $contact = ContactMessage::create(['first_name' => 'Concurrent', 'email' => 'race@example.test', 'message' => 'Hola']);
        $result = ['status' => 'issued', 'id' => $contact->id, 'reference' => $contact->public_reference];
    } else {
        throw new RuntimeException('Unknown configuration worker action.');
    }
} catch (ValidationException $error) {
    $result = ['status' => 'rejected', 'errors' => $error->errors()];
}
$result['connection'] = DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
file_put_contents($directory.'/result-'.$index, json_encode($result, JSON_THROW_ON_ERROR));
fwrite(STDERR, 'Worker '.$index.': '.$result['status'].PHP_EOL);
