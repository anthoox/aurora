<?php

namespace Tests\Concerns;

use App\Models\Source;

trait ConfiguresManualBookingCalendar
{
    private function configureManualBookingCalendar(Source $source): void
    {
        $source->update(['slot_interval_minutes' => 15]);

        foreach (range(1, 7) as $day) {
            $source->openingHours()->create([
                'day_of_week' => $day, 'opens_at' => '09:00', 'closes_at' => '20:00',
            ]);
        }
    }
}
