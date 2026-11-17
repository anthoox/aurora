<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class PublicReferenceSettingsService
{
    private const KINDS = ['contact', 'booking_request', 'booking'];

    public function current(User $actor): array
    {
        Gate::forUser($actor)->authorize('managePublicReferences');

        $prefixes = DB::table('public_reference_settings')->whereIn('entity_kind', self::KINDS)
            ->pluck('current_prefix', 'entity_kind')->all();
        if (count($prefixes) !== count(self::KINDS)) {
            throw new RuntimeException('Reference prefix settings are incomplete.');
        }

        return $prefixes;
    }

    public function update(User $actor, array $prefixes): void
    {
        Gate::forUser($actor)->authorize('managePublicReferences');
        $prefixes = Validator::make(['data' => $prefixes], [
            'data' => ['required', 'array:contact,booking_request,booking'],
            'data.contact' => ['required'],
            'data.booking_request' => ['required'],
            'data.booking' => ['required'],
            'data.*' => ['required', 'string', 'regex:/\A[A-Z]{2,8}\z/', 'distinct:strict'],
        ])->validate()['data'];

        DB::transaction(function () use ($prefixes): void {
            // All settings writes take these locks in the same order, including competing categories.
            // Issuance already locks its category's settings row before creating an entity.
            $settings = DB::table('public_reference_settings')->whereIn('entity_kind', self::KINDS)
                ->orderBy('entity_kind')->lockForUpdate()->get()->keyBy('entity_kind');
            if ($settings->count() !== count(self::KINDS)) {
                throw new RuntimeException('Reference prefix settings are incomplete.');
            }

            foreach (self::KINDS as $kind) {
                $prefix = $prefixes[$kind];
                $reservation = DB::table('public_reference_prefixes')->where('prefix', $prefix)
                    ->lockForUpdate()->first();
                if ($reservation && $reservation->entity_kind !== $kind) {
                    throw ValidationException::withMessages([
                        'data.'.$kind => 'Este prefijo está reservado para otra categoría.',
                    ]);
                }
                if (! $reservation) {
                    DB::table('public_reference_prefixes')->insert([
                        'prefix' => $prefix, 'entity_kind' => $kind, 'created_at' => now(),
                    ]);
                }
                if ($settings[$kind]->current_prefix !== $prefix) {
                    DB::table('public_reference_settings')->where('entity_kind', $kind)->update([
                        'current_prefix' => $prefix, 'updated_at' => now(),
                    ]);
                }
            }
        }, 3);
    }
}
