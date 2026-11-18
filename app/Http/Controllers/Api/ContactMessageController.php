<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreContactMessage;
use App\Services\ContactMessageReceiver;
use Illuminate\Http\JsonResponse;

class ContactMessageController extends Controller
{
    public function store(StoreContactMessage $request, ContactMessageReceiver $receiver): JsonResponse
    {
        return response()->json($receiver->receive(
            $request->attributes->get('contact_message_source'),
            $request->header('Idempotency-Key'),
            $request->validated(),
            (int) $request->header('X-Aurora-Response-Version', '1'),
        ), 201);
    }
}
