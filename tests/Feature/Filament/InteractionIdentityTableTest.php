<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Interactions\Pages\ListInteractions;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Source;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesCrmUsers;
use Tests\TestCase;

class InteractionIdentityTableTest extends TestCase
{
    use CreatesCrmUsers;
    use RefreshDatabase;

    private Customer $customer;
    private Source $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->createCrmUser('manager'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->customer = Customer::create([
            'first_name' => 'NombreFicha', 'last_name' => 'ApellidoFicha',
            'email' => 'ficha@example.test', 'phone' => '600111222',
        ]);
        $this->source = Source::create(['name' => 'Web', 'slug' => 'web', 'api_token' => 'fixture', 'is_active' => true]);
    }

    private function interaction(array $attributes = []): Interaction
    {
        return Interaction::create([
            'customer_id' => $this->customer->id, 'source_id' => $this->source->id,
            'status' => 'nuevo', ...$attributes,
        ])->fresh();
    }

    public static function modes(): iterable
    {
        yield 'contact converted' => [null];
        yield 'request_only' => ['request_only'];
        yield 'date_only' => ['date_only'];
        yield 'time_slots' => ['time_slots'];
    }

    #[DataProvider('modes')]
    public function test_original_identity_and_linked_customer_remain_separate(?string $mode): void
    {
        $record = $this->interaction([
            'booking_mode' => $mode, 'submitted_first_name' => 'NombreEnviado',
            'submitted_last_name' => 'ApellidoEnviado', 'submitted_email' => 'ficha@example.test',
        ]);
        $before = $record->getRawOriginal();
        $customerBefore = $this->customer->fresh()->getRawOriginal();
        $page = Livewire::test(ListInteractions::class)
            ->assertCanSeeTableRecords([$record])
            ->assertTableColumnStateSet('submitted_identity', 'NombreEnviado ApellidoEnviado', $record)
            ->assertTableColumnStateSet('customer.email', 'ficha@example.test', $record)
            ->assertSee('Datos enviados')->assertSee('Ficha vinculada')->assertSee('NombreFicha');
        $column = $page->instance()->getTable()->getColumn('submitted_identity')->record($record);
        $this->assertSame('heroicon-o-information-circle', $column->getIcon($column->getState()));
        $this->assertStringContainsString('Nombre', $column->getTooltip());
        $this->assertSame($before, $record->fresh()->getRawOriginal());
        $this->assertSame($customerBefore, $this->customer->fresh()->getRawOriginal());
    }

    public function test_history_is_labelled_and_partial_originals_never_borrow_customer_names(): void
    {
        $legacy = $this->interaction();
        $partial = $this->interaction(['submitted_last_name' => 'ApellidoOriginal']);
        $emailOnly = $this->interaction(['submitted_email' => 'original@example.test']);
        Livewire::test(ListInteractions::class)
            ->assertTableColumnStateSet('submitted_identity', 'NombreFicha ApellidoFicha', $legacy)
            ->assertTableColumnStateSet('submitted_identity', 'ApellidoOriginal', $partial)
            ->assertTableColumnStateSet('submitted_identity', 'Nombre no enviado', $emailOnly)
            ->assertSee('Histórico · datos de la ficha');
    }

    public function test_matching_identity_has_no_warning_and_original_html_is_escaped(): void
    {
        $matching = $this->interaction([
            'submitted_first_name' => 'NombreFicha', 'submitted_last_name' => 'ApellidoFicha',
            'submitted_email' => 'ficha@example.test', 'submitted_phone' => '600111222',
        ]);
        $unsafe = '<img src=x onerror=alert(1)>';
        $this->interaction(['submitted_first_name' => $unsafe]);
        $page = Livewire::test(ListInteractions::class)
            ->assertSee(e($unsafe), escape: false)->assertDontSee($unsafe, escape: false);
        $column = $page->instance()->getTable()->getColumn('submitted_identity')->record($matching);
        $this->assertNull($column->getIcon($column->getState()));
        $this->assertNull($column->getTooltip());
    }

    public static function differingFields(): iterable
    {
        yield 'first name' => ['first_name', 'OtroNombre', 'Nombre'];
        yield 'last name' => ['last_name', 'OtroApellido', 'Apellidos'];
        yield 'email' => ['email', 'otro@example.test', 'Email'];
        yield 'phone' => ['phone', '699888777', 'Teléfono'];
        yield 'phone format' => ['phone', '600 111 222', 'Teléfono'];
        yield 'missing phone' => ['phone', null, 'Teléfono'];
    }

    #[DataProvider('differingFields')]
    public function test_neutral_indicator_identifies_the_exact_differing_field(string $field, ?string $value, string $label): void
    {
        $record = $this->interaction([
            'submitted_first_name' => 'NombreFicha', 'submitted_last_name' => 'ApellidoFicha',
            'submitted_email' => 'ficha@example.test', 'submitted_phone' => '600111222',
            'submitted_'.$field => $value,
        ]);
        $page = Livewire::test(ListInteractions::class)
            ->assertTableColumnStateSet('submitted_identity', trim("{$record->submitted_first_name} {$record->submitted_last_name}"), $record);
        $column = $page->instance()->getTable()->getColumn('submitted_identity')->record($record);
        $this->assertSame('heroicon-o-information-circle', $column->getIcon($column->getState()));
        $this->assertSame('gray', $column->getIconColor($column->getState()));
        $this->assertSame('Difiere de la ficha: '.$label, $column->getTooltip());
    }

    public function test_search_finds_originals_and_customer_and_respects_filters(): void
    {
        $original = $this->interaction([
            'status' => 'contactado', 'submitted_first_name' => 'SolicitanteUnico',
            'submitted_last_name' => 'ApellidoUnico', 'submitted_email' => 'enviado@example.test',
            'submitted_phone' => '699888777',
        ]);
        $other = $this->interaction(['status' => 'nuevo']);
        foreach (['SolicitanteUnico', 'ApellidoUnico', 'enviado@example.test', '699888777'] as $search) {
            Livewire::test(ListInteractions::class)->searchTable($search)
                ->assertCanSeeTableRecords([$original])->assertCanNotSeeTableRecords([$other]);
        }
        foreach (['NombreFicha', 'ApellidoFicha', 'ficha@example.test', '600111222'] as $search) {
            Livewire::test(ListInteractions::class)->searchTable($search)
                ->assertCanSeeTableRecords([$original, $other]);
        }
        foreach (['SolicitanteUnico', 'NombreFicha'] as $search) {
            Livewire::test(ListInteractions::class)->filterTable('status', 'nuevo')->searchTable($search)
                ->assertCanNotSeeTableRecords([$original]);
        }
        Livewire::test(ListInteractions::class)->searchTable('NoExiste')
            ->assertCanNotSeeTableRecords([$original, $other]);
    }
}
