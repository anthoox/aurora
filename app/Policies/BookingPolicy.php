<?php

namespace App\Policies;

use App\Models\Booking;
use App\Models\User;
use App\Support\CrmPermissions;
use Illuminate\Database\Eloquent\Model;

class BookingPolicy extends CrmPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, CrmPermissions::VIEW_BOOKINGS);
    }

    public function view(User $user, Booking $booking): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->createPendingBooking($user);
    }

    public function createPendingBooking(User $user): bool
    {
        return $this->allows($user, CrmPermissions::CREATE_PENDING_BOOKING);
    }

    public function confirmBooking(User $user): bool
    {
        return $this->allowsManagement($user, CrmPermissions::CONFIRM_BOOKING);
    }

    public function rescheduleBooking(User $user): bool
    {
        return $this->allowsManagement($user, CrmPermissions::RESCHEDULE_BOOKING);
    }

    public function cancelBooking(User $user): bool
    {
        return $this->allowsManagement($user, CrmPermissions::CANCEL_BOOKING);
    }

    public function overrideBookingCalendar(User $user): bool
    {
        return $this->allowsManagement($user, CrmPermissions::OVERRIDE_BOOKING_CALENDAR);
    }

    public function overrideBookingNotice(User $user): bool
    {
        return $this->allowsManagement($user, CrmPermissions::OVERRIDE_BOOKING_NOTICE);
    }

    public function reassignCustomer(User $user): bool
    {
        return false;
    }

    public function completeBookingManually(User $user): bool
    {
        return false;
    }

    // Entry to the edit form; the scheduler additionally authorizes effective changes.
    public function update(User $user, Model $record): bool
    {
        return $this->confirmBooking($user) || $this->rescheduleBooking($user) || $this->cancelBooking($user);
    }
}
