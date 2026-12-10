<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\BookingCalendarIcsController;

Route::get('/', function () {
    return view('welcome');
});

Route::middleware(['web', 'auth'])
    ->get('/admin/bookings/{booking}/calendar.ics', BookingCalendarIcsController::class)
    ->name('admin.bookings.calendar-ics');
