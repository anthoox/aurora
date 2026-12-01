<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

class BookingSettingsService
{
    public function current(bool $lock = false): array
    {
        $query = DB::table('booking_settings')->where('id', 1);
        // The scheduler reads the latest committed policy and holds it until commit.
        $settings = ($lock ? $query->sharedLock() : $query)->first();
        if (! $settings) {
            throw new RuntimeException('Booking settings are incomplete.');
        }

        return [
            'reschedule_notice_hours' => (int) $settings->reschedule_notice_hours,
            'cancellation_notice_hours' => (int) $settings->cancellation_notice_hours,
        ];
    }

    public function update(User $actor, array $data): void
    {
        Gate::forUser($actor->fresh())->authorize('manageBookingSettings');
        $data = Validator::make(['data' => $data], [
            'data' => ['required', 'array:reschedule_notice_hours,cancellation_notice_hours'],
            'data.reschedule_notice_hours' => ['required', 'integer', 'min:0', 'max:4294967295'],
            'data.cancellation_notice_hours' => ['required', 'integer', 'min:0', 'max:4294967295'],
        ], attributes: [
            'data.reschedule_notice_hours' => 'antelación mínima para reprogramar',
            'data.cancellation_notice_hours' => 'antelación mínima para cancelar',
        ])->validate()['data'];

        DB::transaction(function () use ($actor, $data): void {
            $settings = DB::table('booking_settings')->where('id', 1)->lockForUpdate()->first();
            Gate::forUser($actor->fresh())->authorize('manageBookingSettings');
            if (! $settings) {
                throw new RuntimeException('Booking settings are incomplete.');
            }
            DB::table('booking_settings')->where('id', 1)->update([
                ...$data, 'updated_at' => now(),
            ]);
        }, 3);
    }
}
