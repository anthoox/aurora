<?php

namespace App\Support;

use App\Models\Interaction;
use Egulias\EmailValidator\EmailValidator;
use Egulias\EmailValidator\Validation\RFCValidation;
use InvalidArgumentException;

final class InteractionRecipientResolver
{
    /**
     * Options are keyed by provenance, not by a browser-supplied destination.
     * All destinations remain exactly as stored; this class does not build URLs.
     *
     * @return array{channel: string, available: bool, historical: bool, preferred_source: ?string,
     *     requires_choice: bool, options: array<string, array{source: string, label: string,
     *     name: ?string, greeting_name: ?string, destination: string}>}
     */
    public function resolve(Interaction $interaction, string $channel): array
    {
        $field = match ($channel) {
            'whatsapp' => 'phone',
            'email' => 'email',
            default => throw new InvalidArgumentException('Unsupported communication channel.'),
        };
        $historical = ! $interaction->hasSubmittedIdentity();
        $customer = $interaction->customer;
        $options = [];
        $submitted = $this->option('submitted', 'Solicitud original',
            $interaction->submitted_first_name, $interaction->submitted_last_name,
            $interaction->{'submitted_'.$field}, $channel);
        $linked = $this->option('customer', $historical ? 'Ficha vinculada · sin identidad original' : 'Ficha vinculada',
            $customer?->first_name, $customer?->last_name, $customer?->{$field}, $channel);

        if ($submitted !== null) {
            $options['submitted'] = $submitted;
        }
        if ($linked !== null) {
            $options['customer'] = $linked;
        }

        // Differences in the other channel must not introduce an unrelated choice.
        $requiresChoice = ! $historical && $submitted === null && $linked !== null;
        if ($submitted !== null && $linked !== null) {
            $requiresChoice = $submitted['destination'] !== $linked['destination']
                || $interaction->submitted_first_name !== $customer->first_name
                || $interaction->submitted_last_name !== $customer->last_name;
        }

        return [
            'channel' => $channel,
            'available' => $options !== [],
            'historical' => $historical,
            'preferred_source' => array_key_first($options),
            'requires_choice' => $requiresChoice,
            'options' => $options,
        ];
    }

    private function option(string $source, string $label, ?string $firstName, ?string $lastName, ?string $destination, string $channel): ?array
    {
        if (! $this->validDestination($destination, $channel)) {
            return null;
        }

        return [
            'source' => $source,
            'label' => $label,
            'name' => trim($firstName.' '.$lastName) ?: null,
            'greeting_name' => trim($firstName ?? '') ?: null,
            'destination' => $destination,
        ];
    }

    private function validDestination(?string $destination, string $channel): bool
    {
        if ($destination === null || trim($destination) === '' || mb_strlen($destination) > 255) {
            return false;
        }
        if ($channel === 'email') {
            // Match Laravel's existing email rule, without DNS or network checks.
            return ! preg_match('/[\x00-\x1F\x7F]/', $destination)
                && (new EmailValidator)->isValid($destination, new RFCValidation);
        }

        $phone = trim($destination, ' ');
        if (! preg_match('/\A\+?[0-9 .()\-]+\z/', $phone)) {
            return false;
        }
        $balance = 0;
        foreach (str_split($phone) as $character) {
            if ($character === '(') {
                $balance++;
            } elseif ($character === ')' && --$balance < 0) {
                return false;
            }
        }
        if ($balance !== 0) {
            return false;
        }

        // Count only: never replace the stored value or infer a country code.
        $digits = preg_replace('/\D/', '', $phone);
        $count = strlen($digits) - (str_starts_with($phone, '00') ? 2 : 0);

        return $count >= 7 && $count <= 15;
    }
}
