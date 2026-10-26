<?php

use App\Http\Middleware\BookingRequestProtocol;
use App\Http\Middleware\ContactMessageProtocol;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Honor trusted proxies/CORS first; transformations below skip this endpoint.
        $middleware->append(BookingRequestProtocol::class);
        $middleware->append(ContactMessageProtocol::class);
        $middleware->trimStrings(except: [fn (Request $request): bool => BookingRequestProtocol::matches($request) || ContactMessageProtocol::matches($request)]);
        $middleware->convertEmptyStringsToNull(except: [fn (Request $request): bool => BookingRequestProtocol::matches($request) || ContactMessageProtocol::matches($request)]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(fn (Throwable $exception, Request $request) => BookingRequestProtocol::render($exception, $request));
        $exceptions->render(fn (Throwable $exception, Request $request) => ContactMessageProtocol::render($exception, $request));
        $exceptions->report(function (Throwable $exception) {
            if (BookingRequestProtocol::matches(request())) {
                Log::error('Booking request failed.', ['exception_type' => $exception::class]);

                return false;
            }
            if (ContactMessageProtocol::matches(request())) {
                Log::error('Contact reception failed.', ['exception_type' => $exception::class]);

                return false;
            }
        });
    })->create();
