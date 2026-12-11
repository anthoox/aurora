<?php

namespace App\Jobs;

use App\Mail\BookingConfirmedMail;
use App\Mail\BookingRescheduledMail;
use App\Mail\BookingCancelledMail;
use App\Models\BookingEmailDelivery;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\DB;
use Throwable;

class SendBookingEmailDelivery implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const MAX_ATTEMPTS = 3;

    public int $tries = 3;

    public function __construct(public readonly int $deliveryId)
    {
        $this->afterCommit();
    }

    public function backoff(): array { return [60, 300]; }

    public function handle(): void
    {
        $delivery = DB::transaction(function (): ?BookingEmailDelivery {
            $locked = BookingEmailDelivery::query()->lockForUpdate()->find($this->deliveryId);
            if (! $locked || $locked->status === 'sent') return null;
            if ($locked->attempts >= self::MAX_ATTEMPTS) return null;
            if ($locked->status === 'processing' && $locked->available_at?->isFuture()) return null;
            $locked->update([
                'status' => 'processing', 'attempts' => $locked->attempts + 1,
                'available_at' => now()->addMinutes(10), 'last_error' => null,
            ]);
            return $locked->fresh();
        });
        if (! $delivery) return;

        try {
            $mail = match ($delivery->event_type) {
                'booking_confirmed' => new BookingConfirmedMail($delivery->payload),
                'booking_rescheduled' => new BookingRescheduledMail($delivery->payload),
                'booking_cancelled' => new BookingCancelledMail($delivery->payload),
                default => throw new \RuntimeException('Tipo de entrega no soportado.'),
            };
            Mail::to($delivery->recipient_email)->send($mail);
            $delivery->update(['status' => 'sent', 'sent_at' => now(), 'last_error' => null]);
        } catch (Throwable $exception) {
            $delivery->update(['status' => 'pending', 'last_error' => 'Error de entrega ('.class_basename($exception).')']);
            throw $exception;
        }
    }

    public function failed(Throwable $exception): void
    {
        if ($delivery = BookingEmailDelivery::find($this->deliveryId)) {
            $delivery->update(['status' => 'failed', 'last_error' => 'Error de entrega ('.class_basename($exception).')']);
        }
        Log::warning('Booking email delivery failed', ['delivery_id' => $this->deliveryId]);
    }
}
