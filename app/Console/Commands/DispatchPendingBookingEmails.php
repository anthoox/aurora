<?php

namespace App\Console\Commands;

use App\Jobs\SendBookingEmailDelivery;
use App\Models\BookingEmailDelivery;
use Illuminate\Console\Command;

class DispatchPendingBookingEmails extends Command
{
    protected $signature = 'bookings:dispatch-pending-emails {--limit=100}';
    protected $description = 'Reencola entregas de correo de reservas pendientes.';

    public function handle(): int
    {
        $count = 0;
        BookingEmailDelivery::query()->whereIn('status', ['pending', 'failed', 'processing'])
            ->where(fn ($q) => $q->whereNull('available_at')->orWhere('available_at', '<=', now()))
            ->limit((int) $this->option('limit'))->pluck('id')
            ->each(function (int $id) use (&$count): void { SendBookingEmailDelivery::dispatch($id); $count++; });
        $this->info("{$count} entregas reencoladas.");
        return self::SUCCESS;
    }
}
