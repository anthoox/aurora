<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Service;
use App\Models\Source;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class BookingRequestReceiver
{
    public const OPERATION = 'booking-request';

    /** Receives already validated integration data. No human actor or Booking context. */
    public function receive(Source $source, string $key, array $data, int $responseVersion = 1): array
    {
        if (! in_array($responseVersion, [1, 2], true)) {
            throw ValidationException::withMessages(['response_version' => 'Versión de respuesta no admitida.']);
        }
        foreach (['last_name', 'phone', 'requested_date', 'requested_time', 'message', 'custom_fields'] as $field) {
            $data[$field] ??= null;
        }
        $hash = hash('sha256', json_encode($this->canonical($data), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        $scope = ['source_id' => $source->id, 'operation' => self::OPERATION, 'idempotency_key' => strtolower($key)];

        return DB::transaction(function () use ($source, $data, $hash, $scope, $responseVersion): array {
            // Unique insert waits for any competing transaction, including on the first request.
            DB::table('integration_request_receipts')->insertOrIgnore([
                ...$scope, 'request_hash' => $hash, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $receipt = DB::table('integration_request_receipts')->where($scope)->lockForUpdate()->first();
            if (! $receipt || ! hash_equals($receipt->request_hash, $hash)) {
                throw new HttpException(409);
            }
            if ($receipt->response !== null) {
                return json_decode($receipt->response, true, flags: JSON_THROW_ON_ERROR);
            }

            // Match the existing scheduler's service -> source lock order.
            Service::query()->whereKey($data['service_id'])->lockForUpdate()->first();
            $currentSource = Source::query()->whereKey($source->id)->where('is_active', true)->lockForUpdate()->first();
            if (! $currentSource || ! hash_equals($currentSource->api_token, $source->api_token)) {
                throw new HttpException(401);
            }
            $service = $currentSource->services()->whereKey($data['service_id'])->wherePivot('is_active', true)->lockForUpdate()->first();
            if (! $service) {
                throw ValidationException::withMessages(['service_id' => 'Servicio no disponible para esta fuente.']);
            }
            if (! in_array($data['booking_mode'], $service->supportedBookingModes(), true)) {
                throw ValidationException::withMessages(['booking_mode' => 'Modalidad no disponible para este servicio.']);
            }
            $this->validatePreference($data);
            $customer = $this->customer($data);
            $interaction = Interaction::create([
                'customer_id' => $customer->id, 'source_id' => $currentSource->id, 'service_id' => $service->id,
                'status' => 'nuevo', 'origin_type' => 'booking',
                'booking_mode' => $data['booking_mode'], 'requested_date' => $data['requested_date'],
                'requested_time' => $data['requested_time'],
                'submitted_first_name' => $data['first_name'], 'submitted_last_name' => $data['last_name'],
                'submitted_email' => $data['email'], 'submitted_phone' => $data['phone'],
                'message' => $data['message'], 'custom_fields' => $data['custom_fields'],
            ]);
            $response = ['message' => 'Solicitud recibida', 'data' => [
                'interaction_id' => $interaction->id, 'status' => 'nuevo', 'booking_mode' => $interaction->booking_mode,
            ]];
            if ($responseVersion === 2) {
                $response['response_version'] = 2;
                $response['data']['public_reference'] = $interaction->public_reference;
            }
            DB::table('integration_request_receipts')->where('id', $receipt->id)->update([
                'interaction_id' => $interaction->id, 'response' => json_encode($response, JSON_THROW_ON_ERROR), 'updated_at' => now(),
            ]);

            return $response;
        }, 3);
    }

    private function customer(array $data): Customer
    {
        $email = mb_strtolower(trim($data['email']), 'UTF-8');
        $emailHash = hash('sha256', $email);
        DB::table('integration_customer_email_locks')->insertOrIgnore(['email_hash' => $emailHash]);
        DB::table('integration_customer_email_locks')->where('email_hash', $emailHash)->lockForUpdate()->first();
        $matches = fn () => Customer::query()->whereRaw('LOWER(TRIM(email)) = ?', [$email])->lockForUpdate()->get();
        $customers = $matches();
        if ($customers->count() > 1) {
            throw new HttpException(409);
        }
        if ($customers->count() === 1) {
            return $customers->first();
        }
        try {
            return Customer::create([
                'email' => $email, 'first_name' => $data['first_name'],
                'last_name' => $data['last_name'], 'phone' => $data['phone'],
            ]);
        } catch (UniqueConstraintViolationException) {
            // Also cooperate with legacy writers that do not use the email mutex.
            // A current locking read sees a committed row under MySQL REPEATABLE READ.
            $customers = $matches();
            if ($customers->count() !== 1) {
                throw new HttpException(409);
            }

            return $customers->first();
        }
    }

    private function validatePreference(array $data): void
    {
        if ($data['booking_mode'] === 'request_only') {
            return;
        }
        $now = CarbonImmutable::now('Europe/Madrid');
        if ($data['requested_date'] < $now->toDateString()) {
            throw ValidationException::withMessages(['requested_date' => 'La fecha no puede estar en el pasado.']);
        }
        if ($data['booking_mode'] === 'date_only') {
            return;
        }
        // Enumerate UTC candidates: zero = spring gap, two = ambiguous autumn hour.
        $local = $data['requested_date'].' '.$data['requested_time'];
        $wall = new DateTimeImmutable($local, new DateTimeZone('UTC'));
        $zone = new DateTimeZone('Europe/Madrid');
        $offsets = array_unique(array_column($zone->getTransitions($wall->getTimestamp() - 172800, $wall->getTimestamp() + 172800), 'offset'));
        $candidates = [];
        foreach ($offsets as $offset) {
            $candidate = $wall->setTimestamp($wall->getTimestamp() - $offset)->setTimezone($zone);
            if ($candidate->format('Y-m-d H:i') === $local) {
                $candidates[] = $candidate;
            }
        }
        if (count($candidates) !== 1 || $candidates[0]->getTimestamp() <= $now->getTimestamp()) {
            throw ValidationException::withMessages(['requested_time' => 'La hora debe ser futura, existente y no ambigua en Europe/Madrid.']);
        }
    }

    private function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn ($item) => $this->canonical($item), $value);
    }
}
