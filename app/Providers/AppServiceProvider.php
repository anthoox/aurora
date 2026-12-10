<?php

namespace App\Providers;

use App\Models\Booking;
use App\Models\ContactMessage;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\User;
use App\Observers\BookingObserver;
use App\Observers\InteractionObserver;
use App\Policies\BookingPolicy;
use App\Policies\ContactMessagePolicy;
use App\Policies\CustomerPolicy;
use App\Policies\InteractionPolicy;
use App\Support\CrmPermissions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Filament\Support\Assets\AssetManager;
use Filament\Support\Assets\Css;
use Filament\Support\Assets\Js;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->registerLocalEventCalendarAssets();
        // Use a separate ability: Spatie's permission Gate::before must not bypass the role check.
        Gate::define('managePublicReferences', fn (User $user): bool => $user->hasRole('admin')
            && $user->checkPermissionTo(CrmPermissions::MANAGE_PUBLIC_REFERENCES, 'web'));
        Gate::define('manageBookingSettings', fn (User $user): bool => $user->hasRole('admin')
            && $user->checkPermissionTo(CrmPermissions::MANAGE_BOOKING_SETTINGS, 'web'));

        Gate::policy(Booking::class, BookingPolicy::class);
        Gate::policy(Interaction::class, InteractionPolicy::class);
        Gate::policy(Customer::class, CustomerPolicy::class);
        Gate::policy(ContactMessage::class, ContactMessagePolicy::class);
        Interaction::observe(InteractionObserver::class);
        Booking::observe(BookingObserver::class);
    }

    /**
     * Guava registers EventCalendar from jsDelivr. Keep the official 4.5.0
     * build in public/vendor and replace only those two Guava assets.
     */
    private function registerLocalEventCalendarAssets(): void
    {
        $manager = app(AssetManager::class);
        $reflection = new \ReflectionClass($manager);

        foreach (['scripts' => 'calendar-script', 'styles' => 'calendar-styles'] as $propertyName => $assetId) {
            $property = $reflection->getProperty($propertyName);
            $assets = $property->getValue($manager);
            $assets['guava/calendar'] = array_values(array_filter(
                $assets['guava/calendar'] ?? [],
                fn ($asset): bool => $asset->getId() !== $assetId,
            ));
            $property->setValue($manager, $assets);
        }

        \Filament\Support\Facades\FilamentAsset::register([
            Js::make('calendar-script', public_path('vendor/event-calendar/4.5.0/event-calendar.min.js')),
            Css::make('calendar-styles', public_path('vendor/event-calendar/4.5.0/event-calendar.min.css'))
                ->relativePublicPath('vendor/event-calendar/4.5.0/event-calendar.min.css'),
        ], package: 'guava/calendar');
    }
}
