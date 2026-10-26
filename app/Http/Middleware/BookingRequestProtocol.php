<?php

namespace App\Http\Middleware;

use App\Models\Source;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\AcceptHeader;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class BookingRequestProtocol
{
    public const MAX_BODY_BYTES = 4 * 1024 * 1024;

    public static function matches(Request $request): bool
    {
        return $request->is('api/booking-requests');
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (! self::matches($request)) {
            return $next($request);
        }

        $this->limit('booking-requests:ip:'.hash('sha256', (string) $request->ip()), 120);
        if (strtolower(trim(explode(';', $request->header('Content-Type', ''))[0])) !== 'application/json'
            || ! in_array(strtolower($request->header('Content-Encoding', 'identity')), ['identity', ''], true)) {
            throw new HttpException(415, 'Utiliza application/json sin compresion.');
        }
        $request->headers->set('Content-Type', 'application/json');
        $request->headers->set('Content-Type', 'application/json');
        $accept = AcceptHeader::fromString($request->header('Accept', ''))->get('application/json');
        if (! $accept || $accept->getQuality() <= 0) {
            throw new HttpException(406, 'Accept debe incluir application/json.');
        }
        if ((int) $request->server('CONTENT_LENGTH', 0) > self::MAX_BODY_BYTES) {
            throw new HttpException(413, 'El cuerpo supera 4 MiB.');
        }
        $body = stream_get_contents($request->getContent(true), self::MAX_BODY_BYTES + 1);
        if ($body === false || strlen($body) > self::MAX_BODY_BYTES) {
            throw new HttpException(413, 'El cuerpo supera 4 MiB.');
        }
        try {
            $object = json_decode($body, false, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new HttpException(400, 'JSON malformado.');
        }
        if (! $object instanceof \stdClass) {
            throw ValidationException::withMessages(['body' => 'El cuerpo debe ser un objeto JSON.']);
        }
        if (isset($object->custom_fields)) {
            if (! is_array($object->custom_fields)
                || array_filter($object->custom_fields, fn ($field) => ! $field instanceof \stdClass) !== []) {
                throw ValidationException::withMessages(['custom_fields' => 'Debe ser una lista de objetos JSON.']);
            }
        }
        $request->setJson(new InputBag(json_decode($body, true, 64, JSON_THROW_ON_ERROR)));

        $token = $request->header('X-Aurora-Token');
        $source = is_string($token) && $token !== '' && strlen($token) <= 255
            ? Source::query()->where('api_token', $token)->where('is_active', true)->first() : null;
        if (! $source || ! hash_equals($source->api_token, $token)) {
            throw new HttpException(401, 'No autorizado o fuente inactiva.');
        }
        $this->limit('booking-requests:source:'.$source->id, 60);
        $request->attributes->set('booking_request_source', $source);

        return $next($request);
    }

    private function limit(string $key, int $maximum): void
    {
        if (RateLimiter::tooManyAttempts($key, $maximum)) {
            throw new HttpException(429, 'Demasiadas solicitudes.', null, ['Retry-After' => RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key, 60);
    }

    public static function render(Throwable $exception, Request $request): ?Response
    {
        if (! self::matches($request)) {
            return null;
        }
        if ($exception instanceof ValidationException) {
            return response()->json(['message' => 'Datos no validos.', 'errors' => $exception->errors()], 422);
        }
        $status = $exception instanceof HttpExceptionInterface
            ? $exception->getStatusCode() : 500;
        $messages = [400 => 'JSON malformado.', 401 => 'No autorizado o fuente inactiva.',
            406 => 'Accept debe incluir application/json.', 409 => 'Conflicto en la solicitud.',
            413 => 'Cuerpo excesivo.', 415 => 'Formato no admitido.', 429 => 'Demasiadas solicitudes.'];

        return response()->json(['message' => $messages[$status] ?? 'No se pudo procesar la solicitud.'], $status,
            $exception instanceof HttpException ? $exception->getHeaders() : []);
    }
}
