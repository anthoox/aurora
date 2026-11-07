<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Interactions\Pages\ViewInteraction;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Service;
use App\Models\Source;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Livewire\Features\SupportTesting\Testable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesCrmUsers;
use Tests\TestCase;

class InteractionCommunicationActionsTest extends TestCase
{
    use CreatesCrmUsers;
    use RefreshDatabase;

    private Customer $customer;
    private Source $source;
    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->createCrmUser('manager'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->customer = Customer::create([
            'first_name' => 'Ana', 'last_name' => 'García',
            'email' => 'ana@example.test', 'phone' => '+34 600 123 456',
        ]);
        $this->source = Source::create(['name' => 'Web', 'slug' => 'web', 'api_token' => 'fixture', 'is_active' => true]);
        $this->service = Service::create(['name' => 'Masaje & relax']);
    }

    private function interaction(array $attributes = [], bool $originals = true): Interaction
    {
        return Interaction::create([
            'customer_id' => $this->customer->id, 'source_id' => $this->source->id,
            'service_id' => $this->service->id, 'status' => 'nuevo',
            ...($originals ? [
                'submitted_first_name' => 'Ana', 'submitted_last_name' => 'García',
                'submitted_email' => 'ana@example.test', 'submitted_phone' => '+34 600 123 456',
            ] : []),
            ...$attributes,
        ])->fresh();
    }

    private function emailUrl(string $email, string $name = 'Ana'): string
    {
        return 'mailto:'.rawurlencode($email).'?subject='.rawurlencode('Consulta sobre Masaje & relax')
            .'&body='.rawurlencode(($name === '' ? 'Hola' : 'Hola '.$name).",\n\nTe contacto desde Web por tu consulta sobre Masaje & relax.");
    }

    private function whatsappUrl(string $digits, string $name = 'Ana'): string
    {
        return 'https://wa.me/'.$digits.'?text='.rawurlencode(($name === '' ? 'Hola' : 'Hola '.$name).', te contacto desde Web por tu consulta sobre Masaje & relax.');
    }

    public static function modes(): iterable
    {
        yield 'contact' => [null];
        yield 'request_only' => ['request_only'];
        yield 'date_only' => ['date_only'];
        yield 'time_slots' => ['time_slots'];
    }

    #[DataProvider('modes')]
    public function test_matching_recipients_keep_direct_links_in_every_mode(?string $mode): void
    {
        $record = $this->interaction(['booking_mode' => $mode]);
        Livewire::test(ViewInteraction::class, ['record' => $record->id])
            ->assertActionEnabled('whatsapp')->assertActionHasUrl('whatsapp', $this->whatsappUrl('34600123456'))
            ->assertActionShouldOpenUrlInNewTab('whatsapp')
            ->assertActionEnabled('email')->assertActionHasUrl('email', $this->emailUrl('ana@example.test'));
    }

    public function test_email_choice_previews_and_uses_the_selected_identity_without_writing_records(): void
    {
        $record = $this->interaction(['submitted_first_name' => 'Beatriz', 'submitted_email' => 'beatriz@example.test']);
        $before = $record->getRawOriginal();
        $customerBefore = $this->customer->fresh()->getRawOriginal();
        $eventsBefore = $record->events()->count();
        $page = Livewire::test(ViewInteraction::class, ['record' => $record->id])
            ->assertActionExists('email', fn (Action $action): bool => $action->getUrl() === null)->mountAction('email')->call('forceRender')->assertActionMounted('email')
            ->assertNoRedirect()->assertActionDataSet(['recipient_source' => 'submitted'])
            ->assertSee('Abrir correo')->assertSee('Destino seleccionado: Solicitud original — Beatriz García — beatriz@example.test');
        $page->set('mountedActions.0.data.recipient_source', 'customer')->call('forceRender')
            ->assertSee('Destino seleccionado: Ficha vinculada — Ana García — ana@example.test')
            ->callMountedAction()->assertHasNoActionErrors()->assertRedirect($this->emailUrl('ana@example.test'));
        Livewire::test(ViewInteraction::class, ['record' => $record->id])
            ->callAction('email', data: ['recipient_source' => 'submitted'])
            ->assertHasNoActionErrors()->assertRedirect($this->emailUrl('beatriz@example.test', 'Beatriz'));
        $this->assertSame($before, $record->fresh()->getRawOriginal());
        $this->assertSame($customerBefore, $this->customer->fresh()->getRawOriginal());
        $this->assertSame($eventsBefore, $record->events()->count());
    }

    public function test_whatsapp_choice_is_independent_and_does_not_infer_a_country_prefix(): void
    {
        $record = $this->interaction(['submitted_phone' => '0033 (612) 345-678']);
        $page = Livewire::test(ViewInteraction::class, ['record' => $record->id])
            ->assertActionHasUrl('email', $this->emailUrl('ana@example.test'))
            ->assertActionExists('whatsapp', fn (Action $action): bool => $action->getUrl() === null)->mountAction('whatsapp')->call('forceRender')
            ->assertNoRedirect()->assertSee('Validar destinatario')
            ->assertActionDataSet(['recipient_source' => 'submitted'])
            ->callMountedAction()->assertHasNoActionErrors();
        $this->assertWhatsAppReady($page, $this->whatsappUrl('0033612345678'));
        $page->assertSee('Destinatario validado: Solicitud original — Ana García — 0033 (612) 345-678');
        $page = Livewire::test(ViewInteraction::class, ['record' => $record->id])
            ->callAction('whatsapp', data: ['recipient_source' => 'customer'])
            ->assertHasNoActionErrors();
        $this->assertWhatsAppReady($page, $this->whatsappUrl('34600123456'));
    }

    public function test_missing_original_phone_requires_explicit_customer_choice_and_missing_all_disables_action(): void
    {
        $record = $this->interaction(['submitted_phone' => null]);
        $page = Livewire::test(ViewInteraction::class, ['record' => $record->id])
            ->assertActionExists('whatsapp', fn (Action $action): bool => $action->getUrl() === null)->mountAction('whatsapp')->call('forceRender')
            ->assertActionDataSet(['recipient_source' => 'customer'])->assertNoRedirect()
            ->callMountedAction()->assertHasNoActionErrors();
        $this->assertWhatsAppReady($page, $this->whatsappUrl('34600123456'));
        $this->customer->update(['phone' => null, 'email' => '']);
        $record = $this->interaction(['submitted_phone' => null, 'submitted_email' => null]);
        Livewire::test(ViewInteraction::class, ['record' => $record->id])
            ->assertActionDisabled('whatsapp')->assertActionExists('whatsapp', fn (Action $action): bool => $action->getUrl() === null)
            ->assertActionDisabled('email')->assertActionExists('email', fn (Action $action): bool => $action->getUrl() === null);
    }

    public function test_historical_links_are_identified_as_customer_data(): void
    {
        $record = $this->interaction(originals: false);
        $page = Livewire::test(ViewInteraction::class, ['record' => $record->id])
            ->assertActionHasUrl('email', $this->emailUrl('ana@example.test'))
            ->assertActionHasUrl('whatsapp', $this->whatsappUrl('34600123456'));
        $this->assertStringContainsString('sin identidad original', $page->instance()->getAction('email')->getTooltip());
    }

    public function test_a_nameless_original_uses_neutral_greetings(): void
    {
        $record = $this->interaction(['submitted_first_name' => null, 'submitted_last_name' => null]);
        Livewire::test(ViewInteraction::class, ['record' => $record->id])
            ->callAction('email', data: ['recipient_source' => 'submitted'])
            ->assertHasNoActionErrors()->assertRedirect($this->emailUrl('ana@example.test', ''));
        $page = Livewire::test(ViewInteraction::class, ['record' => $record->id])
            ->callAction('whatsapp', data: ['recipient_source' => 'submitted'])
            ->assertHasNoActionErrors();
        $this->assertWhatsAppReady($page, $this->whatsappUrl('34600123456', ''));
    }

    public function test_forged_or_no_longer_available_sources_do_not_open_a_destination(): void
    {
        $record = $this->interaction(['submitted_email' => 'otra@example.test']);
        Livewire::test(ViewInteraction::class, ['record' => $record->id])
            ->callAction('email', data: ['recipient_source' => 'attacker', 'destination' => 'attacker@example.test'])
            ->assertHasActionErrors(['recipient_source'])->assertNoRedirect();
        $page = Livewire::test(ViewInteraction::class, ['record' => $record->id])->mountAction('email');
        $record->update(['submitted_email' => null]);
        $page->callMountedAction()->assertHasActionErrors(['recipient_source'])->assertNoRedirect();
    }

    private function assertWhatsAppReady(Testable $page, string $url): void
    {
        $page->assertActionMounted('validatedWhatsApp')->assertNoRedirect()->call('forceRender');
        $link = $page->instance()->getMountedAction()->getExtraModalFooterActions()['openWhatsApp'];
        $this->assertSame($url, $link->getUrl());
        $this->assertFalse($link->isDisabled());
        $this->assertTrue($link->shouldOpenUrlInNewTab());
        $this->assertStringContainsString('target="_blank"', $link->toHtml());
    }

    public static function changedRecords(): iterable
    {
        yield 'interaction changed' => ['interaction'];
        yield 'customer changed' => ['customer'];
    }

    #[DataProvider('changedRecords')]
    public function test_a_validated_link_is_invalidated_when_records_change(string $changedRecord): void
    {
        $record = $this->interaction(['submitted_phone' => '0033 612345678']);
        $before = $record->getRawOriginal();
        $customerBefore = $this->customer->fresh()->getRawOriginal();
        $eventsBefore = $record->events()->count();
        $page = Livewire::test(ViewInteraction::class, ['record' => $record->id])
            ->callAction('whatsapp', data: ['recipient_source' => 'submitted']);
        $this->assertWhatsAppReady($page, $this->whatsappUrl('0033612345678'));
        $this->assertSame($before, $record->fresh()->getRawOriginal());
        $this->assertSame($customerBefore, $this->customer->fresh()->getRawOriginal());
        $this->assertSame($eventsBefore, $record->events()->count());

        if ($changedRecord === 'interaction') {
            $record->update(['submitted_phone' => '0033 699888777']);
        } else {
            $this->customer->update(['phone' => '+34 699 888 777']);
        }
        $page->call('forceRender')->assertNoRedirect()->assertSee('Los datos han cambiado');
        $link = $page->instance()->getMountedAction()->getExtraModalFooterActions()['openWhatsApp'];
        $this->assertTrue($link->isDisabled());
        $this->assertNull($link->getUrl());
    }

    public function test_reopening_selection_discards_previous_validation_and_rejects_forged_sources(): void
    {
        $record = $this->interaction(['submitted_phone' => '0033 612345678']);
        $page = Livewire::test(ViewInteraction::class, ['record' => $record->id])
            ->callAction('whatsapp', data: ['recipient_source' => 'submitted', 'destination' => '123456789']);
        $this->assertWhatsAppReady($page, $this->whatsappUrl('0033612345678'));
        $page->unmountAction()->mountAction('whatsapp')
            ->assertSet('validatedWhatsAppRecipient', null)
            ->setActionData(['recipient_source' => 'attacker'])
            ->callMountedAction()->assertHasActionErrors(['recipient_source'])->assertNoRedirect()
            ->assertSet('validatedWhatsAppRecipient', null);
    }

    public function test_destination_and_greeting_are_resolved_on_server_and_html_is_escaped(): void
    {
        $unsafe = '<img src=x onerror=alert(1)>';
        $record = $this->interaction(['submitted_first_name' => $unsafe, 'submitted_email' => 'original@example.test']);
        Livewire::test(ViewInteraction::class, ['record' => $record->id])
            ->mountAction('email')->call('forceRender')->assertSee(e($unsafe), escape: false)->assertDontSee($unsafe, escape: false)
            ->set('mountedActions.0.data.destination', 'attacker@example.test')
            ->set('mountedActions.0.data.greeting_name', 'Attacker')
            ->callMountedAction()->assertHasNoActionErrors()->assertRedirect($this->emailUrl('original@example.test', $unsafe));
    }
}
