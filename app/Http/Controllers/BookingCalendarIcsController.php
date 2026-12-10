<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Services\IcalendarEvent;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class BookingCalendarIcsController extends Controller
{
    public function __invoke(Booking $booking, IcalendarEvent $icalendar): Response
    {
        Gate::authorize('view', $booking);

        $content = $icalendar->for($booking->load('service', 'publicReferenceRecord'));
        abort_if($content === null, 404);

        return response($content, 200, [
            'Content-Type' => 'text/calendar; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="aurora-booking-'.$booking->getKey().'.ics"',
        ]);
    }
}
