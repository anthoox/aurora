<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreBookingRequest;
use App\Services\BookingRequestReceiver;
use Illuminate\Http\JsonResponse;

class BookingRequestController extends Controller
{
    public function store(StoreBookingRequest $request, BookingRequestReceiver $receiver): JsonResponse
    {
        return response()->json($receiver->receive(
            $request->attributes->get('booking_request_source'),
            $request->header('Idempotency-Key'),
            $request->validated(),
            (int) $request->header('X-Aurora-Response-Version', '1'),
        ), 201);
    }
}
