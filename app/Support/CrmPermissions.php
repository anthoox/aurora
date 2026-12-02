<?php

namespace App\Support;

final class CrmPermissions
{
    public const ROLES = ['admin', 'manager', 'operator'];

    public const MANAGEMENT_ROLES = ['admin', 'manager'];

    public const VIEW_INTERACTIONS = 'interactions.view';

    public const VIEW_BOOKINGS = 'bookings.view';

    public const VIEW_CUSTOMERS = 'customers.view';

    public const CREATE_PENDING_BOOKING = 'bookings.create-pending';

    public const CONFIRM_BOOKING = 'bookings.confirm';

    public const RESCHEDULE_BOOKING = 'bookings.reschedule';

    public const CANCEL_BOOKING = 'bookings.cancel';

    public const OVERRIDE_BOOKING_CALENDAR = 'bookings.override-calendar';

    public const OVERRIDE_BOOKING_NOTICE = 'bookings.override-notice';

    public const UPDATE_CUSTOMER = 'customers.update';

    // Preserve existing Admin/Manager workflows while writes are centralized later.
    public const CREATE_CUSTOMER = 'customers.create';

    public const UPDATE_INTERACTION = 'interactions.update';

    public const CONVERT_CONTACT = 'contacts.convert';

    public const MANAGE_PUBLIC_REFERENCES = 'public-references.manage';

    public const MANAGE_BOOKING_SETTINGS = 'bookings.manage-settings';

    public static function forRole(string $role): array
    {
        $readAndCreate = [self::VIEW_INTERACTIONS, self::VIEW_BOOKINGS, self::VIEW_CUSTOMERS, self::CREATE_PENDING_BOOKING];
        $management = [...$readAndCreate, self::CONFIRM_BOOKING, self::RESCHEDULE_BOOKING,
            self::CANCEL_BOOKING, self::UPDATE_CUSTOMER, self::CREATE_CUSTOMER, self::UPDATE_INTERACTION, self::CONVERT_CONTACT];

        return match ($role) {
            'admin' => [...$management, self::MANAGE_PUBLIC_REFERENCES, self::OVERRIDE_BOOKING_CALENDAR, self::MANAGE_BOOKING_SETTINGS, self::OVERRIDE_BOOKING_NOTICE],
            'manager' => $management,
            'operator' => $readAndCreate,
            default => [],
        };
    }

    public static function all(): array
    {
        return self::forRole('admin');
    }
}
