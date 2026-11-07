<?php

namespace Tests\Unit;

use App\Models\Customer;
use App\Models\Interaction;
use App\Support\InteractionRecipientResolver;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class InteractionRecipientResolverTest extends TestCase
{
    private function interaction(array $submitted = [], ?array $customer = []): Interaction
    {
        $interaction = new Interaction;
        $interaction->setRawAttributes($submitted, true);
        $linked = $customer === null ? null : new Customer;
        $linked?->setRawAttributes([
            'first_name' => 'Ana', 'last_name' => 'García',
            'email' => 'ana@example.test', 'phone' => '+34 600 123 456', ...$customer,
        ], true);
        $interaction->setRelation('customer', $linked);

        return $interaction;
    }

    private function originals(array $overrides = []): array
    {
        return [
            'submitted_first_name' => 'Ana', 'submitted_last_name' => 'García',
            'submitted_email' => 'ana@example.test', 'submitted_phone' => '+34 600 123 456',
            ...$overrides,
        ];
    }

    public function test_matching_options_preserve_provenance_and_prioritize_the_request(): void
    {
        $record = $this->interaction($this->originals());
        $before = $record->getAttributes();
        $customerBefore = $record->customer->getAttributes();
        foreach (['email', 'whatsapp'] as $channel) {
            $result = (new InteractionRecipientResolver)->resolve($record, $channel);
            $this->assertTrue($result['available']);
            $this->assertFalse($result['historical']);
            $this->assertFalse($result['requires_choice']);
            $this->assertSame('submitted', $result['preferred_source']);
            $this->assertSame(['submitted', 'customer'], array_keys($result['options']));
            $this->assertSame('Solicitud original', $result['options']['submitted']['label']);
            $this->assertSame('customer', $result['options']['customer']['source']);
            $this->assertSame('Ana García', $result['options']['submitted']['name']);
            $this->assertSame('Ana', $result['options']['submitted']['greeting_name']);
        }
        $this->assertSame('+34 600 123 456', $result['options']['submitted']['destination']);
        $this->assertSame($before, $record->getAttributes());
        $this->assertSame($customerBefore, $record->customer->getAttributes());
    }

    public function test_channels_are_independent_and_different_destinations_require_a_choice(): void
    {
        $resolver = new InteractionRecipientResolver;
        $record = $this->interaction($this->originals(['submitted_phone' => '0033 612 345 678']));
        $this->assertFalse($resolver->resolve($record, 'email')['requires_choice']);
        $phone = $resolver->resolve($record, 'whatsapp');
        $this->assertTrue($phone['requires_choice']);
        $this->assertSame('0033 612 345 678', $phone['options']['submitted']['destination']);
        $this->assertSame('submitted', $phone['preferred_source']);
        $record = $this->interaction($this->originals(['submitted_email' => 'otra@example.test']));
        $this->assertFalse($resolver->resolve($record, 'whatsapp')['requires_choice']);
        $this->assertTrue($resolver->resolve($record, 'email')['requires_choice']);
    }

    public function test_different_names_require_a_choice_even_when_destinations_match(): void
    {
        $record = $this->interaction($this->originals(['submitted_first_name' => 'Beatriz']));
        foreach (['whatsapp', 'email'] as $channel) {
            $result = (new InteractionRecipientResolver)->resolve($record, $channel);
            $this->assertTrue($result['requires_choice']);
            $this->assertSame('Beatriz', $result['options']['submitted']['greeting_name']);
            $this->assertSame('Ana', $result['options']['customer']['greeting_name']);
        }
    }

    public function test_missing_original_destination_never_silently_falls_back_to_customer(): void
    {
        $record = $this->interaction($this->originals(['submitted_phone' => null, 'submitted_email' => null]));
        foreach (['whatsapp', 'email'] as $channel) {
            $result = (new InteractionRecipientResolver)->resolve($record, $channel);
            $this->assertTrue($result['available']);
            $this->assertTrue($result['requires_choice']);
            $this->assertFalse($result['historical']);
            $this->assertSame('customer', $result['preferred_source']);
            $this->assertSame(['customer'], array_keys($result['options']));
        }
    }

    public function test_history_uses_a_clearly_labelled_customer_option(): void
    {
        foreach (['whatsapp', 'email'] as $channel) {
            $result = (new InteractionRecipientResolver)->resolve($this->interaction(), $channel);
            $this->assertTrue($result['historical']);
            $this->assertFalse($result['requires_choice']);
            $this->assertSame('customer', $result['preferred_source']);
            $this->assertSame('Ficha vinculada · sin identidad original', $result['options']['customer']['label']);
        }
    }

    public function test_original_only_and_neutral_greeting_do_not_borrow_customer_names(): void
    {
        $record = $this->interaction($this->originals(['submitted_first_name' => null, 'submitted_last_name' => null]), null);
        $result = (new InteractionRecipientResolver)->resolve($record, 'email');
        $this->assertTrue($result['available']);
        $this->assertFalse($result['requires_choice']);
        $this->assertSame(['submitted'], array_keys($result['options']));
        $this->assertNull($result['options']['submitted']['name']);
        $this->assertNull($result['options']['submitted']['greeting_name']);
    }

    public static function destinations(): iterable
    {
        yield 'ordinary phone' => ['whatsapp', '600123456', true];
        yield 'international separators' => ['whatsapp', '+34 (600) 123-456', true];
        yield '00 excluded from count' => ['whatsapp', '00123456789012345', true];
        yield 'too few after 00' => ['whatsapp', '00123456', false];
        yield 'too short' => ['whatsapp', '123456', false];
        yield 'too long' => ['whatsapp', '+1234567890123456', false];
        yield 'letters and extension' => ['whatsapp', '600123456 ext 2', false];
        yield 'unbalanced parentheses' => ['whatsapp', '+34 (600 123456', false];
        yield 'misplaced plus' => ['whatsapp', '34+600123456', false];
        yield 'control character' => ['whatsapp', "600123456\n", false];
        yield 'empty' => ['whatsapp', '', false];
        yield 'length limit' => ['whatsapp', str_repeat(' ', 256).'1234567', false];
        yield 'valid email' => ['email', 'original@example.test', true];
        yield 'invalid email' => ['email', 'not-an-email', false];
        yield 'email control character' => ['email', "ana@example.test\n", false];
        yield 'missing email' => ['email', null, false];
    }

    #[DataProvider('destinations')]
    public function test_destinations_are_checked_without_rewriting_them(string $channel, ?string $destination, bool $available): void
    {
        $field = $channel === 'whatsapp' ? 'phone' : 'email';
        $record = $this->interaction(['submitted_'.$field => $destination], null);
        $result = (new InteractionRecipientResolver)->resolve($record, $channel);
        $this->assertSame($available, $result['available']);
        $this->assertFalse($result['requires_choice']);
        $this->assertSame($destination, $record->{'submitted_'.$field});
        if ($available) {
            $this->assertSame($destination, $result['options']['submitted']['destination']);
        } else {
            $this->assertSame([], $result['options']);
            $this->assertNull($result['preferred_source']);
        }
    }

    public function test_invalid_original_destination_requires_explicit_customer_selection(): void
    {
        $record = $this->interaction($this->originals(['submitted_email' => 'invalid']));
        $result = (new InteractionRecipientResolver)->resolve($record, 'email');
        $this->assertTrue($result['requires_choice']);
        $this->assertSame(['customer'], array_keys($result['options']));
    }

    public function test_unknown_channels_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new InteractionRecipientResolver)->resolve($this->interaction(), 'sms');
    }
}
