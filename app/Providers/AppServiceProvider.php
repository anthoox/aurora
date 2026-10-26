<?php

namespace App\Providers;

use App\Models\Booking;
use App\Models\ContactMessage;
use App\Models\Customer;
use App\Models\Interaction;
use App\Observers\BookingObserver;
use App\Observers\InteractionObserver;
use App\Policies\BookingPolicy;
use App\Policies\ContactMessagePolicy;
use App\Policies\CustomerPolicy;
use App\Policies\InteractionPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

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
        Gate::policy(Booking::class, BookingPolicy::class);
        Gate::policy(Interaction::class, InteractionPolicy::class);
        Gate::policy(Customer::class, CustomerPolicy::class);
        Gate::policy(ContactMessage::class, ContactMessagePolicy::class);
        Interaction::observe(InteractionObserver::class);
        Booking::observe(BookingObserver::class);
    }
}
