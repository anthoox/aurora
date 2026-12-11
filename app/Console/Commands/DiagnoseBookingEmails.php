<?php

namespace App\Console\Commands;

use App\Jobs\SendBookingEmailDelivery;
use App\Models\BookingEmailDelivery;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class DiagnoseBookingEmails extends Command
{
    protected $signature = 'bookings:diagnose-emails';

    protected $description = 'Muestra métricas operativas no sensibles de las entregas de correo.';

    public function handle(): int
    {
        $now = now();
        $eligible = fn ($query) => $query
            ->whereIn('status', ['pending', 'failed', 'processing'])
            ->where('attempts', '<', SendBookingEmailDelivery::MAX_ATTEMPTS)
            ->where(fn ($q) => $q->whereNull('available_at')->orWhere('available_at', '<=', $now));

        $oldestPending = BookingEmailDelivery::query()
            ->where('status', 'pending')
            ->min('created_at');

        $rows = [
            ['Métrica', 'Valor'],
            ['Entregas pendientes', (string) BookingEmailDelivery::where('status', 'pending')->count()],
            ['Entregas processing', (string) BookingEmailDelivery::where('status', 'processing')->count()],
            ['Entregas sent', (string) BookingEmailDelivery::where('status', 'sent')->count()],
            ['Entregas failed', (string) BookingEmailDelivery::where('status', 'failed')->count()],
            ['Pendientes de recuperación', (string) $eligible(BookingEmailDelivery::query())->count()],
            ['Processing vencidas', (string) BookingEmailDelivery::query()
                ->where('status', 'processing')->where('attempts', '<', SendBookingEmailDelivery::MAX_ATTEMPTS)
                ->where(fn ($q) => $q->whereNull('available_at')->orWhere('available_at', '<=', $now))->count()],
            ['Intentos agotados', (string) BookingEmailDelivery::where('attempts', '>=', SendBookingEmailDelivery::MAX_ATTEMPTS)->count()],
            ['Entrega pendiente más antigua', $oldestPending ? $oldestPending.' (UTC)' : 'ninguna'],
            ['Trabajos pendientes en cola', (string) DB::table('jobs')->count()],
            ['Trabajos fallidos', (string) DB::table('failed_jobs')->count()],
        ];

        $this->table($rows[0], array_slice($rows, 1));
        $this->line('Solo se muestran recuentos y antigüedad; no se muestran destinatarios ni payloads.');
        $this->line('Estas métricas no demuestran que un worker o scheduler estén activos.');

        return self::SUCCESS;
    }
}
