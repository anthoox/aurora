<?php

namespace App\Services;

use App\Models\ContactMessage;
use App\Models\Source;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ContactMessageReceiver
{
    public const OPERATION = 'contact-message';

    public function receive(Source $source, string $key, array $data, int $responseVersion = 1): array
    {
        if (! in_array($responseVersion, [1, 2], true)) {
            throw ValidationException::withMessages(['response_version' => 'Versión de respuesta no admitida.']);
        }
        foreach (['last_name', 'phone', 'custom_fields'] as $field) {
            $data[$field] ??= null;
        }
        $hash = hash('sha256', json_encode($this->canonical($data), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        $scope = ['source_id' => $source->id, 'operation' => self::OPERATION, 'idempotency_key' => strtolower($key)];

        return DB::transaction(function () use ($source, $data, $hash, $scope, $responseVersion): array {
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
            $current = Source::query()->whereKey($source->id)->where('is_active', true)->lockForUpdate()->first();
            if (! $current || ! hash_equals($current->api_token, $source->api_token)) {
                throw new HttpException(401);
            }
            $contact = ContactMessage::create([
                'source_id' => $current->id, 'customer_id' => null, 'interaction_id' => null,
                'first_name' => $data['first_name'], 'last_name' => $data['last_name'],
                'email' => $data['email'], 'phone' => $data['phone'], 'message' => $data['message'],
                'custom_fields' => $data['custom_fields'], 'status' => 'nuevo',
            ]);
            $response = ['message' => 'Mensaje de contacto recibido correctamente', 'contact_message_id' => $contact->id];
            if ($responseVersion === 2) {
                $response['response_version'] = 2;
                $response['public_reference'] = $contact->public_reference;
            }
            DB::table('integration_request_receipts')->where('id', $receipt->id)->update([
                'contact_message_id' => $contact->id, 'response' => json_encode($response, JSON_THROW_ON_ERROR), 'updated_at' => now(),
            ]);

            return $response;
        }, 3);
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
