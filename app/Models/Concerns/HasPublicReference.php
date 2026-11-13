<?php

namespace App\Models\Concerns;

use App\Models\Interaction;
use App\Models\PublicReference;
use App\Services\PublicReferenceGenerator;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

trait HasPublicReference
{
    public function publicReferenceRecord(): HasOne
    {
        return $this->hasOne(PublicReference::class, 'entity_id')->where('entity_kind', $this->publicReferenceKind());
    }

    public function getPublicReferenceAttribute(): ?string
    {
        return $this->publicReferenceRecord?->public_reference;
    }

    public function publicReferenceKind(): string
    {
        return match ($this->getTable()) {
            'contact_messages' => 'contact',
            'interactions' => 'booking_request',
            'bookings' => 'booking',
            default => throw new LogicException('Unsupported reference entity.'),
        };
    }

    /** Wrap all Eloquent creation paths, including Filament, quiet saves and scheduler. */
    public function save(array $options = [])
    {
        if ($this->exists) {
            if ($this->isDirty($this->getKeyName())) {
                throw new LogicException('Entity identities cannot be reassigned.');
            }
            if ($this instanceof Interaction && $this->isDirty('origin_type') && $this->publicReferenceRecord()->exists()) {
                throw new LogicException('The origin of a referenced request cannot be reassigned.');
            }

            return parent::save($options);
        }
        $attributes = $this->getAttributes();
        $original = $this->getRawOriginal();

        return $this->getConnection()->transaction(function () use ($options, $attributes, $original) {
            $restore = function () use ($attributes, $original): void {
                $this->exists = false;
                $this->wasRecentlyCreated = false;
                $this->setRawAttributes($attributes);
                $this->original = $original;
                $this->changes = [];
                $this->unsetRelation('publicReferenceRecord');
            };

            // Laravel may propagate callback errors after PDO has already committed.
            // Restore only on rollback, never merely because transaction() throws.
            $this->getConnection()->afterRollBack($restore);
            // Each deadlock retry must insert again with the original validation state.
            $restore();
            if (! $this instanceof Interaction || $this->origin_type === 'booking') {
                // Lock before INSERT: its identity guard also reads the registry.
                $this->getConnection()->table('public_reference_settings')
                    ->where('entity_kind', $this->publicReferenceKind())->lockForUpdate()->first();
            }
            $saved = parent::save($options);
            if ($saved && (! $this instanceof Interaction || $this->origin_type === 'booking')) {
                app(PublicReferenceGenerator::class)->issue($this);
                $this->unsetRelation('publicReferenceRecord');
            }

            return $saved;
        }, 3);
    }
}
