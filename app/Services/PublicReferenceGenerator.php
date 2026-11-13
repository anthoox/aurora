<?php

namespace App\Services;

use App\Models\Interaction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use LogicException;
use RuntimeException;

class PublicReferenceGenerator
{
    public const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    public const MAX_ATTEMPTS = 5;

    protected function suffix(): string
    {
        $suffix = '';
        for ($index = 0; $index < 10; $index++) {
            $suffix .= self::ALPHABET[random_int(0, 31)];
        }

        return $suffix;
    }

    /** Called only for a newly inserted entity inside its creation transaction. */
    public function issue(Model $entity): string
    {
        $db = $entity->getConnection();
        if (! $entity->exists || $db->transactionLevel() < 1 ||
            ($entity instanceof Interaction && $entity->origin_type !== 'booking')) {
            throw new LogicException('Reference issuance requires an eligible entity and a transaction.');
        }
        $kind = $entity->publicReferenceKind();
        $identity = ['entity_kind' => $kind, 'entity_id' => $entity->getKey()];
        if ($db->table('public_references')->where($identity)->exists()) {
            throw new LogicException('This entity identity already has a reserved reference.');
        }
        $settings = $db->table('public_reference_settings')->where('entity_kind', $kind)->lockForUpdate()->first();
        if (! $settings || ! preg_match('/\A[A-Z]{2,8}\z/', $settings->current_prefix)) {
            throw new RuntimeException('Reference prefix is unavailable.');
        }
        for ($attempt = 0; $attempt < self::MAX_ATTEMPTS; $attempt++) {
            $suffix = $this->suffix();
            if (! preg_match('/\A[0123456789ABCDEFGHJKMNPQRSTVWXYZ]{10}\z/', $suffix)) {
                throw new RuntimeException('Invalid generated reference suffix.');
            }
            $code = $settings->current_prefix.'-'.$suffix;
            try {
                $db->table('public_references')->insert([
                    ...$identity, 'prefix' => $settings->current_prefix,
                    'public_reference' => $code, 'created_at' => now(),
                ]);

                return $code;
            } catch (UniqueConstraintViolationException $error) {
                // Only the full-code index is a random collision, never another constraint.
                if (! str_contains($error->getMessage(), 'public_reference_code_unique')) {
                    throw $error;
                }
            }
        }
        throw new RuntimeException('Reference collision retry limit reached.');
    }
}
